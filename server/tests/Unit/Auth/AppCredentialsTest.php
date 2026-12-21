<?php

use Fleetbase\Ledger\Accounting\AccountingCredentials;
use Fleetbase\QuickBooks\Auth\AppCredentials;

beforeEach(fn () => quickbooksDatabase());

test('nothing is configured until keys come from somewhere', function () {
    $credentials = new AppCredentials();

    expect($credentials->configured())->toBeFalse()
        ->and($credentials->clientId())->toBeNull()
        ->and($credentials->clientSecret())->toBeNull()
        ->and($credentials->source())->toBe(AppCredentials::SOURCE_NONE)
        ->and($credentials->environment())->toBe(AppCredentials::PRODUCTION);
});

test('the environment provides the keys', function () {
    config()->set('quickbooks.client_id', ' env-id ');
    config()->set('quickbooks.client_secret', 'env-secret');
    $credentials = new AppCredentials();

    expect($credentials->configured())->toBeTrue()
        ->and($credentials->clientId())->toBe('env-id')
        ->and($credentials->clientSecret())->toBe('env-secret')
        ->and($credentials->source())->toBe(AppCredentials::SOURCE_ENV);
});

test('what an administrator saved is used when the environment has nothing', function () {
    AccountingCredentials::saveApp('quickbooks', ['client_id' => 'saved-id', 'client_secret' => 'saved-secret']);
    $credentials = new AppCredentials();

    expect($credentials->configured())->toBeTrue()
        ->and($credentials->clientId())->toBe('saved-id')
        ->and($credentials->clientSecret())->toBe('saved-secret')
        ->and($credentials->source())->toBe(AppCredentials::SOURCE_SAVED);
});

test('the environment wins over what was saved, and is never mixed with it', function () {
    AccountingCredentials::saveApp('quickbooks', ['client_id' => 'saved-id', 'client_secret' => 'saved-secret']);

    config()->set('quickbooks.client_id', 'env-id');
    config()->set('quickbooks.client_secret', 'env-secret');
    expect((new AppCredentials())->clientId())->toBe('env-id')
        ->and((new AppCredentials())->clientSecret())->toBe('env-secret')
        ->and((new AppCredentials())->source())->toBe(AppCredentials::SOURCE_ENV);

    // Half an environment is not a pair: the saved pair is used whole.
    config()->set('quickbooks.client_secret', '  ');
    expect((new AppCredentials())->clientId())->toBe('saved-id')
        ->and((new AppCredentials())->clientSecret())->toBe('saved-secret')
        ->and((new AppCredentials())->source())->toBe(AppCredentials::SOURCE_SAVED);
});

test('half-saved keys are not configured', function () {
    AccountingCredentials::saveApp('quickbooks', ['client_id' => 'saved-id']);

    expect((new AppCredentials())->configured())->toBeFalse()
        ->and((new AppCredentials())->source())->toBe(AppCredentials::SOURCE_NONE);
});

test('a database that cannot be read is the same as nothing saved', function () {
    Illuminate\Container\Container::getInstance()->make('db')->connection('testing')->getSchemaBuilder()->drop('ledger_accounting_credentials');

    expect((new AppCredentials())->configured())->toBeFalse()
        ->and((new AppCredentials())->environment())->toBe(AppCredentials::PRODUCTION);
});

// -- Production or sandbox --------------------------------------------------------------------

test('keys from the environment take their environment from config', function (mixed $configured, string $environment) {
    config()->set('quickbooks.client_id', 'env-id');
    config()->set('quickbooks.client_secret', 'env-secret');
    config()->set('quickbooks.environment', $configured);
    // What was saved in the console says the opposite, and is not asked.
    AccountingCredentials::saveApp('quickbooks', ['client_id' => 'saved-id', 'client_secret' => 'saved-secret', 'environment' => $environment === 'sandbox' ? 'production' : 'sandbox']);

    expect((new AppCredentials())->environment())->toBe($environment)
        ->and((new AppCredentials())->isSandbox())->toBe($environment === 'sandbox');
})->with([
    ['production', 'production'],
    ['sandbox', 'sandbox'],
    [' Sandbox ', 'sandbox'],
    ['SANDBOX', 'sandbox'],
    // Anything that is not "sandbox" is production: a typo never sends real keys to nowhere.
    ['development', 'production'],
    ['', 'production'],
    [null, 'production'],
    [true, 'production'],
]);

test('keys saved in the console take the environment saved with them', function () {
    config()->set('quickbooks.environment', 'production');
    AccountingCredentials::saveApp('quickbooks', ['client_id' => 'saved-id', 'client_secret' => 'saved-secret', 'environment' => 'sandbox']);

    expect((new AppCredentials())->environment())->toBe('sandbox');

    // And the other way round: config saying sandbox does not move saved production keys.
    config()->set('quickbooks.environment', 'sandbox');
    AccountingCredentials::saveApp('quickbooks', ['client_id' => 'saved-id', 'client_secret' => 'saved-secret', 'environment' => 'production']);

    expect((new AppCredentials())->environment())->toBe('production');

    AccountingCredentials::saveApp('quickbooks', ['environment' => ''], [['key' => 'environment']]);

    expect((new AppCredentials())->environment())->toBe('production');
});

test('the environment picks the address of the API and of QuickBooks Online', function () {
    config()->set('quickbooks.client_id', 'env-id');
    config()->set('quickbooks.client_secret', 'env-secret');
    $credentials = new AppCredentials();

    expect($credentials->apiUrl())->toBe('https://quickbooks.api.intuit.com')
        ->and($credentials->appUrl())->toBe('https://app.qbo.intuit.com');

    config()->set('quickbooks.environment', 'sandbox');

    expect($credentials->apiUrl())->toBe('https://sandbox-quickbooks.api.intuit.com')
        ->and($credentials->appUrl())->toBe('https://app.sandbox.qbo.intuit.com');

    // An address configured with a slash at its end is used without it.
    config()->set('quickbooks.api_urls.sandbox', 'https://qbo.example.test/');

    expect($credentials->apiUrl())->toBe('https://qbo.example.test');
});

// -- The redirect URI -------------------------------------------------------------------------

test('the redirect URI is the one Ledger built unless the environment overrides it', function () {
    $credentials = new AppCredentials();

    expect($credentials->redirectUri('https://api.example.test/ledger/accounting/quickbooks/callback'))->toBe('https://api.example.test/ledger/accounting/quickbooks/callback');

    config()->set('quickbooks.redirect_uri', ' https://proxy.example.test/quickbooks/callback ');

    expect($credentials->redirectUri('https://api.example.test/ledger/accounting/quickbooks/callback'))->toBe('https://proxy.example.test/quickbooks/callback')
        ->and($credentials->redirectUri())->toBe('https://proxy.example.test/quickbooks/callback');

    config()->set('quickbooks.redirect_uri', '   ');

    expect($credentials->redirectUri('https://api.example.test/ledger/accounting/quickbooks/callback'))->toBe('https://api.example.test/ledger/accounting/quickbooks/callback');
});

test('with nothing passed, Ledger is asked for the redirect URI it would send', function () {
    // Ledger reads its system settings for this; none are stored, so it falls back to APP_URL.
    expect((new AppCredentials())->redirectUri())->toBe('https://api.example.test/ledger/accounting/quickbooks/callback');
});

test('Intuit only redirects to https, or to http on localhost', function () {
    $credentials = new AppCredentials();

    expect($credentials->redirectUriIsAllowed('https://api.example.test/ledger/accounting/quickbooks/callback'))->toBeTrue()
        ->and($credentials->redirectUriIsAllowed('HTTPS://API.EXAMPLE.TEST/callback'))->toBeTrue()
        ->and($credentials->redirectUriIsAllowed('http://localhost:8000/ledger/accounting/quickbooks/callback'))->toBeTrue()
        ->and($credentials->redirectUriIsAllowed('http://127.0.0.1:8000/ledger/accounting/quickbooks/callback'))->toBeFalse()
        ->and($credentials->redirectUriIsAllowed('http://localhost.example.test/callback'))->toBeFalse()
        ->and($credentials->redirectUriIsAllowed('http://api.example.test/ledger/accounting/quickbooks/callback'))->toBeFalse()
        ->and($credentials->redirectUriIsAllowed('not a url'))->toBeFalse()
        ->and($credentials->redirectUriIsAllowed(''))->toBeFalse();
});

test('the webhook verifier token comes from wherever the keys come from', function () {
    $credentials = new AppCredentials();
    expect($credentials->webhookVerifierToken())->toBeNull();

    AccountingCredentials::saveApp('quickbooks', ['client_id' => 'saved-id', 'client_secret' => 'saved-secret', 'webhook_verifier_token' => ' saved-token ']);
    expect($credentials->webhookVerifierToken())->toBe('saved-token');

    // Keys from the environment take the environment's token, never the saved one.
    config()->set('quickbooks.client_id', 'env-id');
    config()->set('quickbooks.client_secret', 'env-secret');
    expect($credentials->webhookVerifierToken())->toBeNull();

    config()->set('quickbooks.webhook_verifier_token', 'env-token');
    expect($credentials->webhookVerifierToken())->toBe('env-token');
});

test('a blank saved webhook verifier token is no token', function () {
    AccountingCredentials::saveApp('quickbooks', ['client_id' => 'saved-id', 'client_secret' => 'saved-secret', 'webhook_verifier_token' => '   ']);

    expect((new AppCredentials())->webhookVerifierToken())->toBeNull();
});
