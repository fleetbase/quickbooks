<?php

use Fleetbase\Ledger\Accounting\AccountingSync;
use Fleetbase\Ledger\Accounting\DTO\PushResult;
use Fleetbase\Ledger\Accounting\DTO\SyncError;
use Fleetbase\Ledger\Models\AccountingLink;
use Fleetbase\QuickBooks\Client\QuickBooksRequestException;
use Fleetbase\QuickBooks\Mappers\CustomerMapper;
use Fleetbase\QuickBooks\Push\CustomerPusher;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Http\Client\Factory as HttpFactory;

beforeEach(function () {
    quickbooksDatabase();
    $this->connection = quickbooksCompany();
});

function quickbooksCustomerPusher(HttpFactory $http): CustomerPusher
{
    $parts = quickbooksParts($http);

    return new CustomerPusher($parts['client'], new CustomerMapper(), $parts['links'], $parts['profiles']);
}

function quickbooksCustomerLink(array $attributes = []): AccountingLink
{
    return quickbooksLink(array_merge(['local_type' => AccountingLink::TYPE_CUSTOMER, 'local_uuid' => 'customer-1', 'external_id' => '58'], $attributes));
}

const QUICKBOOKS_EMAIL_QUERY = "GET query?query=select * from Customer where PrimaryEmailAddr = 'accounts@acme.test'";
const QUICKBOOKS_NAME_QUERY  = "GET query?query=select * from Customer where DisplayName = 'Acme Freight Ltd'";

test('a linked customer is left alone unless the user asked for updates', function () {
    $http = quickbooksHttp();

    $result = quickbooksCustomerPusher($http)->push($this->connection, quickbooksCustomer(), quickbooksCustomerLink(['external_number' => null]));

    expect($result->externalId)->toBe('58')
        ->and($result->externalType)->toBe('Customer')
        ->and($result->externalUrl)->toBe('https://app.qbo.intuit.com/app/customerdetail?nameId=58');
    $http->assertNothingSent();
});

test('with updates on, a linked customer gets a sparse update of its details only', function () {
    $connection = quickbooksCompany([], [], ['settings' => ['update_contacts' => true]]);
    $http       = quickbooksApi([
        'GET customer/58' => quickbooksEntity('Customer', ['Id' => '58', 'SyncToken' => '7', 'DisplayName' => 'Acme']),
        'POST customer'   => quickbooksEntity('Customer', ['Id' => '58', 'DisplayName' => 'Acme Freight Ltd', 'CurrencyRef' => ['value' => 'USD']]),
    ]);

    $result = quickbooksCustomerPusher($http)->push($connection, quickbooksCustomer(), quickbooksCustomerLink());

    expect(quickbooksSent($http, 1))->toBe([
        'DisplayName'      => 'Acme Freight Ltd',
        'PrimaryEmailAddr' => ['Address' => 'accounts@acme.test'],
        'PrimaryPhone'     => ['FreeFormNumber' => '+1 555 0100'],
        'Id'               => '58',
        'SyncToken'        => '7',
        'sparse'           => true,
    ])
        ->and($result->attributes)->toBe(['matched_by' => 'updated', 'name' => 'Acme Freight Ltd', 'currency' => 'USD']);
});

test('with updates on, a customer made inactive or deleted in QuickBooks is refused', function (bool $deleted) {
    $connection = quickbooksCompany([], [], ['settings' => ['update_contacts' => true]]);
    $http       = quickbooksApi(['GET customer/58' => $deleted ? quickbooksRefusal('610', 'Object Not Found') : quickbooksEntity('Customer', ['Id' => '58', 'Active' => false])]);

    $error = quickbooksSyncError(fn () => quickbooksCustomerPusher($http)->push($connection, quickbooksCustomer(), quickbooksCustomerLink()));

    expect($error->class)->toBe(SyncError::FIX_RECORD)->and($error->code)->toBe('customer_inactive');
})->with(['inactive' => false, 'deleted' => true]);

test('an unlinked customer is matched by email first', function () {
    $http = quickbooksApi([QUICKBOOKS_EMAIL_QUERY => quickbooksRows('Customer', [['Id' => '61', 'DisplayName' => 'ACME', 'PrimaryEmailAddr' => ['Address' => 'Accounts@Acme.test']]])]);

    $result = quickbooksCustomerPusher($http)->push($this->connection, quickbooksCustomer());

    expect($result->externalId)->toBe('61')
        ->and($result->attributes['matched_by'])->toBe('email')
        ->and($result->providerStatus)->toBeNull()
        ->and(quickbooksCalls($http))->toBe([QUICKBOOKS_EMAIL_QUERY]);
});

test('of several customers sharing the email, the one with the customer\'s name is used', function () {
    $http = quickbooksApi([QUICKBOOKS_EMAIL_QUERY => quickbooksRows('Customer', [
        ['Id' => '61', 'DisplayName' => 'Acme West', 'PrimaryEmailAddr' => ['Address' => 'accounts@acme.test']],
        ['Id' => '62', 'DisplayName' => 'Acme Freight Ltd', 'PrimaryEmailAddr' => ['Address' => 'accounts@acme.test']],
    ])]);

    expect(quickbooksCustomerPusher($http)->push($this->connection, quickbooksCustomer())->externalId)->toBe('62');
});

test('several customers sharing the email and none with the name are left for a person', function () {
    $http = quickbooksApi([QUICKBOOKS_EMAIL_QUERY => quickbooksRows('Customer', [
        ['Id' => '61', 'DisplayName' => 'Acme West', 'PrimaryEmailAddr' => ['Address' => 'accounts@acme.test']],
        ['Id' => '62', 'DisplayName' => 'Acme East', 'PrimaryEmailAddr' => ['Address' => 'accounts@acme.test']],
    ])]);

    $error = quickbooksSyncError(fn () => quickbooksCustomerPusher($http)->push($this->connection, quickbooksCustomer()));

    expect($error->class)->toBe(SyncError::FIX_RECORD)
        ->and($error->code)->toBe('several_customers_match')
        ->and($error->message)->toContain('2 QuickBooks customers')->toContain('"Acme West"')->toContain('"Acme East"');
});

test('inactive customers and near matches the query returns are not matches', function () {
    $http = quickbooksApi([
        QUICKBOOKS_EMAIL_QUERY => quickbooksRows('Customer', [['Id' => '61', 'Active' => false, 'PrimaryEmailAddr' => ['Address' => 'accounts@acme.test']]]),
        QUICKBOOKS_NAME_QUERY  => quickbooksRows('Customer', [['Id' => '63', 'DisplayName' => 'Acme Freight Ltd (old)']]),
        'POST customer'        => quickbooksEntity('Customer', ['Id' => '70', 'DisplayName' => 'Acme Freight Ltd']),
    ]);

    $result = quickbooksCustomerPusher($http)->push($this->connection, quickbooksCustomer());

    expect($result->externalId)->toBe('70')->and($result->attributes['matched_by'])->toBe('created');
});

test('then by exact name', function () {
    $http = quickbooksApi([
        QUICKBOOKS_EMAIL_QUERY => quickbooksRows('Customer', []),
        QUICKBOOKS_NAME_QUERY  => quickbooksRows('Customer', [['Id' => '63', 'DisplayName' => 'acme freight ltd']]),
    ]);

    $result = quickbooksCustomerPusher($http)->push($this->connection, quickbooksCustomer());

    expect($result->externalId)->toBe('63')->and($result->attributes['matched_by'])->toBe('name');
});

test('a customer with no match is created, without a currency where there is no multi-currency', function () {
    $http = quickbooksApi([
        'GET query*'    => quickbooksRows('Customer', []),
        'POST customer' => HttpFactory::response(quickbooksEntity('Customer', ['Id' => '70', 'DisplayName' => 'Acme Freight Ltd', 'MetaData' => ['LastUpdatedTime' => '2026-12-11T02:00:00-08:00']]), 200, ['intuit_tid' => 'tid-9']),
    ]);

    $result = quickbooksCustomerPusher($http)->push($this->connection, quickbooksCustomer());

    expect(quickbooksSent($http, 2))->toBe([
        'DisplayName'      => 'Acme Freight Ltd',
        'PrimaryEmailAddr' => ['Address' => 'accounts@acme.test'],
        'PrimaryPhone'     => ['FreeFormNumber' => '+1 555 0100'],
        'Notes'            => 'Fleetbase ID: contact_abc123',
    ])
        ->and($result->state)->toBe(PushResult::SYNCED)
        ->and($result->externalUpdatedAt?->toIso8601String())->toBe('2026-12-11T10:00:00+00:00')
        ->and($result->correlationId)->toBe('tid-9');
});

test('matching can be turned off, by email or by name', function () {
    $connection = quickbooksCompany([], [], ['provider_options' => ['match_customers_by_email' => false, 'match_customers_by_name' => false]]);
    $http       = quickbooksApi(['POST customer' => quickbooksEntity('Customer', ['Id' => '70'])]);

    quickbooksCustomerPusher($http)->push($connection, quickbooksCustomer());

    expect(quickbooksCalls($http))->toBe(['POST customer']);
});

test('a customer without an email is matched by name only', function () {
    $http = quickbooksApi([QUICKBOOKS_NAME_QUERY => quickbooksRows('Customer', [['Id' => '63', 'DisplayName' => 'Acme Freight Ltd']])]);

    quickbooksCustomerPusher($http)->push($this->connection, quickbooksCustomer(['email' => null]));

    expect(quickbooksCalls($http))->toBe([QUICKBOOKS_NAME_QUERY]);
});

test('a quote in a name is escaped in the query', function () {
    $http = quickbooksApi(['GET query*' => quickbooksRows('Customer', [['Id' => '64', 'DisplayName' => "O'Brien Haulage"]])]);

    quickbooksCustomerPusher($http)->push($this->connection, quickbooksCustomer(['name' => "O'Brien Haulage", 'email' => null]));

    expect(quickbooksCalls($http))->toBe(["GET query?query=select * from Customer where DisplayName = 'O\\'Brien Haulage'"]);
});

test('a name taken by an inactive customer, a vendor or an employee is explained', function () {
    $http = quickbooksApi(['GET query*' => quickbooksRows('Customer', []), 'POST customer' => quickbooksRefusal('6240', 'Duplicate Name Exists Error')]);

    $error = quickbooksSyncError(fn () => quickbooksCustomerPusher($http)->push($this->connection, quickbooksCustomer()));

    expect($error->class)->toBe(SyncError::FIX_RECORD)
        ->and($error->code)->toBe('duplicate_name')
        ->and($error->message)->toContain('"Acme Freight Ltd"');
});

test('other refusals of a new customer are QuickBooks\'s, unchanged', function () {
    $http = quickbooksApi(['GET query*' => quickbooksRows('Customer', []), 'POST customer' => quickbooksRefusal('6000', 'Business validation error')]);

    expect(fn () => quickbooksCustomerPusher($http)->push($this->connection, quickbooksCustomer()))->toThrow(QuickBooksRequestException::class);
});

test('an answer without the customer is an error', function () {
    $http = quickbooksApi(['GET query*' => quickbooksRows('Customer', []), 'POST customer' => quickbooksEntity('Customer', [])]);

    expect(fn () => quickbooksCustomerPusher($http)->push($this->connection, quickbooksCustomer()))->toThrow(RuntimeException::class, 'without the customer');
});

test('with multi-currency, a customer made for a foreign-currency invoice is opened in that currency', function () {
    Capsule::schema('testing')->create('ledger_invoices', function ($table) {
        $table->string('uuid');
        $table->string('currency')->nullable();
        $table->timestamp('deleted_at')->nullable();
    });
    Capsule::table('ledger_invoices', null, 'testing')->insert([['uuid' => 'invoice-eur', 'currency' => 'eur'], ['uuid' => 'invoice-usd', 'currency' => 'USD']]);

    $connection = quickbooksCompany(quickbooksMultiCurrency(true));
    $push       = function (string $invoice) use ($connection) {
        $http = quickbooksApi(['GET query*' => quickbooksRows('Customer', []), 'POST customer' => quickbooksEntity('Customer', ['Id' => '70'])]);
        AccountingSync::during(quickbooksJob(['local_uuid' => $invoice]), str_repeat('a', 40), fn () => quickbooksCustomerPusher($http)->push($connection, quickbooksCustomer()));

        return quickbooksSent($http, 2);
    };

    expect($push('invoice-eur')['CurrencyRef'])->toBe(['value' => 'EUR'])
        // The home currency is QuickBooks's own default, so it is not named.
        ->and($push('invoice-usd'))->not->toHaveKey('CurrencyRef')
        ->and($push('invoice-missing'))->not->toHaveKey('CurrencyRef');
});

test('outside a sync job, or when the invoice cannot be read, a new customer takes the home currency', function () {
    $connection = quickbooksCompany(quickbooksMultiCurrency(true));
    $http       = quickbooksApi(['GET query*' => quickbooksRows('Customer', []), 'POST customer' => quickbooksEntity('Customer', ['Id' => '70'])]);

    quickbooksCustomerPusher($http)->push($connection, quickbooksCustomer());
    $inJob = quickbooksApi(['GET query*' => quickbooksRows('Customer', []), 'POST customer' => quickbooksEntity('Customer', ['Id' => '70'])]);
    // No invoices table in this database: reading the invoice fails, and is let go.
    AccountingSync::during(quickbooksJob(), str_repeat('b', 40), fn () => quickbooksCustomerPusher($inJob)->push($connection, quickbooksCustomer()));

    expect(quickbooksSent($http, 2))->not->toHaveKey('CurrencyRef')
        ->and(quickbooksSent($inJob, 2))->not->toHaveKey('CurrencyRef');
});
