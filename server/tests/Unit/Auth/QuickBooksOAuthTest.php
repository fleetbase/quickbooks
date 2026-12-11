<?php

use Carbon\CarbonImmutable;
use Fleetbase\Ledger\Accounting\DTO\Tenant;
use Fleetbase\QuickBooks\Auth\AppCredentials;
use Fleetbase\QuickBooks\Auth\QuickBooksOAuth;
use Fleetbase\QuickBooks\Client\QuickBooksRequestException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request;

beforeEach(function () {
    CarbonImmutable::setTestNow('2026-12-11 10:00:00');
    config()->set('quickbooks.client_id', 'client-id');
    config()->set('quickbooks.client_secret', 'client-secret');
});

afterEach(fn () => CarbonImmutable::setTestNow());

function quickbooksOAuth(HttpFactory $http): QuickBooksOAuth
{
    return new QuickBooksOAuth($http, new AppCredentials());
}

/** App credentials whose saved values come from the test instead of the database. */
class AppCredentialsWithoutDatabase extends AppCredentials
{
    public static array $saved = [];

    protected function saved(): array
    {
        return static::$saved;
    }
}

const QUICKBOOKS_TEST_REDIRECT = 'https://api.example.test/ledger/accounting/quickbooks/callback';

/** What Intuit's token endpoint answers with. */
function quickbooksTokens(array $overrides = []): array
{
    return array_merge([
        'token_type'                 => 'bearer',
        'access_token'               => 'access-1',
        'refresh_token'              => 'refresh-1',
        'expires_in'                 => 3600,
        'x_refresh_token_expires_in' => 8726400,
    ], $overrides);
}

// -- Sending the user to Intuit ---------------------------------------------------------------

test('the authorise URL asks Intuit for a code with the one scope sync needs', function () {
    $url = quickbooksOAuth(quickbooksHttp())->authorizeUrl('state-123', QUICKBOOKS_TEST_REDIRECT);
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

    expect($url)->toStartWith('https://appcenter.intuit.com/connect/oauth2?')
        ->and($query)->toBe([
            'client_id'     => 'client-id',
            'response_type' => 'code',
            'scope'         => 'com.intuit.quickbooks.accounting',
            'redirect_uri'  => QUICKBOOKS_TEST_REDIRECT,
            'state'         => 'state-123',
        ]);
});

test('several scopes are separated by %20, and an authorise address that ends in a question mark is not doubled', function () {
    config()->set('quickbooks.scopes', ['com.intuit.quickbooks.accounting', 'openid']);
    config()->set('quickbooks.authorize_url', 'https://appcenter.intuit.com/connect/oauth2?');

    $url = quickbooksOAuth(quickbooksHttp())->authorizeUrl('a state', QUICKBOOKS_TEST_REDIRECT);

    expect($url)->toStartWith('https://appcenter.intuit.com/connect/oauth2?client_id=client-id&')
        ->toContain('scope=com.intuit.quickbooks.accounting%20openid')
        ->toContain('state=a%20state');
});

test('the redirect URI from the environment replaces the one Ledger built', function () {
    config()->set('quickbooks.redirect_uri', 'https://proxy.example.test/callback');

    expect(quickbooksOAuth(quickbooksHttp())->authorizeUrl('s', QUICKBOOKS_TEST_REDIRECT))->toContain('redirect_uri=https%3A%2F%2Fproxy.example.test%2Fcallback');
});

test('nobody is sent to Intuit without app keys or with a redirect URI Intuit would refuse', function () {
    expect(fn () => quickbooksOAuth(quickbooksHttp())->authorizeUrl('s', 'http://api.example.test/ledger/accounting/quickbooks/callback'))
        ->toThrow(RuntimeException::class, "Intuit only accepts an https redirect URI, and this instance's is http://api.example.test/ledger/accounting/quickbooks/callback.");

    config()->set('quickbooks.client_secret', null);
    AppCredentialsWithoutDatabase::$saved = [];

    expect(fn () => (new QuickBooksOAuth(quickbooksHttp(), new AppCredentialsWithoutDatabase()))->authorizeUrl('s', QUICKBOOKS_TEST_REDIRECT))
        ->toThrow(RuntimeException::class, 'An administrator must add the keys of an Intuit app');
});

// -- Trading the code for tokens --------------------------------------------------------------

test('a code is exchanged for tokens that say until when each is good', function () {
    $http = quickbooksHttp([QUICKBOOKS_TEST_TOKEN_URL => HttpFactory::response(quickbooksTokens(['x_refresh_token_hard_expires_in' => 157680000]))]);

    $tokens = quickbooksOAuth($http)->exchangeCode('the-code', QUICKBOOKS_TEST_REDIRECT);

    expect($tokens->accessToken)->toBe('access-1')
        ->and($tokens->refreshToken)->toBe('refresh-1')
        ->and($tokens->expiresAt->format('Y-m-d H:i:s'))->toBe('2026-12-11 11:00:00')
        // 101 days, as Intuit said.
        ->and($tokens->refreshExpiresAt->format('Y-m-d H:i:s'))->toBe('2027-03-22 10:00:00')
        ->and($tokens->scopes)->toBe(['com.intuit.quickbooks.accounting'])
        ->and($tokens->subject)->toBeNull()
        // 1825 days from now: after that no refresh works.
        ->and($tokens->meta)->toBe(['environment' => 'production', 'refresh_token_hard_expires_at' => '2031-12-10T10:00:00+00:00']);

    $http->assertSent(function (Request $request) {
        return $request->method() === 'POST'
            && $request->url() === QUICKBOOKS_TEST_TOKEN_URL
            && $request->hasHeader('Authorization', 'Basic ' . base64_encode('client-id:client-secret'))
            && $request->hasHeader('Accept', 'application/json')
            && $request->hasHeader('x-include-refresh-token-hard-expires-in', 'true')
            && $request->isForm()
            && $request->data() === ['grant_type' => 'authorization_code', 'code' => 'the-code', 'redirect_uri' => QUICKBOOKS_TEST_REDIRECT];
    });
});

test('the redirect URI sent with the code is the one the user was sent out with', function () {
    config()->set('quickbooks.redirect_uri', 'https://proxy.example.test/callback');
    $http = quickbooksHttp(['*' => HttpFactory::response(quickbooksTokens())]);

    quickbooksOAuth($http)->exchangeCode('the-code', QUICKBOOKS_TEST_REDIRECT);

    $http->assertSent(fn (Request $request) => $request['redirect_uri'] === 'https://proxy.example.test/callback');
});

test('tokens that come without their lifetimes get the ones Intuit documents', function () {
    $http = quickbooksHttp(['*' => HttpFactory::response(['access_token' => 'access-1', 'refresh_token' => 'refresh-1'])]);

    $tokens = quickbooksOAuth($http)->exchangeCode('the-code', QUICKBOOKS_TEST_REDIRECT);

    // An hour for the access token, a hundred days for the refresh token.
    expect($tokens->expiresAt->format('Y-m-d H:i:s'))->toBe('2026-12-11 11:00:00')
        ->and($tokens->refreshExpiresAt->format('Y-m-d H:i:s'))->toBe('2027-03-21 10:00:00')
        ->and($tokens->meta)->toBe(['environment' => 'production']);
});

test('tokens got with sandbox keys say so', function () {
    config()->set('quickbooks.environment', 'sandbox');
    $http = quickbooksHttp(['*' => HttpFactory::response(quickbooksTokens())]);

    expect(quickbooksOAuth($http)->exchangeCode('the-code', QUICKBOOKS_TEST_REDIRECT)->meta)->toBe(['environment' => 'sandbox']);
});

test('an answer without a refresh token has no refresh expiry', function () {
    $http = quickbooksHttp(['*' => HttpFactory::response(['access_token' => 'access-1', 'refresh_token' => '', 'x_refresh_token_expires_in' => 8726400])]);

    $tokens = quickbooksOAuth($http)->exchangeCode('the-code', QUICKBOOKS_TEST_REDIRECT);

    expect($tokens->refreshToken)->toBeNull()->and($tokens->refreshExpiresAt)->toBeNull();
});

test('a refused code tells the user why', function (int $status, array $body, string $reason) {
    $http = quickbooksHttp(['*' => HttpFactory::response($body, $status)]);

    expect(fn () => quickbooksOAuth($http)->exchangeCode('the-code', QUICKBOOKS_TEST_REDIRECT))
        ->toThrow(function (RuntimeException $e) use ($reason) {
            expect($e->getMessage())->toBe("QuickBooks did not complete the connection: {$reason}. Try again.")
                ->and($e)->not->toBeInstanceOf(QuickBooksRequestException::class)
                ->and($e->getPrevious())->toBeInstanceOf(QuickBooksRequestException::class);
        });
})->with([
    'expired code'  => [400, ['error' => 'invalid_grant'], 'the authorisation code had expired or was already used'],
    'bad keys'      => [401, ['error' => 'invalid_client'], "Intuit did not accept this instance's app keys"],
    'anything else' => [500, [], 'Intuit answered with HTTP 500'],
    'another error' => [400, ['error' => 'invalid_request'], 'Intuit answered with HTTP 400'],
]);

test('an answer without an access token is refused', function (array $body) {
    $http = quickbooksHttp(['*' => HttpFactory::response($body)]);

    expect(fn () => quickbooksOAuth($http)->exchangeCode('the-code', QUICKBOOKS_TEST_REDIRECT))->toThrow(RuntimeException::class, 'Intuit did not return an access token.');
})->with([
    'none'       => [['token_type' => 'bearer']],
    'empty'      => [['access_token' => '']],
    'not a text' => [['access_token' => ['a', 'b']]],
]);

// -- Refreshing -------------------------------------------------------------------------------

test('a refresh sends the refresh token and returns the new pair', function () {
    $http = quickbooksHttp(['*' => HttpFactory::response(quickbooksTokens(['access_token' => 'new-access', 'refresh_token' => 'new-refresh']))]);

    $tokens = quickbooksOAuth($http)->refresh('old-refresh');

    expect($tokens->accessToken)->toBe('new-access')
        ->and($tokens->refreshToken)->toBe('new-refresh')
        ->and($tokens->refreshExpiresAt->format('Y-m-d'))->toBe('2027-03-22');

    $http->assertSent(function (Request $request) {
        return $request->url() === QUICKBOOKS_TEST_TOKEN_URL
            && $request->isForm()
            && $request->hasHeader('Authorization', 'Basic ' . base64_encode('client-id:client-secret'))
            && $request->data() === ['grant_type' => 'refresh_token', 'refresh_token' => 'old-refresh'];
    });
});

test('when Intuit returns no refresh token the one that was sent is kept', function (array $answer) {
    $http = quickbooksHttp(['*' => HttpFactory::response($answer)]);

    $tokens = quickbooksOAuth($http)->refresh('old-refresh');

    expect($tokens->accessToken)->toBe('new-access')
        ->and($tokens->refreshToken)->toBe('old-refresh')
        // It was just used, so its hundred days start again.
        ->and($tokens->refreshExpiresAt->format('Y-m-d'))->toBe('2027-03-21');
})->with([
    'left out' => [['access_token' => 'new-access', 'expires_in' => 3600]],
    'empty'    => [['access_token' => 'new-access', 'refresh_token' => '']],
    'null'     => [['access_token' => 'new-access', 'refresh_token' => null]],
]);

test('a refused refresh is thrown as Intuit answered it', function () {
    $http = quickbooksHttp(['*' => HttpFactory::response(['error' => 'invalid_grant', 'error_description' => 'Incorrect Token type or clientID'], 400, ['intuit_tid' => 'tid-2'])]);

    expect(fn () => quickbooksOAuth($http)->refresh('old-refresh'))->toThrow(function (QuickBooksRequestException $e) {
        expect($e->status)->toBe(400)
            ->and($e->oauthError())->toBe('invalid_grant')
            ->and($e->transactionId)->toBe('tid-2')
            ->and($e->method)->toBe('POST')
            ->and($e->url)->toBe(QUICKBOOKS_TEST_TOKEN_URL);
    });
});

// -- Revoking ---------------------------------------------------------------------------------

test('revoking sends the token as JSON with the app keys', function () {
    $http = quickbooksHttp(['developer.api.intuit.com/v2/oauth2/tokens/revoke' => HttpFactory::response('', 200)]);

    quickbooksOAuth($http)->revoke('refresh-1');

    $http->assertSent(function (Request $request) {
        return $request->method() === 'POST'
            && $request->url() === 'https://developer.api.intuit.com/v2/oauth2/tokens/revoke'
            && $request->isJson()
            && $request->hasHeader('Authorization', 'Basic ' . base64_encode('client-id:client-secret'))
            && $request->data() === ['token' => 'refresh-1'];
    });
});

test('a refused revocation is thrown', function () {
    $http = quickbooksHttp(['*' => HttpFactory::response(['error' => 'invalid_token'], 400)]);

    expect(fn () => quickbooksOAuth($http)->revoke('refresh-1'))->toThrow(fn (QuickBooksRequestException $e) => expect($e->status)->toBe(400));
});

// -- Checking the app keys --------------------------------------------------------------------

test('the keys are checked with a refresh of a token that cannot exist', function () {
    // Intuit looked at the token, so it had already accepted the keys.
    $http = quickbooksHttp(['*' => HttpFactory::response(['error' => 'invalid_grant'], 400)]);

    expect(quickbooksOAuth($http)->checkAppCredentials())->toBe(['ok' => true, 'message' => 'Intuit accepted the client ID and secret.']);

    $http->assertSentCount(1);
    $http->assertSent(function (Request $request) {
        return $request->url() === QUICKBOOKS_TEST_TOKEN_URL
            && $request->hasHeader('Authorization', 'Basic ' . base64_encode('client-id:client-secret'))
            && $request['grant_type'] === 'refresh_token'
            && $request['refresh_token'] !== '';
    });
});

test('the check tells wrong keys from everything else', function () {
    $wrong   = quickbooksOAuth(quickbooksHttp(['*' => HttpFactory::response(['error' => 'invalid_client'], 400)]))->checkAppCredentials();
    $bare401 = quickbooksOAuth(quickbooksHttp(['*' => HttpFactory::response('', 401)]))->checkAppCredentials();
    $down    = quickbooksOAuth(quickbooksHttp(['*' => HttpFactory::response('', 503)]))->checkAppCredentials();
    $offline = quickbooksOAuth(quickbooksHttp(fn () => throw new ConnectionException('no route')))->checkAppCredentials();

    config()->set('quickbooks.client_id', null);
    AppCredentialsWithoutDatabase::$saved = [];
    $silent                               = quickbooksHttp();
    $missing                              = (new QuickBooksOAuth($silent, new AppCredentialsWithoutDatabase()))->checkAppCredentials();

    expect($wrong['ok'])->toBeFalse()
        ->and($wrong['message'])->toContain('does not recognise this client ID and secret')->toContain('check they are the production keys')
        ->and($bare401['ok'])->toBeFalse()
        ->and($bare401['message'])->toContain('does not recognise')
        ->and($down)->toBe(['ok' => false, 'message' => 'Intuit is unavailable right now. Try again in a few minutes.'])
        ->and($offline)->toBe(['ok' => false, 'message' => 'Intuit could not be reached from this server.'])
        ->and($missing)->toBe(['ok' => false, 'message' => 'Enter a client ID and a client secret first.']);

    $silent->assertNothingSent();
});

test('wrong keys are named with the environment they were tried in', function () {
    config()->set('quickbooks.environment', 'sandbox');

    $wrong = quickbooksOAuth(quickbooksHttp(['*' => HttpFactory::response(['error' => 'invalid_client'], 401)]))->checkAppCredentials();

    expect($wrong['message'])->toContain('check they are the sandbox keys');
});

test('an answer that says nothing about the keys is not taken for acceptance', function (int $status, array $body) {
    $result = quickbooksOAuth(quickbooksHttp(['*' => HttpFactory::response($body, $status)]))->checkAppCredentials();

    expect($result['ok'])->toBeFalse();
})->with([
    'over the limit' => [429, []],
    'forbidden'      => [403, []],
]);

// -- Describing the company -------------------------------------------------------------------

test('the company an authorisation was for is described from its company info', function () {
    $http = quickbooksHttp([QUICKBOOKS_TEST_API . '/v3/company/' . QUICKBOOKS_TEST_REALM . '/companyinfo/' . QUICKBOOKS_TEST_REALM . '*' => HttpFactory::response(['CompanyInfo' => [
        'CompanyName' => 'Acme Freight LLC', 'LegalName' => 'Acme Freight LLC', 'Country' => 'US', 'Id' => '1', 'SyncToken' => '4',
    ]])]);

    $tenant = quickbooksOAuth($http)->describeCompany('access-1', QUICKBOOKS_TEST_REALM);

    expect($tenant)->toBeInstanceOf(Tenant::class)
        ->and($tenant->id)->toBe(QUICKBOOKS_TEST_REALM)
        ->and($tenant->name)->toBe('Acme Freight LLC')
        ->and($tenant->country)->toBe('US')
        ->and($tenant->attributes)->toBe(['sandbox' => false]);

    $http->assertSent(function (Request $request) {
        return $request->method() === 'GET'
            && $request->url() === QUICKBOOKS_TEST_API . '/v3/company/' . QUICKBOOKS_TEST_REALM . '/companyinfo/' . QUICKBOOKS_TEST_REALM . '?minorversion=75'
            && $request->hasHeader('Authorization', 'Bearer access-1')
            && $request->hasHeader('Accept', 'application/json');
    });
});

test('a sandbox company is asked for on the sandbox address and marked as one', function () {
    config()->set('quickbooks.environment', 'sandbox');
    $http = quickbooksHttp([QUICKBOOKS_TEST_SANDBOX_API . '/*' => HttpFactory::response(['CompanyInfo' => ['CompanyName' => 'Sandbox Company_US_1', 'Country' => 'US']])]);

    $tenant = quickbooksOAuth($http)->describeCompany('access-1', QUICKBOOKS_TEST_REALM);

    expect($tenant->name)->toBe('Sandbox Company_US_1')->and($tenant->attributes)->toBe(['sandbox' => true]);
});

test('a company that cannot be described is still connected, under its id', function (Closure $http) {
    $tenant = quickbooksOAuth($http())->describeCompany('access-1', QUICKBOOKS_TEST_REALM);

    expect($tenant->id)->toBe(QUICKBOOKS_TEST_REALM)
        ->and($tenant->name)->toBe('QuickBooks company ' . QUICKBOOKS_TEST_REALM)
        ->and($tenant->country)->toBeNull()
        ->and($tenant->attributes)->toBe(['sandbox' => false]);
})->with([
    'refused'         => [fn () => quickbooksHttp(['*' => HttpFactory::response('', 403)])],
    'unreachable'     => [fn () => quickbooksHttp(fn () => throw new ConnectionException('no route'))],
    'no company info' => [fn () => quickbooksHttp(['*' => HttpFactory::response(['time' => '2026-12-11T02:00:00.000-08:00'])])],
    'not JSON'        => [fn () => quickbooksHttp(['*' => HttpFactory::response('<html></html>')])],
]);

test('company info without a name or a country leaves those as they were', function () {
    $http = quickbooksHttp(['*' => HttpFactory::response(['CompanyInfo' => ['CompanyName' => '', 'Country' => '']])]);

    $tenant = quickbooksOAuth($http)->describeCompany('access-1', QUICKBOOKS_TEST_REALM);

    expect($tenant->name)->toBe('QuickBooks company ' . QUICKBOOKS_TEST_REALM)->and($tenant->country)->toBeNull();
});
