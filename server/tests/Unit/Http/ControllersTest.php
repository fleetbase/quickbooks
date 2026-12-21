<?php

use Fleetbase\Ledger\Models\AccountingConnection;
use Fleetbase\Ledger\Models\AccountingCredential;
use Fleetbase\QuickBooks\Auth\AppCredentials;
use Fleetbase\QuickBooks\Auth\QuickBooksOAuth;
use Fleetbase\QuickBooks\Http\Controllers\QuickBooksAppController;
use Fleetbase\QuickBooks\Http\Controllers\QuickBooksPageController;
use Fleetbase\QuickBooks\Http\Controllers\QuickBooksProfileController;
use Fleetbase\QuickBooks\Reference\ProfileReader;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Str;

beforeEach(function () {
    quickbooksDatabase();
    config()->set('quickbooks.client_id', 'client-id');
    config()->set('quickbooks.client_secret', 'client-secret');
});

afterEach(function () {
    app()->forgetInstance('session.values');
});

// -- The administrator's setup screen ---------------------------------------------------------

test('the setup screen gets every address to register at Intuit, and where the keys come from', function () {
    expect((new QuickBooksAppController())->show(new AppCredentials())->getData(true))->toBe([
        'redirect_uri'         => 'https://api.example.test/ledger/accounting/quickbooks/callback',
        'redirect_uri_allowed' => true,
        'launch_url'           => 'https://console.example.test/ledger/settings/accounting-sync',
        'reconnect_url'        => 'https://console.example.test/ledger/settings/accounting-sync',
        'disconnect_url'       => 'https://api.example.test/quickbooks/disconnected',
        'webhooks'             => true,
        'webhook_url'          => 'https://api.example.test/ledger/accounting/quickbooks/webhook',
        'webhook_ready'        => false,
        'configured'           => true,
        'source'               => 'env',
        'environment'          => 'production',
    ]);
});

test('a redirect address Intuit would refuse is flagged, an unknown console leaves its addresses empty, and no secret is returned', function () {
    config()->set('quickbooks.redirect_uri', 'http://fleetbase.internal/ledger/accounting/quickbooks/callback');
    config()->set('quickbooks.environment', 'sandbox');
    config()->set('fleetbase.console.host', null);

    $data = (new QuickBooksAppController())->show(new AppCredentials())->getData(true);

    expect($data['redirect_uri_allowed'])->toBeFalse()
        ->and($data['launch_url'])->toBeNull()
        ->and($data['reconnect_url'])->toBeNull()
        ->and($data['environment'])->toBe('sandbox')
        ->and(json_encode($data))->not->toContain('client-secret');
});

test('the setup screen says when the webhook verifier token is set', function () {
    config()->set('quickbooks.webhook_verifier_token', 'verifier-token');

    $data = (new QuickBooksAppController())->show(new AppCredentials())->getData(true);

    expect($data['webhook_ready'])->toBeTrue()
        ->and(json_encode($data))->not->toContain('verifier-token');
});

test('when Ledger cannot say where the API is, the addresses built on it are left empty', function () {
    config()->set('quickbooks.redirect_uri', 'https://qbo.example.test/ledger/accounting/quickbooks/callback');
    app()->bind(Fleetbase\Ledger\Accounting\Services\ConnectionManager::class, fn () => throw new RuntimeException('Ledger is not ready.'));

    try {
        $data = (new QuickBooksAppController())->show(new AppCredentials())->getData(true);
    } finally {
        app()->offsetUnset(Fleetbase\Ledger\Accounting\Services\ConnectionManager::class);
    }

    expect($data['disconnect_url'])->toBeNull()
        ->and($data['webhook_url'])->toBeNull()
        ->and($data['webhooks'])->toBeTrue()
        ->and($data['redirect_uri'])->toBe('https://qbo.example.test/ledger/accounting/quickbooks/callback');
});

test('the test button reports what Intuit made of the keys', function () {
    $oauth = fn (int $status, array $body) => new QuickBooksOAuth(quickbooksHttp(['*' => HttpFactory::response($body, $status)]), new AppCredentials());

    expect((new QuickBooksAppController())->test($oauth(400, ['error' => 'invalid_grant']))->getData(true))->toBe(['ok' => true, 'message' => 'Intuit accepted the client ID and secret.'])
        ->and((new QuickBooksAppController())->test($oauth(401, ['error' => 'invalid_client']))->getData(true)['ok'])->toBeFalse();
});

// -- The Options tab ---------------------------------------------------------------------------

function quickbooksSignedInConnection(array $meta = [], array $profile = [], string $status = AccountingConnection::STATUS_CONNECTED): AccountingConnection
{
    $credential = AccountingCredential::create(['uuid' => (string) Str::uuid(), 'company_uuid' => 'company-1', 'provider' => 'quickbooks', 'kind' => AccountingCredential::KIND_TOKEN, 'access_token' => 'access', 'meta' => $meta]);
    $connection = quickbooksSavedConnection(['company_uuid' => 'company-1', 'status' => $status, 'credential_uuid' => $credential->uuid, 'provider_state' => quickbooksState($profile)], null);
    app()->instance('session.values', ['company' => 'company-1']);

    return $connection;
}

function quickbooksProfileResponse(?HttpFactory $http = null): array
{
    return (new QuickBooksProfileController())->show(new ProfileReader(quickbooksClient($http ?? quickbooksHttp())), new AppCredentials())->getData(true);
}

test('the Options tab is told how the connected company handles tax, numbers and currencies, and when to reconnect', function () {
    quickbooksSignedInConnection(['environment' => 'sandbox', 'refresh_token_hard_expires_at' => '2031-12-01T00:00:00+00:00'], quickbooksCustomNumbers() + quickbooksMultiCurrency());

    expect(quickbooksProfileResponse())->toBe([
        'connected'                     => true,
        'sandbox'                       => true,
        'country'                       => 'US',
        'home_currency'                 => 'USD',
        'tax_mode'                      => 'automated_sales_tax',
        'custom_transaction_numbers'    => true,
        'multi_currency'                => true,
        'refresh_token_hard_expires_at' => '2031-12-01T00:00:00+00:00',
    ]);
});

test('a token without an environment is read with the instance\'s', function () {
    config()->set('quickbooks.environment', 'sandbox');
    quickbooksSignedInConnection();

    expect(quickbooksProfileResponse()['sandbox'])->toBeTrue();
});

test('a company that is not connected, or another company\'s connection, shows nothing', function () {
    quickbooksSignedInConnection([], [], AccountingConnection::STATUS_NEEDS_RECONNECT);
    $needsReconnect = quickbooksProfileResponse();

    app()->instance('session.values', ['company' => 'company-2']);

    expect($needsReconnect)->toBe(['connected' => false])
        ->and(quickbooksProfileResponse())->toBe(['connected' => false]);
});

test('when the profile cannot be read the tab still learns the connection is live', function () {
    $credential = AccountingCredential::create(['uuid' => (string) Str::uuid(), 'company_uuid' => 'company-1', 'provider' => 'quickbooks', 'kind' => AccountingCredential::KIND_TOKEN, 'access_token' => 'access']);
    quickbooksSavedConnection(['company_uuid' => 'company-1', 'credential_uuid' => $credential->uuid, 'provider_state' => null], null);
    app()->instance('session.values', ['company' => 'company-1']);

    $data = quickbooksProfileResponse(quickbooksApi(['GET *' => HttpFactory::response('', 503)]));

    expect($data['connected'])->toBeTrue()
        ->and($data['tax_mode'])->toBeNull()
        ->and($data['refresh_token_hard_expires_at'])->toBeNull();
});

// -- The page Intuit sends a disconnected user to ----------------------------------------------

test('the disconnected page explains what happened and how to connect again', function () {
    $response = (new QuickBooksPageController())->disconnected();

    expect($response->getStatusCode())->toBe(200)
        ->and($response->headers->get('Content-Type'))->toBe('text/html; charset=utf-8')
        ->and($response->getContent())->toContain('QuickBooks is disconnected')->toContain('Accounting sync')->toContain('noindex');
});
