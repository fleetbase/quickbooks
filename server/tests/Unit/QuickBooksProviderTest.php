<?php

use Fleetbase\Ledger\Accounting\AccountingSyncException;
use Fleetbase\Ledger\Accounting\Capability;
use Fleetbase\Ledger\Accounting\DTO\PushResult;
use Fleetbase\Ledger\Accounting\DTO\SyncError;
use Fleetbase\Ledger\Models\AccountingCredential;
use Fleetbase\Ledger\Models\AccountingLink;
use Fleetbase\QuickBooks\Auth\AppCredentials;
use Fleetbase\QuickBooks\Auth\QuickBooksOAuth;
use Fleetbase\QuickBooks\Client\QuickBooksRequestException;
use Fleetbase\QuickBooks\Mappers\CustomerMapper;
use Fleetbase\QuickBooks\Mappers\InvoiceMapper;
use Fleetbase\QuickBooks\Mappers\PaymentMapper;
use Fleetbase\QuickBooks\Push\CustomerPusher;
use Fleetbase\QuickBooks\Push\InvoicePusher;
use Fleetbase\QuickBooks\Push\PaymentPusher;
use Fleetbase\QuickBooks\QuickBooksProvider;
use Fleetbase\QuickBooks\Reference\ReferenceFetcher;
use Fleetbase\QuickBooks\Support\QuickBooksErrorClassifier;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request;

beforeEach(function () {
    quickbooksDatabase();
    config()->set('quickbooks.client_id', 'client-id');
    config()->set('quickbooks.client_secret', 'client-secret');
});

/** The provider with every collaborator on one fake HTTP client. */
function quickbooksProvider(HttpFactory $http): QuickBooksProvider
{
    $parts       = quickbooksParts($http);
    $credentials = new AppCredentials();

    return new QuickBooksProvider(
        $credentials,
        new QuickBooksOAuth($http, $credentials),
        new CustomerPusher($parts['client'], new CustomerMapper(), $parts['links'], $parts['profiles']),
        new InvoicePusher($parts['client'], new InvoiceMapper(), $parts['items'], $parts['profiles'], $parts['links']),
        new PaymentPusher($parts['client'], new PaymentMapper(), $parts['profiles'], $parts['links']),
        new ReferenceFetcher($parts['client'], $parts['profiles']),
        $parts['profiles'],
        new QuickBooksErrorClassifier(),
        $parts['links'],
    );
}

function quickbooksCredential(?string $refreshToken = 'refresh-token', ?string $accessToken = 'access-token'): AccountingCredential
{
    return (new AccountingCredential())->forceFill(['kind' => AccountingCredential::KIND_TOKEN, 'access_token' => $accessToken, 'refresh_token' => $refreshToken]);
}

test('QuickBooks Online pushes customers, invoices and payments, and pulls nothing back', function () {
    $provider = quickbooksProvider(quickbooksHttp());

    expect($provider->key())->toBe('quickbooks')
        ->and($provider->label())->toBe('QuickBooks Online')
        ->and($provider->capabilities())->toBe([
            Capability::PUSH_CONTACTS     => true,
            Capability::PUSH_INVOICES     => true,
            Capability::UPDATE_INVOICES   => true,
            Capability::VOID_INVOICES     => true,
            Capability::PUSH_PAYMENTS     => true,
            Capability::PULL_PAYMENTS     => false,
            Capability::MULTIPLE_TENANTS  => false,
            Capability::ADMIN_CREDENTIALS => true,
        ]);
});

test('an administrator enters a client id, a secret and the environment the keys are for', function () {
    $fields = quickbooksProvider(quickbooksHttp())->credentialFields();

    expect(array_column($fields, 'key'))->toBe(['client_id', 'client_secret', 'environment'])
        ->and($fields[1]['secret'])->toBeTrue()
        ->and($fields[0])->not->toHaveKey('secret')
        ->and($fields[2])->not->toHaveKey('secret');
});

test('it is configured, and says where its keys come from', function () {
    $provider = quickbooksProvider(quickbooksHttp());

    expect($provider->isConfigured())->toBeTrue()->and($provider->credentialSource())->toBe('env');

    config()->set('quickbooks.client_secret', null);
    expect($provider->isConfigured())->toBeFalse()->and($provider->credentialSource())->toBe('none');
});

test('tax codes are asked for only where the company uses them', function () {
    $provider = quickbooksProvider(quickbooksHttp());

    expect($provider->mappingNeeds(quickbooksCompany(quickbooksUsAutomatedTax())))->toBe(['sales_account' => true, 'payment_accounts' => true, 'tax_rates' => false])
        ->and($provider->mappingNeeds(quickbooksCompany(quickbooksNoSalesTax()))['tax_rates'])->toBeFalse()
        ->and($provider->mappingNeeds(quickbooksCompany(quickbooksUsManualTax()))['tax_rates'])->toBeTrue()
        ->and($provider->mappingNeeds(quickbooksCompany(quickbooksNonUsTax()))['tax_rates'])->toBeTrue();
});

test('a company whose profile is not known yet is read, and when that fails every mapping is asked for', function () {
    $read = quickbooksProvider(quickbooksApi([
        'GET companyinfo/*' => quickbooksEntity('CompanyInfo', ['Country' => 'US']),
        'GET preferences'   => quickbooksEntity('Preferences', ['TaxPrefs' => ['UsingSalesTax' => true, 'PartnerTaxEnabled' => true]]),
    ]));
    $failing = quickbooksProvider(quickbooksApi(['GET *' => HttpFactory::response('', 503)]));

    expect($read->mappingNeeds(quickbooksSavedConnection(['company_uuid' => 'c-read', 'provider_state' => null]))['tax_rates'])->toBeFalse()
        ->and($failing->mappingNeeds(quickbooksSavedConnection(['company_uuid' => 'c-fail', 'provider_state' => null])))->toBe(['sales_account' => true, 'payment_accounts' => true, 'tax_rates' => true]);
});

test('the authorisation address is Intuit\'s', function () {
    $url = quickbooksProvider(quickbooksHttp())->authorizeUrl('state-1', 'https://api.example.test/ledger/accounting/quickbooks/callback');

    expect($url)->toStartWith('https://appcenter.intuit.com/connect/oauth2?')->toContain('state=state-1');
});

test('the callback trades the code for tokens and describes the one company that was connected', function () {
    $http = quickbooksHttp([
        QUICKBOOKS_TEST_TOKEN_URL  => HttpFactory::response(['access_token' => 'new-access', 'refresh_token' => 'new-refresh', 'expires_in' => 3600, 'x_refresh_token_expires_in' => 8726400]),
        QUICKBOOKS_TEST_API . '/*' => HttpFactory::response(quickbooksEntity('CompanyInfo', ['CompanyName' => 'Acme Freight LLC', 'Country' => 'US'])),
    ]);

    $result = quickbooksProvider($http)->handleCallback(['code' => 'auth-code', 'state' => 's', 'realmId' => QUICKBOOKS_TEST_REALM], 'https://api.example.test/ledger/accounting/quickbooks/callback');

    expect($result->tokens->accessToken)->toBe('new-access')
        ->and($result->tenants)->toHaveCount(1)
        ->and($result->tenants[0]->id)->toBe(QUICKBOOKS_TEST_REALM)
        ->and($result->tenants[0]->name)->toBe('Acme Freight LLC')
        ->and($result->tenants[0]->country)->toBe('US');
    $http->assertSent(fn (Request $request) => str_contains($request->url(), '/companyinfo/' . QUICKBOOKS_TEST_REALM) && $request->hasHeader('Authorization', 'Bearer new-access'));
});

test('a callback that is a refusal, or lacks the code or the company, says so without calling Intuit', function (array $query, string $message) {
    $http = quickbooksHttp();

    expect(fn () => quickbooksProvider($http)->handleCallback($query, 'https://api.example.test/cb'))->toThrow(RuntimeException::class, $message);
    $http->assertNothingSent();
})->with([
    'declined'   => [['error' => 'access_denied'], 'the request was declined in QuickBooks'],
    'other'      => [['error' => 'server_error'], '(server_error)'],
    'no code'    => [['realmId' => '1'], 'without an authorisation code'],
    'no company' => [['code' => 'c'], 'which company was connected'],
    'odd realm'  => [['code' => 'c', 'realmId' => ['1']], 'which company was connected'],
]);

test('a refresh returns the new tokens', function () {
    $http = quickbooksHttp([QUICKBOOKS_TEST_TOKEN_URL => HttpFactory::response(['access_token' => 'a2', 'refresh_token' => 'r2', 'expires_in' => 3600])]);

    $tokens = quickbooksProvider($http)->refresh(quickbooksCredential());

    expect($tokens->accessToken)->toBe('a2')->and($tokens->refreshToken)->toBe('r2');
});

test('a refresh that Intuit refuses asks for a reconnect, and wrong app keys are left for an administrator', function () {
    $refused = quickbooksSyncError(fn () => quickbooksProvider(quickbooksHttp(['*' => HttpFactory::response(['error' => 'invalid_grant'], 400)]))->refresh(quickbooksCredential()));
    $keys    = quickbooksSyncError(fn () => quickbooksProvider(quickbooksHttp(['*' => HttpFactory::response(['error' => 'invalid_client'], 401)]))->refresh(quickbooksCredential()));
    $none    = quickbooksSyncError(fn () => quickbooksProvider(quickbooksHttp())->refresh(quickbooksCredential(null)));

    expect($refused->class)->toBe(SyncError::REAUTHORISE)
        ->and($refused->code)->toBe('refresh_refused')
        ->and($refused->message)->toContain('100 days')
        ->and($refused->providerStatus)->toBe(400)
        ->and($keys->class)->toBe(SyncError::RETRY)
        ->and($keys->code)->toBe('invalid_client')
        ->and($none->class)->toBe(SyncError::REAUTHORISE)
        ->and($none->code)->toBe('no_refresh_token');
});

test('a refresh that meets a busy or unavailable Intuit is left to the classifier, not taken for a refusal', function (int $status) {
    $provider = quickbooksProvider(quickbooksHttp(['*' => HttpFactory::response(['error' => 'whatever'], $status)]));

    expect(fn () => $provider->refresh(quickbooksCredential()))->toThrow(QuickBooksRequestException::class);
})->with([429, 403, 503]);

test('disconnecting revokes the refresh token, and a failure there does not stop the disconnect', function () {
    $ok     = quickbooksHttp(['*' => HttpFactory::response('', 200)]);
    $failed = quickbooksHttp(['*' => HttpFactory::response(['error' => 'invalid_token'], 400)]);

    quickbooksProvider($ok)->disconnect(quickbooksConnection());
    quickbooksProvider($failed)->disconnect(quickbooksConnection());

    $ok->assertSent(fn (Request $request) => $request->url() === 'https://developer.api.intuit.com/v2/oauth2/tokens/revoke' && $request->data() === ['token' => 'refresh-token']);
    expect($failed->recorded())->toHaveCount(1);
});

test('without a token, or without app keys, there is nothing to revoke', function () {
    $http = quickbooksHttp();

    quickbooksProvider($http)->disconnect(quickbooksConnection([], null));
    config()->set('quickbooks.client_id', null);
    quickbooksProvider($http)->disconnect(quickbooksConnection());

    $http->assertNothingSent();
});

test('the pushes, the lists, the classifier and the links are handed to the classes that know them', function () {
    $connection = quickbooksCompany([], quickbooksItemState());
    quickbooksDefaultMappings($connection);
    $http = quickbooksApi([
        'GET invoice/145'             => quickbooksEntity('Invoice', ['Id' => '145', 'TotalAmt' => 110, 'Balance' => 110, 'CustomerRef' => ['value' => '58'], 'SyncToken' => '0']),
        'POST invoice?operation=void' => quickbooksEntity('Invoice', ['Id' => '145', 'TotalAmt' => 0]),
        'POST invoice'                => quickbooksEntity('Invoice', ['Id' => '145', 'TotalAmt' => 110]),
        'POST payment'                => quickbooksEntity('Payment', ['Id' => '300']),
        'GET query*'                  => quickbooksRows('Account', []),
    ]);
    $provider = quickbooksProvider($http);
    $customer = quickbooksLink(['local_type' => AccountingLink::TYPE_CUSTOMER, 'external_id' => '58']);

    expect($provider->pushContact($connection, quickbooksCustomer(), $customer)->externalId)->toBe('58')
        ->and($provider->pushInvoice($connection, quickbooksInvoice(), $customer)->externalId)->toBe('145')
        ->and($provider->pushPayment($connection, quickbooksPayment(), quickbooksInvoice(), quickbooksLink())->externalId)->toBe('300')
        ->and($provider->voidInvoice($connection, quickbooksInvoice(), quickbooksLink())->state)->toBe(PushResult::VOIDED)
        ->and($provider->fetchReferenceData($connection, 'account'))->toBe([])
        ->and($provider->classify(AccountingSyncException::giveUp('No.', 'x'))->code)->toBe('x')
        ->and($provider->deepLink($connection, quickbooksLink()))->toBe('https://app.qbo.intuit.com/app/invoice?txnId=145');
});
