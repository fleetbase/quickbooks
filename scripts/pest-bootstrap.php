<?php

declare(strict_types=1);

/*
 * Loaded before Pest starts (see pest-runner.php). It finds an autoloader, then stands in for
 * the few parts of a Laravel application the extension's code calls, so the tests run without
 * booting a Fleetbase instance.
 */

$root   = dirname(__DIR__);
$ledger = require __DIR__ . '/locate-ledger.php';

foreach (array_filter([$ledger !== null ? $ledger . '/server_vendor/autoload.php' : null, $root . '/server_vendor/autoload.php', $root . '/vendor/autoload.php']) as $candidate) {
    if (is_file($candidate)) {
        require_once $candidate;
        break;
    }
}

// This package's own classes, and Ledger's from the checkout when one is used (its Composer
// autoloader already knows them; this keeps working if that is ever dumped without them).
$namespaces = ['Fleetbase\\QuickBooks\\Tests\\' => $root . '/server/tests/', 'Fleetbase\\QuickBooks\\' => $root . '/server/src/'];
if ($ledger !== null) {
    $namespaces['Fleetbase\\Ledger\\'] = $ledger . '/server/src/';
}

spl_autoload_register(static function (string $class) use ($namespaces): void {
    foreach ($namespaces as $prefix => $directory) {
        if (str_starts_with($class, $prefix)) {
            $file = $directory . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';

            if (is_file($file)) {
                require_once $file;
            }

            return;
        }
    }
});

// Config files call env(), which Laravel reads through vlucas/phpdotenv. Where that is not
// installed (a Ledger checkout does not need it), the process environment is read directly.
if (!class_exists('Dotenv\Repository\RepositoryBuilder') && !class_exists('Illuminate\Support\Env', false)) {
    eval('namespace Illuminate\Support; class Env { public static function get($key, $default = null) { $value = getenv($key); return $value === false ? value($default) : $value; } }');
}

if (!function_exists('config')) {
    function config(?string $key = null, mixed $default = null): mixed
    {
        $repository = Illuminate\Container\Container::getInstance()->make('config');

        return $key === null ? $repository : $repository->get($key, $default);
    }
}

if (!function_exists('app')) {
    function app(?string $abstract = null, array $parameters = []): mixed
    {
        $container = Illuminate\Container\Container::getInstance();

        return $abstract === null ? $container : $container->make($abstract, $parameters);
    }
}

// The profile controller reads the signed-in company from the session. Tests set it with
// `app()->instance('session.values', ['company' => ...])`.
if (!function_exists('session')) {
    function session(?string $key = null, mixed $default = null): mixed
    {
        $container = Illuminate\Container\Container::getInstance();
        $values    = $container->bound('session.values') ? (array) $container->make('session.values') : [];

        return $key === null ? $values : ($values[$key] ?? $default);
    }
}

if (!function_exists('now')) {
    function now($tz = null): Illuminate\Support\Carbon
    {
        return Illuminate\Support\Carbon::now($tz);
    }
}

// A container that answers the few questions service providers ask of an application.
if (!class_exists('Fleetbase\TestSupport\TestContainer')) {
    eval('namespace Fleetbase\TestSupport; class TestContainer extends \Illuminate\Container\Container { public array $registeredProviders = []; public function environment(array|string ...$environments): bool|string { return $environments === [] ? "testing" : in_array("testing", is_array($environments[0] ?? null) ? $environments[0] : $environments, true); } public function runningUnitTests(): bool { return true; } public function runningInConsole(): bool { return true; } public function configurationIsCached(): bool { return false; } public function routesAreCached(): bool { return false; } public function register($provider, $force = false) { $this->registeredProviders[] = $provider; return $provider; } }');
}

// Records the routes a routes file declares, with the middleware in force for each.
if (!class_exists('Fleetbase\TestSupport\RouteRegistrar')) {
    eval('namespace Fleetbase\TestSupport; class RouteRegistrar { public static array $routes = []; public static array $middleware = []; public static array $prefixes = []; public static array $pending = ["middleware" => [], "prefix" => []]; public static function reset(): void { self::$routes = []; self::$middleware = []; self::$prefixes = []; self::$pending = ["middleware" => [], "prefix" => []]; } public function prefix(string $prefix): self { self::$pending["prefix"][] = $prefix; return $this; } public function namespace(string $namespace): self { return $this; } public function middleware(array|string $middleware): self { self::$pending["middleware"] = array_merge(self::$pending["middleware"], (array) $middleware); return $this; } public function group(array|\Closure $attributes, ?\Closure $callback = null): self { [$middleware, $prefixes] = [self::$middleware, self::$prefixes]; self::$middleware = array_merge(self::$middleware, self::$pending["middleware"]); self::$prefixes = array_merge(self::$prefixes, self::$pending["prefix"]); self::$pending = ["middleware" => [], "prefix" => []]; if (is_array($attributes)) { self::$middleware = array_merge(self::$middleware, (array) ($attributes["middleware"] ?? [])); if (isset($attributes["prefix"])) { self::$prefixes[] = $attributes["prefix"]; } } ($callback ?? $attributes)($this); [self::$middleware, self::$prefixes] = [$middleware, $prefixes]; return $this; } public function get(string $uri, mixed $action): self { return $this->add("GET", $uri, $action); } public function post(string $uri, mixed $action): self { return $this->add("POST", $uri, $action); } protected function add(string $method, string $uri, mixed $action): self { self::$routes[] = ["method" => $method, "uri" => implode("/", array_merge(self::$prefixes, [$uri])), "action" => $action, "middleware" => self::$middleware]; return $this; } }');
}

if (!class_exists('Fleetbase\TestSupport\LoggerManager')) {
    eval('namespace Fleetbase\TestSupport; class LoggerManager extends \Psr\Log\NullLogger { public function channel(?string $name = null): self { return $this; } }');
}

if (!class_exists('Fleetbase\TestSupport\ResponseCacheManager')) {
    eval('namespace Fleetbase\TestSupport; class ResponseCacheManager { public function clear(): bool { return true; } }');
}

if (!class_exists('Fleetbase\TestSupport\ReversibleEncrypter')) {
    eval('namespace Fleetbase\TestSupport; class ReversibleEncrypter implements \Illuminate\Contracts\Encryption\Encrypter, \Illuminate\Contracts\Encryption\StringEncrypter { public function encrypt($value, $serialize = true) { return base64_encode($serialize ? serialize($value) : (string) $value); } public function decrypt($payload, $unserialize = true) { $value = base64_decode((string) $payload, true); return $unserialize ? unserialize((string) $value) : $value; } public function encryptString($value) { return $this->encrypt($value, false); } public function decryptString($payload) { return $this->decrypt($payload, false); } public function getKey() { return "test"; } public function getAllKeys() { return ["test"]; } public function getPreviousKeys() { return []; } }');
}

$app = new Fleetbase\TestSupport\TestContainer();
Illuminate\Container\Container::setInstance($app);
Illuminate\Support\Facades\Facade::setFacadeApplication($app);
$app->instance(Illuminate\Container\Container::class, $app);
$app->alias(Illuminate\Container\Container::class, Illuminate\Contracts\Container\Container::class);

$app->singleton('config', fn () => new Illuminate\Config\Repository([
    'app'       => ['url' => 'https://api.example.test'],
    'api'       => ['cache' => ['enabled' => false]],
    'fleetbase' => ['connection' => ['db' => 'testing'], 'console' => ['host' => 'console.example.test', 'secure' => true]],
    'quickbooks'      => require $root . '/server/config/quickbooks.php',
]));
$app->singleton('http', fn () => new Illuminate\Http\Client\Factory());
$app->alias('http', Illuminate\Http\Client\Factory::class);
$app->singleton('cache', fn () => new Illuminate\Cache\Repository(new Illuminate\Cache\ArrayStore()));
$app->alias('cache', Illuminate\Contracts\Cache\Repository::class);
$app->singleton('log', fn () => new Fleetbase\TestSupport\LoggerManager());
$app->singleton('router', fn () => new Fleetbase\TestSupport\RouteRegistrar());
$app->singleton('responsecache', fn () => new Fleetbase\TestSupport\ResponseCacheManager());
// Ledger's credential model encrypts tokens and secrets. Encoding is enough to tell a stored
// value from a plain one in a test.
$app->singleton('encrypter', fn () => new Fleetbase\TestSupport\ReversibleEncrypter());

// Pest looks for an autoloader of its own that a Composer install never has.
set_error_handler(function (int $severity, string $message): bool {
    return str_contains($message, '/pestphp/pest/vendor/autoload.php');
}, E_WARNING);
