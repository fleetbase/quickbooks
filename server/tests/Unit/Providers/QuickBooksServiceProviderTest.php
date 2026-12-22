<?php

use Fleetbase\Http\Middleware\AdminGuard;
use Fleetbase\Ledger\Accounting\AccountingProviderRegistry;
use Fleetbase\Providers\CoreServiceProvider;
use Fleetbase\QuickBooks\Providers\QuickBooksServiceProvider;
use Fleetbase\QuickBooks\QuickBooksProvider;
use Fleetbase\QuickBooks\QuickBooksWebhookProvider;
use Fleetbase\TestSupport\RouteRegistrar;
use Fleetbase\TestSupport\TestContainer;
use Illuminate\Config\Repository as ConfigRepository;
use Illuminate\Support\Facades\Facade;

/** A fresh application, so one test's registry is not another's. */
function quickbooksApplication(): TestContainer
{
    $app = new TestContainer();
    $app->instance(Illuminate\Contracts\Container\Container::class, $app);
    // A Laravel application has a cache store bound; the provider's client keeps its pauses in it.
    $app->instance(Illuminate\Contracts\Cache\Repository::class, new Illuminate\Cache\Repository(new Illuminate\Cache\ArrayStore()));
    $app->instance('config', new ConfigRepository(['quickbooks' => ['client_id' => 'from-the-instance']]));
    $app->instance('router', new RouteRegistrar());

    return $app;
}

/** The provider on an instance whose Ledger is older than accounting sync. */
class QuickBooksServiceProviderOnOldLedger extends QuickBooksServiceProvider
{
    protected static function ledgerHasAccountingSync(): bool
    {
        return false;
    }
}

/** The provider on an instance whose Ledger has accounting sync but takes no webhooks (0.1.2, 0.1.3). */
class QuickBooksServiceProviderWithoutWebhooks extends QuickBooksServiceProvider
{
    protected static function ledgerReceivesWebhooks(): bool
    {
        return false;
    }
}

afterEach(function () {
    // Routes are declared through the Route facade, which follows the application in use.
    Facade::setFacadeApplication(Illuminate\Container\Container::getInstance());
    Facade::clearResolvedInstances();
});

test('registering adds QuickBooks to every accounting provider registry Ledger builds', function () {
    $app = quickbooksApplication();

    (new QuickBooksServiceProvider($app))->register();

    $registry = $app->make(AccountingProviderRegistry::class);

    expect($app->registeredProviders)->toBe([CoreServiceProvider::class])
        ->and($registry->has('quickbooks'))->toBeTrue()
        ->and($registry->get('quickbooks'))->toBeInstanceOf(QuickBooksProvider::class)
        // The package's defaults sit under what the instance configured.
        ->and($app['config']->get('quickbooks.client_id'))->toBe('from-the-instance')
        ->and($app['config']->get('quickbooks.token_url'))->toBe('https://oauth.platform.intuit.com/oauth2/v1/tokens/bearer')
        ->and($app['config']->get('quickbooks.scopes'))->toBe(['com.intuit.quickbooks.accounting']);
});

test('a registry Ledger built before QuickBooks was registered gets QuickBooks too', function () {
    $app = quickbooksApplication();
    $app->singleton(AccountingProviderRegistry::class);
    $registry = $app->make(AccountingProviderRegistry::class);

    expect($registry->has('quickbooks'))->toBeFalse();

    (new QuickBooksServiceProvider($app))->register();

    expect($registry->has('quickbooks'))->toBeTrue();
});

test('on a Ledger without accounting sync the extension loads and registers nothing', function () {
    $app = quickbooksApplication();

    (new QuickBooksServiceProviderOnOldLedger($app))->register();

    expect($app->make(AccountingProviderRegistry::class)->has('quickbooks'))->toBeFalse()
        ->and($app['config']->get('quickbooks.minor_version'))->toBe(75);
});

test('QuickBooks is registered once however often it is asked', function () {
    $registry = new AccountingProviderRegistry(quickbooksApplication());

    QuickBooksServiceProvider::registerAccountingProvider($registry);
    QuickBooksServiceProvider::registerAccountingProvider($registry);

    expect($registry->keys())->toBe(['quickbooks']);
});

test('a Ledger that takes webhooks gets the QuickBooks provider that reads payments back', function () {
    $registry = new AccountingProviderRegistry(quickbooksApplication());

    QuickBooksServiceProvider::registerAccountingProvider($registry);

    expect($registry->get('quickbooks'))->toBeInstanceOf(QuickBooksWebhookProvider::class);
});

test('a Ledger that takes no webhooks gets the provider that only sends', function () {
    $registry = new AccountingProviderRegistry(quickbooksApplication());

    QuickBooksServiceProviderWithoutWebhooks::registerAccountingProvider($registry);

    expect(get_class($registry->get('quickbooks')))->toBe(QuickBooksProvider::class);
});

test('booting loads the routes: a public page, one for signed-in users, and the setup screen for administrators only', function () {
    $app = quickbooksApplication();
    Facade::setFacadeApplication($app);
    Facade::clearResolvedInstances();
    RouteRegistrar::reset();

    (new QuickBooksServiceProvider($app))->boot();

    expect(RouteRegistrar::$routes)->toBe([
        ['method' => 'GET', 'uri' => 'quickbooks/disconnected', 'action' => 'QuickBooksPageController@disconnected', 'middleware' => []],
        ['method' => 'GET', 'uri' => 'quickbooks/int/v1/profile', 'action' => 'QuickBooksProfileController@show', 'middleware' => ['fleetbase.protected']],
        ['method' => 'GET', 'uri' => 'quickbooks/int/v1/app', 'action' => 'QuickBooksAppController@show', 'middleware' => ['fleetbase.protected', AdminGuard::class]],
        ['method' => 'POST', 'uri' => 'quickbooks/int/v1/app/test', 'action' => 'QuickBooksAppController@test', 'middleware' => ['fleetbase.protected', AdminGuard::class]],
    ]);
});

test('the route prefixes can be changed in config and fall back when they are not text', function () {
    $app = quickbooksApplication();
    $app['config']->set('quickbooks.api.routing', ['prefix' => 'accounting-qbo', 'internal_prefix' => ['not', 'text']]);
    Facade::setFacadeApplication($app);
    Facade::clearResolvedInstances();
    RouteRegistrar::reset();

    require dirname(__DIR__, 3) . '/src/routes.php';

    $app['config']->set('quickbooks.api.routing', ['prefix' => null, 'internal_prefix' => 'internal']);
    require dirname(__DIR__, 3) . '/src/routes.php';

    expect(array_column(RouteRegistrar::$routes, 'uri'))->toBe([
        'accounting-qbo/disconnected', 'accounting-qbo/int/v1/profile', 'accounting-qbo/int/v1/app', 'accounting-qbo/int/v1/app/test',
        'quickbooks/disconnected', 'quickbooks/internal/v1/profile', 'quickbooks/internal/v1/app', 'quickbooks/internal/v1/app/test',
    ]);
});
