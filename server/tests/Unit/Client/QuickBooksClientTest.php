<?php

use Carbon\CarbonImmutable;
use Fleetbase\Ledger\Accounting\AccountingSync;
use Fleetbase\Ledger\Accounting\AccountingSyncException;
use Fleetbase\Ledger\Accounting\DTO\SyncError;
use Fleetbase\QuickBooks\Client\QuickBooksClient;
use Fleetbase\QuickBooks\Client\QuickBooksRequestException;
use Fleetbase\QuickBooks\Client\QuickBooksResponse;
use Fleetbase\QuickBooks\Client\QuickBooksThrottledException;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository as CacheRepository;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request;

beforeEach(fn () => CarbonImmutable::setTestNow('2026-12-11 10:00:00'));
afterEach(fn () => CarbonImmutable::setTestNow());

const QUICKBOOKS_TEST_COMPANY_URL = QUICKBOOKS_TEST_API . '/v3/company/' . QUICKBOOKS_TEST_REALM;

/** The request ids of every call a fake HTTP client saw, null where a call had none. */
function quickbooksRequestIds(HttpFactory $http): array
{
    return $http->recorded()->map(fn (array $pair) => quickbooksQuery($pair[0])['requestid'] ?? null)->all();
}

// -- What every call carries ------------------------------------------------------------------

test('a read goes to the company with the token, the minor version and asks for JSON', function () {
    $http   = quickbooksHttp(['*' => HttpFactory::response(['Invoice' => ['Id' => '145', 'SyncToken' => '2'], 'time' => '2026-12-11T02:00:00.000-08:00'], 200, ['intuit_tid' => '1-69f2a1b0-7c3d'])]);
    $client = quickbooksClient($http);

    $response = $client->get(quickbooksConnection(), '/invoice/145');

    expect($response)->toBeInstanceOf(QuickBooksResponse::class)
        ->and($response->status)->toBe(200)
        ->and($response->transactionId)->toBe('1-69f2a1b0-7c3d')
        ->and($response->entity('Invoice'))->toBe(['Id' => '145', 'SyncToken' => '2'])
        ->and($response->entity('Customer'))->toBeNull();

    $http->assertSent(function (Request $request) {
        return $request->method() === 'GET'
            && $request->url() === QUICKBOOKS_TEST_COMPANY_URL . '/invoice/145?minorversion=75'
            && $request->hasHeader('Authorization', 'Bearer access-token')
            && $request->hasHeader('Accept', 'application/json');
    });
});

test('the minor version and the wait for an answer come from config', function () {
    config()->set('quickbooks.minor_version', 70);
    $http = quickbooksHttp(['*' => HttpFactory::response(['Preferences' => []])]);

    quickbooksClient($http)->get(quickbooksConnection(), 'preferences', ['extra' => 'yes']);

    expect(quickbooksQueryOf($http, 0))->toBe(['extra' => 'yes', 'minorversion' => '70']);
});

test('keys for the sandbox call the sandbox address', function () {
    config()->set('quickbooks.client_id', 'client-id');
    config()->set('quickbooks.client_secret', 'client-secret');
    config()->set('quickbooks.environment', 'sandbox');
    $http = quickbooksHttp(['*' => HttpFactory::response(['Preferences' => []])]);

    quickbooksClient($http)->get(quickbooksConnection(), 'preferences');

    $http->assertSent(fn (Request $request) => str_starts_with($request->url(), QUICKBOOKS_TEST_SANDBOX_API . '/v3/company/' . QUICKBOOKS_TEST_REALM . '/preferences?'));
});

test('the realm id is kept inside its place in the address', function () {
    $http = quickbooksHttp(['*' => HttpFactory::response([])]);

    quickbooksClient($http)->get(quickbooksConnection(['external_id' => '12/34?x']), 'preferences');

    $http->assertSent(fn (Request $request) => str_starts_with($request->url(), QUICKBOOKS_TEST_API . '/v3/company/12%2F34%3Fx/preferences?minorversion=75'));
});

test('a write sends its body as JSON, with whatever the call adds to the address', function () {
    $http = quickbooksHttp(['*' => HttpFactory::response(['Invoice' => ['Id' => '145']])]);

    quickbooksClient($http)->post(quickbooksConnection(), 'invoice', ['Id' => '145', 'SyncToken' => '2'], ['operation' => 'void']);

    $http->assertSent(function (Request $request) {
        return $request->method() === 'POST'
            && $request->url() === QUICKBOOKS_TEST_COMPANY_URL . '/invoice?operation=void&minorversion=75'
            && $request->isJson()
            && $request->data() === ['Id' => '145', 'SyncToken' => '2'];
    });
});

test('a query is a read of the query endpoint, and its rows are read by type', function () {
    $http = quickbooksHttp(['*' => HttpFactory::response(['QueryResponse' => ['Customer' => [['Id' => '58'], 'not a row', ['Id' => '59']], 'startPosition' => 1, 'maxResults' => 2]])]);

    $response = quickbooksClient($http)->query(quickbooksConnection(), "select * from Customer where DisplayName = 'Acme & Sons'");

    expect($response->rows('Customer'))->toBe([['Id' => '58'], ['Id' => '59']])
        ->and($response->rows('Invoice'))->toBe([])
        ->and(quickbooksCalls($http))->toBe(["GET query?query=select * from Customer where DisplayName = 'Acme & Sons'"])
        // The statement travels as one encoded value.
        ->and($http->recorded()[0][0]->url())->toContain('query=select%20%2A%20from%20Customer%20where%20DisplayName%20%3D%20%27Acme%20%26%20Sons%27')
        ->and(quickbooksRequestIds($http))->toBe([null]);
});

test('a query that finds nothing has no rows', function () {
    expect((new QuickBooksResponse(200, ['QueryResponse' => []]))->rows('Customer'))->toBe([])
        ->and((new QuickBooksResponse(200, ['QueryResponse' => ['Customer' => 'oops']]))->rows('Customer'))->toBe([])
        ->and((new QuickBooksResponse(200, []))->rows('Customer'))->toBe([])
        ->and((new QuickBooksResponse(200, ['Customer' => 'oops']))->entity('Customer'))->toBeNull();
});

test('a value is quoted for the query language', function (string $value, string $quoted) {
    expect(QuickBooksClient::quote($value))->toBe($quoted);
})->with([
    'plain'        => ['Acme Freight Ltd', "'Acme Freight Ltd'"],
    'apostrophe'   => ["O'Brien & Sons", "'O\\'Brien & Sons'"],
    'backslash'    => ['North\\South', "'North\\\\South'"],
    // The backslash is doubled first, so the quote's own escape is not doubled with it.
    'both'         => ["a\\'b", "'a\\\\\\'b'"],
    'empty'        => ['', "''"],
]);

test('a successful answer without a JSON body reads as empty', function () {
    $response = quickbooksClient(quickbooksHttp(['*' => HttpFactory::response('', 200)]))->get(quickbooksConnection(), 'preferences');

    expect($response->status)->toBe(200)
        ->and($response->data)->toBe([])
        ->and($response->transactionId)->toBeNull();
});

// -- The request id ---------------------------------------------------------------------------

test('a write outside a push carries no request id', function () {
    $http = quickbooksHttp(['*' => HttpFactory::response(['Item' => ['Id' => '9']])]);

    quickbooksClient($http)->post(quickbooksConnection(), 'item', ['Name' => 'Fleetbase services']);

    expect(quickbooksQueryOf($http, 0))->toBe(['minorversion' => '75']);
});

test('a write during a push carries a request id that is the same for the same request only', function () {
    $http       = quickbooksHttp(['*' => HttpFactory::response(['Invoice' => ['Id' => '145']])]);
    $client     = quickbooksClient($http);
    $connection = quickbooksConnection();

    AccountingSync::during(quickbooksJob(), 'ledger-key', function () use ($client, $connection) {
        $client->post($connection, 'invoice', ['DocNumber' => 'INV-1']);
        // The very same write again (the answer to the first never arrived).
        $client->post($connection, 'invoice', ['DocNumber' => 'INV-1']);
        // The same job after a mapping was corrected: another body.
        $client->post($connection, 'invoice', ['DocNumber' => 'INV-1', 'PrivateNote' => 'changed']);
        // The same body sent somewhere else, and with something else in the address.
        $client->post($connection, 'payment', ['DocNumber' => 'INV-1']);
        $client->post($connection, 'invoice', ['DocNumber' => 'INV-1'], ['operation' => 'void']);
        // Reading never carries one.
        $client->get($connection, 'invoice/145');
        $client->query($connection, 'select * from Item');
    });
    // Another job, or the same job once the record changed, has another key.
    AccountingSync::during(quickbooksJob(), 'another-key', fn () => $client->post($connection, 'invoice', ['DocNumber' => 'INV-1']));
    // And after the push the key is gone again.
    $client->post($connection, 'invoice', ['DocNumber' => 'INV-1']);

    $ids = quickbooksRequestIds($http);

    expect($ids[0])->toBeString()->toMatch('/^[a-f0-9]+$/')
        ->and(strlen($ids[0]))->toBeLessThanOrEqual(50)->toBeGreaterThanOrEqual(32)
        ->and($ids[1])->toBe($ids[0])
        ->and($ids[5])->toBeNull()
        ->and($ids[6])->toBeNull()
        ->and($ids[8])->toBeNull()
        // Every other write is its own.
        ->and(array_unique([$ids[0], $ids[2], $ids[3], $ids[4], $ids[7]]))->toHaveCount(5);
});

test('an empty key from Ledger is no key', function () {
    $http = quickbooksHttp(['*' => HttpFactory::response(['Item' => ['Id' => '9']])]);

    AccountingSync::during(quickbooksJob(), '', fn () => quickbooksClient($http)->post(quickbooksConnection(), 'item', ['Name' => 'x']));

    expect(quickbooksRequestIds($http))->toBe([null]);
});

// -- Refusals ---------------------------------------------------------------------------------

test('a connection without a token or a company asks to be reconnected before any call', function () {
    $client = quickbooksClient(quickbooksHttp());

    expect(fn () => $client->get(quickbooksConnection([], null), 'preferences'))
        ->toThrow(function (AccountingSyncException $e) {
            expect($e->error->class)->toBe(SyncError::REAUTHORISE)->and($e->error->code)->toBe('no_token');
        })
        ->and(fn () => $client->get(quickbooksConnection(['external_id' => null]), 'preferences'))
        ->toThrow(function (AccountingSyncException $e) {
            expect($e->error->class)->toBe(SyncError::REAUTHORISE)->and($e->error->code)->toBe('no_company');
        });
});

test('an error answer is thrown with everything the log needs', function () {
    $body   = quickbooksFault('6140', 'Duplicate Document Number Error', 'Duplicate Document Number Error : You must specify a different number. This number has already been used. DocNumber=INV-0001 is assigned to TxnType=Invoice with TxnId=130');
    $client = quickbooksClient(quickbooksHttp(['*' => HttpFactory::response($body, 400, ['intuit_tid' => '1-dead-beef'])]));

    try {
        $client->post(quickbooksConnection(), 'invoice', ['DocNumber' => 'INV-0001']);
        $this->fail('Expected the 400 to be thrown.');
    } catch (QuickBooksRequestException $e) {
        expect($e->status)->toBe(400)
            ->and($e->method)->toBe('POST')
            ->and($e->url)->toBe(QUICKBOOKS_TEST_COMPANY_URL . '/invoice')
            ->and($e->transactionId)->toBe('1-dead-beef')
            ->and($e->header('INTUIT_TID'))->toBe('1-dead-beef')
            ->and($e->hasFaultCode('6140'))->toBeTrue()
            ->and($e->faultType())->toBe('ValidationFault')
            ->and(json_decode($e->body, true))->toBe($body);
    }
});

test('QuickBooks being unreachable is left for the classifier', function () {
    $http = quickbooksHttp(fn () => throw new ConnectionException('Connection timed out'));

    expect(fn () => quickbooksClient($http)->get(quickbooksConnection(), 'preferences'))->toThrow(ConnectionException::class);
});

// -- Over the limit ---------------------------------------------------------------------------

test('a 429 is thrown, and later calls for that company are refused unsent until the wait is over', function (array $headers, ?int $configured, string $until) {
    if ($configured !== null) {
        config()->set('quickbooks.throttle_wait', $configured);
    }
    $http   = quickbooksHttp(['*' => quickbooksInTurn(HttpFactory::response(quickbooksFault('3001', 'message=ThrottleExceeded; errorCode=003001; statusCode=429'), 429, $headers + ['intuit_tid' => 'tid-429']), HttpFactory::response(['Preferences' => []]))]);
    $client = quickbooksClient($http);

    expect(fn () => $client->get(quickbooksConnection(), 'preferences'))->toThrow(function (QuickBooksRequestException $e) {
        expect($e->status)->toBe(429)->and($e->transactionId)->toBe('tid-429');
    })
        ->and(fn () => $client->get(quickbooksConnection(), 'preferences'))->toThrow(function (QuickBooksThrottledException $e) use ($until) {
            expect(CarbonImmutable::instance($e->retryAt)->utc()->format('Y-m-d H:i:s'))->toBe($until)
                ->and($e->getMessage())->toContain('limit of calls');
        })
        // Writes are held back too.
        ->and(fn () => $client->post(quickbooksConnection(), 'invoice', ['Line' => []]))->toThrow(QuickBooksThrottledException::class);

    $http->assertSentCount(1);

    // Another company has its own limit.
    $client->get(quickbooksConnection(['external_id' => '999']), 'preferences');
    $http->assertSentCount(2);

    // One second before the wait is over the company is still held, and at the end it may call again.
    CarbonImmutable::setTestNow(CarbonImmutable::parse($until, 'UTC')->subSecond());
    expect(fn () => $client->get(quickbooksConnection(), 'preferences'))->toThrow(QuickBooksThrottledException::class);

    CarbonImmutable::setTestNow(CarbonImmutable::parse($until, 'UTC'));
    $client->get(quickbooksConnection(), 'preferences');
    $http->assertSentCount(3);
})->with([
    'QuickBooks says how long'    => [['Retry-After' => '42'], null, '2026-12-11 10:00:42'],
    'no time given'               => [[], null, '2026-12-11 10:01:00'],
    'no time given, config says'  => [[], 300, '2026-12-11 10:05:00'],
    'a wait of nothing is a wait' => [['Retry-After' => '0'], 0, '2026-12-11 10:00:01'],
    'QuickBooks names a time'     => [['Retry-After' => 'Fri, 11 Dec 2026 10:02:00 GMT'], null, '2026-12-11 10:02:00'],
    'a time already past'         => [['Retry-After' => 'Fri, 11 Dec 2026 09:00:00 GMT'], null, '2026-12-11 10:00:01'],
    'a wait it cannot read'       => [['Retry-After' => 'soon'], null, '2026-12-11 10:01:00'],
    'a very long wait is capped'  => [['Retry-After' => '86400'], null, '2026-12-11 10:15:00'],
]);

test('the pause is kept in the cache, so every worker sees it', function () {
    $cache = new CacheRepository(new ArrayStore());

    expect(fn () => quickbooksClient(quickbooksHttp(['*' => HttpFactory::response('', 429)]), $cache)->get(quickbooksConnection(), 'preferences'))->toThrow(QuickBooksRequestException::class);

    $other = quickbooksHttp();
    expect(fn () => quickbooksClient($other, $cache)->get(quickbooksConnection(), 'preferences'))->toThrow(QuickBooksThrottledException::class);
    $other->assertNothingSent();
});

test('a pause that is malformed or over is ignored', function () {
    $cache = new CacheRepository(new ArrayStore());
    $http  = quickbooksHttp(['*' => HttpFactory::response(['Preferences' => []])]);

    $cache->put('quickbooks:pause:' . QUICKBOOKS_TEST_REALM, 'nonsense', 60);
    quickbooksClient($http, $cache)->get(quickbooksConnection(), 'preferences');

    $cache->put('quickbooks:pause:' . QUICKBOOKS_TEST_REALM, CarbonImmutable::now()->getTimestamp() - 5, 60);
    quickbooksClient($http, $cache)->get(quickbooksConnection(), 'preferences');

    $http->assertSentCount(2);
});

test('other errors pause nothing', function () {
    $http   = quickbooksHttp(['*' => HttpFactory::response('Service Unavailable', 503, ['Retry-After' => '120'])]);
    $client = quickbooksClient($http);

    expect(fn () => $client->get(quickbooksConnection(), 'preferences'))->toThrow(fn (QuickBooksRequestException $e) => expect($e->status)->toBe(503)->and($e->faults())->toBe([]))
        ->and(fn () => $client->get(quickbooksConnection(), 'preferences'))->toThrow(QuickBooksRequestException::class);

    $http->assertSentCount(2);
});
