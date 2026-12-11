<?php

use Fleetbase\Http\Middleware\AdminGuard;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Route;

$prefix         = Config::get('quickbooks.api.routing.prefix', 'quickbooks');
$internalPrefix = Config::get('quickbooks.api.routing.internal_prefix', 'int');

/*
|--------------------------------------------------------------------------
| QuickBooks Online Extension Routes
|--------------------------------------------------------------------------
|
| Connecting, mapping, syncing and the OAuth callback all belong to Ledger
| (`ledger/int/v1/accounting/...` and `ledger/accounting/quickbooks/callback`).
| The extension adds three things: what the instance administrator's setup
| screen needs (the addresses to register with Intuit, and a check of the app
| keys), what the Options tab says about the connected company, and the page
| Intuit sends a user to after they disconnect the app inside QuickBooks.
|
*/
Route::prefix(is_string($prefix) ? $prefix : 'quickbooks')->namespace('Fleetbase\QuickBooks\Http\Controllers')->group(
    function ($router) use ($internalPrefix) {
        // Public: Intuit opens it in the user's browser, with no Fleetbase session.
        $router->get('disconnected', 'QuickBooksPageController@disconnected');

        $router->prefix(is_string($internalPrefix) ? $internalPrefix : 'int')->group(
            function ($router) {
                $router->group(
                    ['prefix' => 'v1', 'middleware' => ['fleetbase.protected']],
                    function ($router) {
                        $router->get('profile', 'QuickBooksProfileController@show');
                    }
                );

                $router->group(
                    ['prefix' => 'v1', 'middleware' => ['fleetbase.protected', AdminGuard::class]],
                    function ($router) {
                        $router->get('app', 'QuickBooksAppController@show');
                        $router->post('app/test', 'QuickBooksAppController@test');
                    }
                );
            }
        );
    }
);
