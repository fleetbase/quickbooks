<?php

namespace Fleetbase\QuickBooks\Providers;

use Fleetbase\Ledger\Accounting\AccountingProviderRegistry;
use Fleetbase\Ledger\Accounting\Contracts\ReceivesWebhooks;
use Fleetbase\Providers\CoreServiceProvider;
use Fleetbase\QuickBooks\QuickBooksProvider;
use Fleetbase\QuickBooks\QuickBooksWebhookProvider;

// @codeCoverageIgnoreStart
if (!class_exists(CoreServiceProvider::class)) {
    throw new \Exception('QuickBooks cannot be loaded without `fleetbase/core-api` installed!');
}
// @codeCoverageIgnoreEnd

/**
 * QuickBooks extension service provider.
 *
 * Adds QuickBooks to Ledger's accounting sync, so a company connects its QuickBooks Online company from
 * Ledger's "Accounting sync" page, and loads the extension's configuration and its
 * routes: the instance administrator's setup screen, the connection's profile and the page
 * Intuit sends a user to after disconnecting.
 */
class QuickBooksServiceProvider extends CoreServiceProvider
{
    /**
     * Register any application services.
     *
     * @return void
     */
    public function register()
    {
        $this->app->register(CoreServiceProvider::class);
        $this->mergeConfigFrom(__DIR__ . '/../../config/quickbooks.php', 'quickbooks');

        // A Ledger from before accounting sync has no registry: QuickBooks then has nowhere to
        // go, and installing it must not break the instance.
        if (!static::ledgerHasAccountingSync()) {
            return;
        }

        $this->app->afterResolving(AccountingProviderRegistry::class, function (AccountingProviderRegistry $registry): void {
            static::registerAccountingProvider($registry);
        });

        // Ledger may have built its registry before this provider was registered.
        if ($this->app->resolved(AccountingProviderRegistry::class)) {
            static::registerAccountingProvider($this->app->make(AccountingProviderRegistry::class));
        }
    }

    /**
     * Bootstrap any application services.
     *
     * @return void
     */
    public function boot()
    {
        $this->loadRoutesFrom(__DIR__ . '/../routes.php');
    }

    /**
     * Whether the installed Ledger has accounting sync for QuickBooks to plug into.
     */
    protected static function ledgerHasAccountingSync(): bool
    {
        return class_exists(AccountingProviderRegistry::class);
    }

    /**
     * Whether the installed Ledger takes webhooks from accounting providers.
     */
    protected static function ledgerReceivesWebhooks(): bool
    {
        return interface_exists(ReceivesWebhooks::class);
    }

    /**
     * Add QuickBooks to an accounting provider registry, unless it is already there. On a Ledger
     * that takes webhooks, it is the provider that can read payments back.
     */
    public static function registerAccountingProvider(AccountingProviderRegistry $registry): void
    {
        if (!$registry->has(QuickBooksProvider::KEY)) {
            $registry->register(QuickBooksProvider::KEY, static::ledgerReceivesWebhooks() ? QuickBooksWebhookProvider::class : QuickBooksProvider::class);
        }
    }
}
