<?php

namespace Fleetbase\QuickBooks\Auth;

use Carbon\CarbonImmutable;
use Fleetbase\Ledger\Accounting\DTO\Tenant;
use Fleetbase\Ledger\Accounting\DTO\TokenSet;
use Fleetbase\QuickBooks\Client\QuickBooksRequestException;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;

/**
 * Intuit's OAuth 2.0 authorization-code flow for QuickBooks Online.
 *
 * One authorisation covers exactly one QuickBooks company: Intuit sends its id (the realm id)
 * to the callback next to the code. Nothing here knows about a Fleetbase company: Ledger stores
 * what this returns.
 */
class QuickBooksOAuth
{
    /** How long an access token lasts when Intuit does not say. */
    public const ACCESS_TOKEN_SECONDS = 3600;

    /** How long a refresh token lasts from its last use when Intuit does not say: 100 days. */
    public const REFRESH_TOKEN_SECONDS = 8640000;

    public function __construct(protected HttpFactory $http, protected AppCredentials $credentials)
    {
    }

    /**
     * Where the user's browser goes to allow the connection.
     *
     * @throws \RuntimeException when the instance has no Intuit app, or its redirect URI is one Intuit would refuse
     */
    public function authorizeUrl(string $state, string $redirectUri): string
    {
        if (!$this->credentials->configured()) {
            throw new \RuntimeException('An administrator must add the keys of an Intuit app before anyone can connect QuickBooks.');
        }

        $redirectUri = $this->credentials->redirectUri($redirectUri);

        // Intuit would show its own error page; saying it here tells the user what to fix.
        if (!$this->credentials->redirectUriIsAllowed($redirectUri)) {
            throw new \RuntimeException("Intuit only accepts an https redirect URI, and this instance's is {$redirectUri}. Set the public https address of the API, then try again.");
        }

        $query = http_build_query([
            'client_id'     => $this->credentials->clientId(),
            'response_type' => 'code',
            'scope'         => implode(' ', (array) config('quickbooks.scopes', [])),
            'redirect_uri'  => $redirectUri,
            'state'         => $state,
        ], '', '&', PHP_QUERY_RFC3986);

        return rtrim((string) config('quickbooks.authorize_url'), '?') . '?' . $query;
    }

    /**
     * Trade the code Intuit sent to the callback for tokens.
     *
     * @throws \RuntimeException with a message for the user when Intuit refuses the code
     */
    public function exchangeCode(string $code, string $redirectUri): TokenSet
    {
        try {
            return $this->tokenSet($this->token([
                'grant_type'   => 'authorization_code',
                'code'         => $code,
                'redirect_uri' => $this->credentials->redirectUri($redirectUri),
            ]));
        } catch (QuickBooksRequestException $e) {
            $reason = match ($e->oauthError()) {
                'invalid_grant'  => 'the authorisation code had expired or was already used',
                'invalid_client' => "Intuit did not accept this instance's app keys",
                default          => 'Intuit answered with HTTP ' . $e->status,
            };

            throw new \RuntimeException("QuickBooks did not complete the connection: {$reason}. Try again.", 0, $e);
        }
    }

    /**
     * Get a new access token. Intuit may answer with a new refresh token too, and the one it
     * returns is the one to keep: the previous one stops working about a day later.
     *
     * @throws QuickBooksRequestException when Intuit refuses; `invalid_grant` means the refresh token is no longer good
     */
    public function refresh(string $refreshToken): TokenSet
    {
        return $this->tokenSet($this->token([
            'grant_type'    => 'refresh_token',
            'refresh_token' => $refreshToken,
        ]), $refreshToken);
    }

    /**
     * Tell Intuit to forget a connection. Revoking the refresh token ends the access token with it.
     *
     * @throws QuickBooksRequestException
     */
    public function revoke(string $token): void
    {
        $url      = (string) config('quickbooks.revoke_url');
        $response = $this->request()
            ->asJson()
            ->withBasicAuth((string) $this->credentials->clientId(), (string) $this->credentials->clientSecret())
            ->post($url, ['token' => $token]);

        $this->throwUnlessSuccessful('POST', $url, $response);
    }

    /**
     * Ask Intuit whether it knows this instance's client id and secret, without involving a user.
     *
     * Intuit has no call made for this, so a refresh is asked for with a token that cannot
     * exist. Intuit checks the keys first: `invalid_client` means they are wrong, and
     * `invalid_grant` (it looked at the token) means it recognised them.
     *
     * @return array{ok: bool, message: string}
     */
    public function checkAppCredentials(): array
    {
        if (!$this->credentials->configured()) {
            return ['ok' => false, 'message' => 'Enter a client ID and a client secret first.'];
        }

        try {
            $this->token(['grant_type' => 'refresh_token', 'refresh_token' => 'fleetbase-key-check']);
        } catch (QuickBooksRequestException $e) {
            if ($e->oauthError() === 'invalid_client' || $e->status === 401) {
                return ['ok' => false, 'message' => 'Intuit does not recognise this client ID and secret. Copy them again from the Keys and credentials page of your Intuit app, and check they are the ' . $this->credentials->environment() . ' keys.'];
            }

            if ($e->status >= 500) {
                return ['ok' => false, 'message' => 'Intuit is unavailable right now. Try again in a few minutes.'];
            }

            // Only a refusal of the token itself shows that Intuit got as far as the keys.
            if ($e->oauthError() !== 'invalid_grant') {
                return ['ok' => false, 'message' => "Intuit's answer (HTTP {$e->status}) does not say whether it accepts these keys. Try again in a few minutes."];
            }
        } catch (\Throwable) {
            return ['ok' => false, 'message' => 'Intuit could not be reached from this server.'];
        }

        return ['ok' => true, 'message' => 'Intuit accepted the client ID and secret.'];
    }

    /**
     * The company an authorisation was for, with its name, country and home currency when they
     * can be read. The connection works without them, so a failure here leaves the bare id.
     */
    public function describeCompany(string $accessToken, string $realmId): Tenant
    {
        $tenant = new Tenant(id: $realmId, name: 'QuickBooks company ' . $realmId, attributes: ['sandbox' => $this->credentials->isSandbox()]);

        try {
            $url      = $this->credentials->apiUrl() . '/v3/company/' . rawurlencode($realmId) . '/companyinfo/' . rawurlencode($realmId);
            $response = $this->request()->withToken($accessToken)->get($url, ['minorversion' => (int) config('quickbooks.minor_version', 75)]);
            $this->throwUnlessSuccessful('GET', $url, $response);
        } catch (\Throwable) {
            return $tenant;
        }

        $company = $response->json('CompanyInfo');
        if (!is_array($company)) {
            return $tenant;
        }

        return new Tenant(
            id: $realmId,
            name: (string) ($company['CompanyName'] ?? '') ?: $tenant->name,
            country: isset($company['Country']) && $company['Country'] !== '' ? (string) $company['Country'] : null,
            attributes: $tenant->attributes,
        );
    }

    /**
     * Call Intuit's token endpoint. The client id and secret go in a Basic authorization header.
     *
     * @param array<string, string> $fields
     *
     * @return array<string, mixed>
     *
     * @throws QuickBooksRequestException
     */
    protected function token(array $fields): array
    {
        $url      = (string) config('quickbooks.token_url');
        $response = $this->request()
            ->asForm()
            // Asks Intuit to say when the refresh token stops being renewable at all (five
            // years after the user connected), next to its rolling 100 days.
            ->withHeaders(['x-include-refresh-token-hard-expires-in' => 'true'])
            ->withBasicAuth((string) $this->credentials->clientId(), (string) $this->credentials->clientSecret())
            ->post($url, $fields);

        $this->throwUnlessSuccessful('POST', $url, $response);

        return (array) $response->json();
    }

    /**
     * @param array<string, mixed> $payload      the token endpoint's answer
     * @param string|null          $refreshToken the refresh token that was sent, kept when Intuit returns none
     */
    protected function tokenSet(array $payload, ?string $refreshToken = null): TokenSet
    {
        if (empty($payload['access_token']) || !is_string($payload['access_token'])) {
            throw new \RuntimeException('Intuit did not return an access token.');
        }

        $now     = CarbonImmutable::now();
        $refresh = isset($payload['refresh_token']) && is_string($payload['refresh_token']) && $payload['refresh_token'] !== '' ? $payload['refresh_token'] : $refreshToken;
        $hard    = $payload['x_refresh_token_hard_expires_in'] ?? null;

        return new TokenSet(
            accessToken: $payload['access_token'],
            refreshToken: $refresh,
            expiresAt: $now->addSeconds((int) ($payload['expires_in'] ?? self::ACCESS_TOKEN_SECONDS)),
            refreshExpiresAt: $refresh === null ? null : $now->addSeconds((int) ($payload['x_refresh_token_expires_in'] ?? self::REFRESH_TOKEN_SECONDS)),
            scopes: (array) config('quickbooks.scopes', []),
            meta: array_filter([
                'environment' => $this->credentials->environment(),
                // After this moment no refresh works and the user has to connect again.
                'refresh_token_hard_expires_at' => is_numeric($hard) ? $now->addSeconds((int) $hard)->toIso8601String() : null,
            ]),
        );
    }

    protected function request(): PendingRequest
    {
        return $this->http->acceptJson()->timeout((int) config('quickbooks.timeout', 45));
    }

    /**
     * @throws QuickBooksRequestException
     */
    protected function throwUnlessSuccessful(string $method, string $url, Response $response): void
    {
        if (!$response->successful()) {
            throw new QuickBooksRequestException($method, $url, $response->status(), $response->body(), $response->headers(), $response->header('intuit_tid') ?: null);
        }
    }
}
