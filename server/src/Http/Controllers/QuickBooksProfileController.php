<?php

namespace Fleetbase\QuickBooks\Http\Controllers;

use Fleetbase\Ledger\Models\AccountingConnection;
use Fleetbase\QuickBooks\Auth\AppCredentials;
use Fleetbase\QuickBooks\QuickBooksProvider;
use Fleetbase\QuickBooks\Reference\ProfileReader;
use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controller;

/**
 * What the Options tab says about the company that is connected: the settings in QuickBooks
 * that change how invoices go over, and when the connection has to be renewed.
 */
class QuickBooksProfileController extends Controller
{
    public function show(ProfileReader $profiles, AppCredentials $credentials): JsonResponse
    {
        $connection = AccountingConnection::query()
            ->where('company_uuid', session('company'))
            ->where('provider', QuickBooksProvider::KEY)
            ->first();

        if (!$connection instanceof AccountingConnection || !$connection->isConnected()) {
            return new JsonResponse(['connected' => false]);
        }

        try {
            $profile = $profiles->stored($connection) ?? $profiles->current($connection);
        } catch (\Throwable) {
            // QuickBooks cannot be asked right now: the tab shows its options without the notes.
            $profile = null;
        }

        $meta        = (array) ($connection->credential->meta ?? []);
        $environment = $meta['environment'] ?? $credentials->environment();

        return new JsonResponse([
            'connected'                     => true,
            'sandbox'                       => $environment === AppCredentials::SANDBOX,
            'country'                       => $profile?->country,
            'home_currency'                 => $profile?->homeCurrency,
            'tax_mode'                      => $profile?->taxMode(),
            'custom_transaction_numbers'    => $profile?->customTransactionNumbers,
            'multi_currency'                => $profile?->multiCurrency,
            'refresh_token_hard_expires_at' => $meta['refresh_token_hard_expires_at'] ?? null,
        ]);
    }
}
