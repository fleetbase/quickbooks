<?php

namespace Fleetbase\QuickBooks\Client;

use Carbon\CarbonImmutable;
use Fleetbase\Ledger\Accounting\AccountingSync;
use Fleetbase\Ledger\Accounting\AccountingSyncException;
use Fleetbase\Ledger\Models\AccountingConnection;
use Fleetbase\QuickBooks\Auth\AppCredentials;
use Fleetbase\QuickBooks\Support\RetryAfter;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Http\Client\Factory as HttpFactory;

/**
 * Calls the QuickBooks Online Accounting API for one connection.
 *
 * It adds what every call needs (the connection's access token, the company's realm id, the
 * minor version, JSON) and a request id on writes, so a write that is sent twice is applied
 * once. When QuickBooks says the company is over its limit of calls, further calls are refused
 * here until the limit has had time to reset.
 *
 * A failed call throws `QuickBooksRequestException` (QuickBooks answered with an error) or lets
 * Laravel's `ConnectionException` through (QuickBooks could not be reached, or took too long).
 * Neither is decided here: `Support\QuickBooksErrorClassifier` turns them into what the queue
 * should do next.
 */
class QuickBooksClient
{
    /** The longest request id QuickBooks takes is 50 characters. */
    public const REQUEST_ID_LENGTH = 40;

    public function __construct(protected HttpFactory $http, protected Cache $cache, protected AppCredentials $credentials)
    {
    }

    /**
     * Read one record or resource: `invoice/12`, `preferences`, `companyinfo/{realm}`.
     *
     * @param array<string, mixed> $query
     */
    public function get(AccountingConnection $connection, string $path, array $query = []): QuickBooksResponse
    {
        return $this->send('GET', $connection, $path, $query);
    }

    /**
     * Create a record, or update it when the body carries its `Id` and `SyncToken`.
     *
     * @param array<string, mixed> $body
     * @param array<string, mixed> $query
     */
    public function post(AccountingConnection $connection, string $path, array $body, array $query = []): QuickBooksResponse
    {
        return $this->send('POST', $connection, $path, $query, $body);
    }

    /**
     * Run a query: `select * from Customer where DisplayName = 'Acme'`. Use `quote()` for values.
     */
    public function query(AccountingConnection $connection, string $statement): QuickBooksResponse
    {
        return $this->send('GET', $connection, 'query', ['query' => $statement]);
    }

    /**
     * A value as a string literal of QuickBooks's query language.
     */
    public static function quote(string $value): string
    {
        return "'" . str_replace(['\\', "'"], ['\\\\', "\\'"], $value) . "'";
    }

    /**
     * @param array<string, mixed>      $query
     * @param array<string, mixed>|null $body
     *
     * @throws AccountingSyncException                     when the connection has no token or no company
     * @throws QuickBooksThrottledException                when the company is over its limit and the call was not sent
     * @throws QuickBooksRequestException                  when QuickBooks answers with an error status
     * @throws \Illuminate\Http\Client\ConnectionException when QuickBooks cannot be reached
     */
    protected function send(string $method, AccountingConnection $connection, string $path, array $query = [], ?array $body = null): QuickBooksResponse
    {
        $token = $connection->credential?->access_token;
        $realm = $connection->external_id;

        if (empty($token)) {
            throw AccountingSyncException::reauthorise('The QuickBooks connection has no access token. Reconnect QuickBooks to carry on.', 'no_token');
        }

        if (empty($realm)) {
            throw AccountingSyncException::reauthorise('This connection has no QuickBooks company. Reconnect QuickBooks to carry on.', 'no_company');
        }

        $this->refuseWhilePaused((string) $realm);

        $path  = ltrim($path, '/');
        $url   = $this->credentials->apiUrl() . '/v3/company/' . rawurlencode((string) $realm) . '/' . $path;
        $query = array_merge($query, ['minorversion' => (int) config('quickbooks.minor_version', 75)]);

        if ($body !== null && ($requestId = $this->requestId($method, $path, $query, $body)) !== null) {
            $query['requestid'] = $requestId;
        }

        $options = ['query' => $query];
        if ($body !== null) {
            $options['json'] = $body;
        }

        $response = $this->http
            ->acceptJson()
            ->withToken($token)
            ->timeout((int) config('quickbooks.timeout', 45))
            ->send($method, $url, $options);

        // Intuit names each request, and its support team asks for that name when something
        // needs tracing, so it travels with both the answer and the error.
        $transactionId = $response->header('intuit_tid') ?: null;

        if ($response->status() === 429) {
            $this->pause((string) $realm, RetryAfter::seconds($response->header('Retry-After')));
        }

        if (!$response->successful()) {
            throw new QuickBooksRequestException($method, $url, $response->status(), $response->body(), $response->headers(), $transactionId);
        }

        $data = $response->json();

        return new QuickBooksResponse($response->status(), is_array($data) ? $data : [], $response->headers(), $transactionId);
    }

    /**
     * The id QuickBooks uses to recognise a repeated write.
     *
     * Ledger gives one key per job and record. QuickBooks answers a request id it has seen with
     * what it answered the first time, whatever is sent, so Ledger's key is combined with the
     * request itself: a retry of the very same write gets the first answer back, and anything
     * else (a second write in the job, or the same write after a mapping was corrected) is new.
     *
     * @param array<string, mixed> $query
     * @param array<string, mixed> $body
     */
    protected function requestId(string $method, string $path, array $query, array $body): ?string
    {
        // Outside a push (reading lists) Ledger has no key, and nothing is written.
        $key = AccountingSync::idempotencyKey();

        if (!is_string($key) || $key === '') {
            return null;
        }

        return substr(hash('sha256', $key . '|' . $method . '|' . $path . '|' . json_encode($query) . '|' . json_encode($body)), 0, self::REQUEST_ID_LENGTH);
    }

    /**
     * Stop before sending when an earlier answer said the company is over its limit.
     */
    protected function refuseWhilePaused(string $realm): void
    {
        $until = $this->cache->get($this->pauseKey($realm));

        if (is_numeric($until) && (int) $until > CarbonImmutable::now()->getTimestamp()) {
            throw new QuickBooksThrottledException(CarbonImmutable::createFromTimestamp((int) $until, 'UTC'));
        }
    }

    protected function pause(string $realm, int $seconds): void
    {
        $this->cache->put($this->pauseKey($realm), CarbonImmutable::now()->getTimestamp() + $seconds, $seconds);
    }

    protected function pauseKey(string $realm): string
    {
        return 'quickbooks:pause:' . $realm;
    }
}
