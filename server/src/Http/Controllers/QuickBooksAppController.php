<?php

namespace Fleetbase\QuickBooks\Http\Controllers;

use Fleetbase\Ledger\Accounting\Services\ConnectionManager;
use Fleetbase\QuickBooks\Auth\AppCredentials;
use Fleetbase\QuickBooks\Auth\QuickBooksOAuth;
use Fleetbase\Support\Utils;
use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controller;

/**
 * What the instance administrator's QuickBooks screen needs beyond Ledger's own app-credentials
 * endpoint (which stores and returns the client id, secret and environment): the addresses to
 * paste into the Intuit app, and a way to check that Intuit accepts what was entered.
 *
 * Nothing here returns a secret.
 */
class QuickBooksAppController extends Controller
{
    public function show(AppCredentials $credentials): JsonResponse
    {
        $redirectUri = $credentials->redirectUri();
        $console     = $this->consoleUrl();

        return new JsonResponse([
            'redirect_uri' => $redirectUri,
            // Intuit refuses anything but https (and http://localhost with sandbox keys), so say so up front.
            'redirect_uri_allowed' => $credentials->redirectUriIsAllowed($redirectUri),
            // Where Intuit sends a user who opens the app from inside QuickBooks, and one who
            // asks to connect again there: the page the connection is managed on.
            'launch_url'    => $console,
            'reconnect_url' => $console,
            // Where Intuit sends a user who disconnected the app inside QuickBooks.
            'disconnect_url' => $this->disconnectUrl(),
            'configured'     => $credentials->configured(),
            'source'         => $credentials->source(),
            'environment'    => $credentials->environment(),
        ]);
    }

    public function test(QuickBooksOAuth $oauth): JsonResponse
    {
        return new JsonResponse($oauth->checkAppCredentials());
    }

    /**
     * Ledger's Accounting sync page in the console, when the console's address is known.
     */
    protected function consoleUrl(): ?string
    {
        if (empty(config('fleetbase.console.host'))) {
            return null;
        }

        return Utils::consoleUrl(ltrim(ConnectionManager::DEFAULT_REDIRECT, '/'));
    }

    /**
     * The public page of this API that says the app was disconnected.
     */
    protected function disconnectUrl(): ?string
    {
        try {
            $base = app(ConnectionManager::class)->redirectBase();
        } catch (\Throwable) {
            return null;
        }

        return rtrim($base, '/') . '/' . trim((string) config('quickbooks.api.routing.prefix', 'quickbooks'), '/') . '/disconnected';
    }
}
