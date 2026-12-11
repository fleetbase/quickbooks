<?php

use Carbon\CarbonImmutable;
use Fleetbase\Ledger\Accounting\DTO\PushResult;
use Fleetbase\Ledger\Accounting\DTO\SyncError;
use Fleetbase\Ledger\Models\AccountingLink;
use Fleetbase\QuickBooks\Client\QuickBooksRequestException;
use Fleetbase\QuickBooks\Mappers\InvoiceMapper;
use Fleetbase\QuickBooks\Push\InvoicePusher;
use Illuminate\Http\Client\Factory as HttpFactory;

beforeEach(function () {
    quickbooksDatabase();
    $this->connection = quickbooksCompany([], quickbooksItemState());
    quickbooksDefaultMappings($this->connection);
    $this->customer = quickbooksLink(['local_type' => AccountingLink::TYPE_CUSTOMER, 'local_uuid' => 'customer-1', 'external_id' => '58']);
});

function quickbooksInvoicePusher(HttpFactory $http): InvoicePusher
{
    $parts = quickbooksParts($http);

    return new InvoicePusher($parts['client'], new InvoiceMapper(), $parts['items'], $parts['profiles'], $parts['links']);
}

/** An invoice as QuickBooks returns it. */
function quickbooksSavedInvoice(array $overrides = []): array
{
    return array_merge([
        'Id'          => '145',
        'SyncToken'   => '0',
        'DocNumber'   => '1001',
        'TotalAmt'    => 110,
        'Balance'     => 110,
        'CustomerRef' => ['value' => '58'],
        'PrivateNote' => 'Fleetbase invoice INV-0001 (invoice_abc123)',
        'MetaData'    => ['LastUpdatedTime' => '2026-12-11T02:00:00-08:00'],
        'Line'        => [['Id' => '1', 'DetailType' => 'SalesItemLineDetail'], ['DetailType' => 'SubTotalLineDetail']],
    ], $overrides);
}

test('a new invoice is created and linked with what QuickBooks assigned', function () {
    $http = quickbooksApi(['POST invoice' => HttpFactory::response(quickbooksEntity('Invoice', quickbooksSavedInvoice()), 200, ['intuit_tid' => 'tid-1'])]);

    $result = quickbooksInvoicePusher($http)->push($this->connection, quickbooksInvoice(), $this->customer);

    expect(quickbooksCalls($http))->toBe(['POST invoice'])
        ->and(quickbooksSent($http, 0)['CustomerRef'])->toBe(['value' => '58'])
        ->and(quickbooksSent($http, 0)['Line'][0]['SalesItemLineDetail']['ItemRef'])->toBe(['value' => 'item-9'])
        ->and($result->state)->toBe(PushResult::SYNCED)
        ->and($result->externalId)->toBe('145')
        ->and($result->externalType)->toBe('Invoice')
        ->and($result->externalNumber)->toBe('1001')
        ->and($result->externalUrl)->toBe('https://app.qbo.intuit.com/app/invoice?txnId=145')
        ->and($result->externalUpdatedAt?->toIso8601String())->toBe('2026-12-11T10:00:00+00:00')
        ->and($result->attributes)->toBe(['line_ids' => ['item-1' => '1']])
        ->and($result->providerStatus)->toBe(200)
        ->and($result->correlationId)->toBe('tid-1');
});

test('a total that differs from Ledger\'s is flagged for a person, and the invoice stays linked', function () {
    $http = quickbooksApi(['POST invoice' => quickbooksEntity('Invoice', quickbooksSavedInvoice(['TotalAmt' => 108.25]))]);

    $result = quickbooksInvoicePusher($http)->push($this->connection, quickbooksInvoice(), $this->customer);

    expect($result->state)->toBe(PushResult::NEEDS_ATTENTION)
        ->and($result->externalId)->toBe('145')
        ->and($result->message)->toContain('108.25 USD')->toContain('110.00 USD')->toContain('1.75 USD');
});

test('nothing is sent for a customer that is not linked, a customer in another currency, or a missing sales account', function () {
    $http = quickbooksHttp();

    $unlinked = quickbooksSyncError(fn () => quickbooksInvoicePusher($http)->push($this->connection, quickbooksInvoice(), quickbooksLink(['local_type' => 'customer', 'external_id' => null])));
    $currency = quickbooksSyncError(fn () => quickbooksInvoicePusher($http)->push($this->connection, quickbooksInvoice(), quickbooksLink(['local_type' => 'customer', 'external_id' => '58', 'data' => ['currency' => 'EUR']])));
    $bare     = quickbooksCompany([], quickbooksItemState());
    $unmapped = quickbooksSyncError(fn () => quickbooksInvoicePusher($http)->push($bare, quickbooksInvoice(), $this->customer));

    expect($unlinked->code)->toBe('customer_not_linked')
        ->and($currency->class)->toBe(SyncError::FIX_RECORD)
        ->and($currency->code)->toBe('customer_currency_mismatch')
        ->and($currency->message)->toContain('EUR customer')
        ->and($unmapped->class)->toBe(SyncError::FIX_MAPPING);
    $http->assertNothingSent();
});

test('a stale profile is read before the invoice is built', function () {
    $connection = quickbooksCompany(['fetched_at' => '2020-01-01T00:00:00+00:00'], quickbooksItemState());
    quickbooksDefaultMappings($connection);
    $http = quickbooksApi([
        'GET companyinfo/*' => quickbooksEntity('CompanyInfo', ['CompanyName' => 'Acme', 'Country' => 'US']),
        'GET preferences'   => quickbooksEntity('Preferences', ['TaxPrefs' => ['UsingSalesTax' => true, 'PartnerTaxEnabled' => true], 'SalesFormsPrefs' => ['CustomTxnNumbers' => true], 'CurrencyPrefs' => ['HomeCurrency' => ['value' => 'USD']]]),
        'POST invoice'      => quickbooksEntity('Invoice', quickbooksSavedInvoice(['DocNumber' => 'INV-0001'])),
    ]);

    quickbooksInvoicePusher($http)->push($connection, quickbooksInvoice(), $this->customer);

    expect(quickbooksCalls($http))->toBe(['GET companyinfo/' . QUICKBOOKS_TEST_REALM, 'GET preferences', 'POST invoice'])
        ->and(quickbooksSent($http, 2)['DocNumber'])->toBe('INV-0001');
});

test('a number already taken by this very invoice, from an earlier attempt, is linked instead of failing', function () {
    $connection = quickbooksCompany(quickbooksCustomNumbers(), quickbooksItemState());
    quickbooksDefaultMappings($connection);
    $http = quickbooksApi([
        'POST invoice' => quickbooksRefusal('6140', 'Duplicate Document Number Error'),
        'GET query*'   => quickbooksRows('Invoice', [
            quickbooksSavedInvoice(['Id' => '90', 'PrivateNote' => 'Fleetbase invoice INV-0001 (invoice_other)']),
            quickbooksSavedInvoice(['Id' => '91', 'PrivateNote' => 'Fleetbase invoice INV-0001 (invoice_abc123) https://console.example.test/x']),
        ]),
    ]);

    $result = quickbooksInvoicePusher($http)->push($connection, quickbooksInvoice(), $this->customer);

    expect($result->externalId)->toBe('91')
        ->and(quickbooksCalls($http)[1])->toBe("GET query?query=select * from Invoice where DocNumber = 'INV-0001'")
        ->and($result->providerStatus)->toBeNull();
});

test('a number taken by another invoice is QuickBooks\'s refusal, unchanged', function () {
    $connection = quickbooksCompany(quickbooksCustomNumbers(), quickbooksItemState());
    quickbooksDefaultMappings($connection);
    $http = quickbooksApi([
        'POST invoice' => quickbooksRefusal('6140', 'Duplicate Document Number Error'),
        'GET query*'   => quickbooksRows('Invoice', [quickbooksSavedInvoice(['PrivateNote' => 'Typed in by hand'])]),
    ]);

    expect(fn () => quickbooksInvoicePusher($http)->push($connection, quickbooksInvoice(), $this->customer))
        ->toThrow(fn (QuickBooksRequestException $e) => expect($e->hasFaultCode('6140'))->toBeTrue());
});

test('a refusal of a new invoice that is not about its number is not looked into', function () {
    $http = quickbooksApi(['POST invoice' => quickbooksRefusal('6000', 'A business validation error has occurred')]);

    expect(fn () => quickbooksInvoicePusher($http)->push($this->connection, quickbooksInvoice(), $this->customer))->toThrow(QuickBooksRequestException::class);
    expect(quickbooksCalls($http))->toBe(['POST invoice']);
});

test('an update reads the invoice first and sends a sparse update with its sync token and line ids', function () {
    $link = quickbooksLink(['external_updated_at' => CarbonImmutable::parse('2026-12-11T10:00:00Z'), 'data' => ['line_ids' => ['item-1' => '1']]]);
    $http = quickbooksApi([
        'GET invoice/145' => quickbooksEntity('Invoice', quickbooksSavedInvoice(['SyncToken' => '3'])),
        'POST invoice'    => quickbooksEntity('Invoice', quickbooksSavedInvoice(['SyncToken' => '4'])),
    ]);

    $result = quickbooksInvoicePusher($http)->push($this->connection, quickbooksInvoice(), $this->customer, $link);
    $sent   = quickbooksSent($http, 1);

    expect(quickbooksCalls($http))->toBe(['GET invoice/145', 'POST invoice'])
        ->and($sent['Id'])->toBe('145')
        ->and($sent['SyncToken'])->toBe('3')
        ->and($sent['sparse'])->toBeTrue()
        ->and($sent['Line'][0]['Id'])->toBe('1')
        ->and($result->state)->toBe(PushResult::SYNCED);
});

test('an update is refused when the invoice was voided, deleted, paid or changed in QuickBooks', function (array $there, string $code) {
    $link = quickbooksLink(['external_updated_at' => CarbonImmutable::parse('2026-12-11T10:00:00Z')]);
    $http = quickbooksApi(['GET invoice/145' => $there === [] ? quickbooksRefusal('610', 'Object Not Found') : quickbooksEntity('Invoice', quickbooksSavedInvoice($there))]);

    $error = quickbooksSyncError(fn () => quickbooksInvoicePusher($http)->push($this->connection, quickbooksInvoice(), $this->customer, $link));

    expect($error->class)->toBe(SyncError::FIX_RECORD)
        ->and($error->code)->toBe($code)
        ->and(quickbooksCalls($http))->toBe(['GET invoice/145']);
})->with([
    'voided'          => [['TotalAmt' => 0, 'Balance' => 0, 'PrivateNote' => 'Voided'], SyncError::CODE_DELETED_THERE],
    'deleted'         => [[], SyncError::CODE_DELETED_THERE],
    'paid'            => [['LinkedTxn' => [['TxnId' => '77', 'TxnType' => 'Payment']]], SyncError::CODE_LOCKED_THERE],
    'part paid'       => [['Balance' => 60], SyncError::CODE_LOCKED_THERE],
    'changed there'   => [['MetaData' => ['LastUpdatedTime' => '2026-12-11T03:00:00-08:00']], SyncError::CODE_CHANGED_THERE],
]);

test('after Overwrite (no stored time) a change in QuickBooks is overwritten', function () {
    $link = quickbooksLink(['external_updated_at' => null]);
    $http = quickbooksApi([
        'GET invoice/145' => quickbooksEntity('Invoice', quickbooksSavedInvoice(['MetaData' => ['LastUpdatedTime' => '2026-12-11T09:00:00-08:00']])),
        'POST invoice'    => quickbooksEntity('Invoice', quickbooksSavedInvoice()),
    ]);

    expect(quickbooksInvoicePusher($http)->push($this->connection, quickbooksInvoice(), $this->customer, $link)->state)->toBe(PushResult::SYNCED);
});

test('a stale sync token is answered with one read and one resend', function () {
    $link = quickbooksLink();
    $http = quickbooksApi([
        'GET invoice/145' => quickbooksInTurn(
            HttpFactory::response(quickbooksEntity('Invoice', quickbooksSavedInvoice(['SyncToken' => '3']))),
            HttpFactory::response(quickbooksEntity('Invoice', quickbooksSavedInvoice(['SyncToken' => '5']))),
        ),
        'POST invoice' => quickbooksInTurn(
            quickbooksRefusal('5010', 'Stale Object Error'),
            HttpFactory::response(quickbooksEntity('Invoice', quickbooksSavedInvoice(['SyncToken' => '6']))),
        ),
    ]);

    $result = quickbooksInvoicePusher($http)->push($this->connection, quickbooksInvoice(), $this->customer, $link);

    expect(quickbooksCalls($http))->toBe(['GET invoice/145', 'POST invoice', 'GET invoice/145', 'POST invoice'])
        ->and(quickbooksSent($http, 3)['SyncToken'])->toBe('5')
        ->and($result->state)->toBe(PushResult::SYNCED);
});

test('a second stale sync token is left to the queue', function () {
    $http = quickbooksApi([
        'GET invoice/145' => quickbooksEntity('Invoice', quickbooksSavedInvoice()),
        'POST invoice'    => quickbooksRefusal('5010', 'Stale Object Error'),
    ]);

    expect(fn () => quickbooksInvoicePusher($http)->push($this->connection, quickbooksInvoice(), $this->customer, quickbooksLink()))->toThrow(QuickBooksRequestException::class);
    expect(quickbooksCalls($http))->toHaveCount(4);
});

test('an update in a closed period is marked as locked there', function () {
    $http = quickbooksApi([
        'GET invoice/145' => quickbooksEntity('Invoice', quickbooksSavedInvoice()),
        'POST invoice'    => quickbooksRefusal('6200', 'Closed period'),
    ]);

    $error = quickbooksSyncError(fn () => quickbooksInvoicePusher($http)->push($this->connection, quickbooksInvoice(), $this->customer, quickbooksLink()));

    expect($error->code)->toBe(SyncError::CODE_LOCKED_THERE);
});

test('a link to a record no longer there is not updated but created again', function () {
    $http = quickbooksApi(['POST invoice' => quickbooksEntity('Invoice', quickbooksSavedInvoice(['Id' => '146']))]);

    $result = quickbooksInvoicePusher($http)->push($this->connection, quickbooksInvoice(), $this->customer, quickbooksLink(['state' => AccountingLink::STATE_DELETED_THERE]));

    expect($result->externalId)->toBe('146')
        ->and(quickbooksSent($http, 0))->not->toHaveKey('Id');
});

test('when the item on the lines was deleted in QuickBooks it is forgotten and the push retried', function () {
    $http = quickbooksApi([
        'POST invoice'    => quickbooksRefusal('2500', 'Invalid Reference Id', 'Invalid Reference Id : Something you are trying to use has been made inactive'),
        'GET item/item-9' => quickbooksEntity('Item', ['Id' => 'item-9', 'Active' => false]),
    ]);

    $error = quickbooksSyncError(fn () => quickbooksInvoicePusher($http)->push($this->connection, quickbooksInvoice(), $this->customer));

    expect($error->class)->toBe(SyncError::RETRY)
        ->and($error->code)->toBe('item_missing')
        ->and($error->providerStatus)->toBe(400)
        ->and($this->connection->fresh()->state('service_item'))->toBeNull();
});

test('an invalid reference that is not the item is left to the classifier, and the item is kept', function () {
    $http = quickbooksApi([
        'POST invoice'    => quickbooksRefusal('2500', 'Invalid Reference Id'),
        'GET item/item-9' => quickbooksEntity('Item', ['Id' => 'item-9', 'Active' => true]),
    ]);

    expect(fn () => quickbooksInvoicePusher($http)->push($this->connection, quickbooksInvoice(), $this->customer))
        ->toThrow(fn (QuickBooksRequestException $e) => expect($e->hasFaultCode('2500'))->toBeTrue());
    expect($this->connection->fresh()->state('service_item.id'))->toBe('item-9');
});

test('an answer without the invoice is an error', function () {
    $http = quickbooksApi(['POST invoice' => quickbooksEntity('Invoice', [])]);

    expect(fn () => quickbooksInvoicePusher($http)->push($this->connection, quickbooksInvoice(), $this->customer))->toThrow(RuntimeException::class, 'without the invoice');
});

test('voiding sends QuickBooks\'s void with the current sync token', function () {
    $http = quickbooksApi([
        'GET invoice/145'                => quickbooksEntity('Invoice', quickbooksSavedInvoice(['SyncToken' => '2'])),
        'POST invoice?operation=void'    => quickbooksEntity('Invoice', quickbooksSavedInvoice(['TotalAmt' => 0, 'Balance' => 0, 'PrivateNote' => 'Voided'])),
    ]);

    $result = quickbooksInvoicePusher($http)->void($this->connection, quickbooksInvoice(), quickbooksLink());

    expect(quickbooksCalls($http))->toBe(['GET invoice/145', 'POST invoice?operation=void'])
        ->and(quickbooksSent($http, 1))->toBe(['Id' => '145', 'SyncToken' => '2'])
        ->and($result->state)->toBe(PushResult::VOIDED)
        ->and($result->externalId)->toBe('145');
});

test('an invoice already voided or gone in QuickBooks counts as voided without a write', function (bool $gone) {
    $http = quickbooksApi(['GET invoice/145' => $gone ? quickbooksRefusal('610', 'Object Not Found') : quickbooksEntity('Invoice', quickbooksSavedInvoice(['TotalAmt' => 0, 'PrivateNote' => 'Voided']))]);

    $result = quickbooksInvoicePusher($http)->void($this->connection, quickbooksInvoice(), quickbooksLink(['external_number' => '1001']));

    expect($result->state)->toBe(PushResult::VOIDED)
        ->and($result->externalId)->toBe('145')
        ->and(quickbooksCalls($http))->toBe(['GET invoice/145']);
})->with(['voided' => false, 'gone' => true]);

test('an invoice with a payment in QuickBooks is not voided there, and a person is asked', function () {
    $http = quickbooksApi(['GET invoice/145' => quickbooksEntity('Invoice', quickbooksSavedInvoice(['Balance' => 0, 'LinkedTxn' => [['TxnId' => '77', 'TxnType' => 'Payment']]]))]);

    $result = quickbooksInvoicePusher($http)->void($this->connection, quickbooksInvoice(), quickbooksLink());

    expect($result->state)->toBe(PushResult::NEEDS_ATTENTION)
        ->and($result->message)->toContain('payment or credit')
        ->and(quickbooksCalls($http))->toBe(['GET invoice/145']);
});

test('an invoice never sent has nothing to void', function () {
    $http = quickbooksHttp();

    expect(quickbooksInvoicePusher($http)->void($this->connection, quickbooksInvoice(), quickbooksLink(['external_id' => null]))->state)->toBe(PushResult::SKIPPED);
    $http->assertNothingSent();
});
