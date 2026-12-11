<?php

declare(strict_types=1);

/*
 * Finds a Ledger checkout to test against while developing both extensions side by side.
 *
 * QuickBooks is a provider for Ledger's accounting sync, so its tests need Ledger's classes. In CI
 * they come from Composer (`server_vendor`). On a developer's machine a Ledger checkout that
 * has its own dependencies installed is used instead, when one is found: the folder named by
 * the LEDGER_PATH environment variable, or a `ledger` folder next to this one. A checkout is
 * only used when it has accounting sync, so an older Ledger next door is ignored.
 *
 * Returns the checkout's absolute path, or null to use this package's own `server_vendor`.
 */
return (static function (): ?string {
    $candidates = array_filter([getenv('LEDGER_PATH') ?: null, dirname(__DIR__, 2) . '/ledger']);

    foreach ($candidates as $candidate) {
        $path = realpath($candidate);

        if ($path !== false && is_file($path . '/server_vendor/autoload.php') && is_file($path . '/server/src/Accounting/Contracts/AccountingProvider.php')) {
            return $path;
        }
    }

    return null;
})();
