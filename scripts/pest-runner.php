<?php

declare(strict_types=1);

/*
 * Runs Pest for this package: `php scripts/pest-runner.php [pest arguments]`.
 *
 * Pest takes the folder above `vendor/` as the project and loads `vendor/autoload.php` from
 * it (pestphp/pest#920), but Composer installs this package's dependencies into
 * `server_vendor/`. So for the length of a run there is a `vendor` entry in this folder:
 *
 *   - after `composer install`, a link to `server_vendor/`;
 *   - without it, when a Ledger checkout is used for the dependencies (see locate-ledger.php),
 *     a small folder holding Pest's launcher and an autoloader that defers to that checkout's.
 *     A link would not do there: PHP resolves it, and Pest would take Ledger as the project.
 *
 * Either is removed when the run ends, so it cannot enter a release.
 */

$root   = dirname(__DIR__);
$ledger = require __DIR__ . '/locate-ledger.php';
$vendor = $root . '/vendor';

$ownVendor = $root . '/server_vendor';
$useOwn    = is_file($ownVendor . '/pestphp/pest/bin/pest');
$borrowed  = !$useOwn && $ledger !== null ? $ledger . '/server_vendor' : null;

if (!$useOwn && ($borrowed === null || !is_file($borrowed . '/pestphp/pest/bin/pest'))) {
    fwrite(STDERR, "Unable to find Pest. Run composer install first, or point LEDGER_PATH at a Ledger checkout that has its dependencies installed.\n");
    exit(1);
}

if (file_exists($vendor) || is_link($vendor)) {
    if (!is_file($vendor . '/pestphp/pest/bin/pest')) {
        fwrite(STDERR, "A vendor entry that does not hold Pest is in the way. Remove it and run again.\n");
        exit(1);
    }
} elseif ($useOwn) {
    symlink('server_vendor', $vendor);
    register_shutdown_function(static function () use ($vendor): void {
        if (is_link($vendor) && readlink($vendor) === 'server_vendor') {
            unlink($vendor);
        }
    });
} else {
    $launcher = $vendor . '/pestphp/pest/bin';
    mkdir($launcher, 0777, true);
    copy($borrowed . '/pestphp/pest/bin/pest', $launcher . '/pest');
    file_put_contents($vendor . '/autoload.php', '<?php return require ' . var_export($borrowed . '/autoload.php', true) . ";\n");

    register_shutdown_function(static function () use ($vendor): void {
        // Only what was put there above: two files and the folders made for them.
        @unlink($vendor . '/pestphp/pest/bin/pest');
        @unlink($vendor . '/autoload.php');
        foreach (['/pestphp/pest/bin', '/pestphp/pest', '/pestphp', ''] as $directory) {
            @rmdir($vendor . $directory);
        }
    });
}

$args = array_slice($argv, 1);

$has = static fn (string $option): bool => array_filter($args, static fn (string $arg): bool => str_starts_with($arg, $option)) !== [];

if (!$has('--configuration')) {
    array_unshift($args, '--configuration=' . $root . '/phpunit.xml.dist');
}

// The PHP tests live in server/tests; tests/ belongs to the Ember engine.
if (!$has('--test-directory')) {
    array_unshift($args, '--test-directory=server/tests');
}

$command = array_merge([
    PHP_BINARY,
    '-d',
    'display_errors=1',
    '-d',
    'error_reporting=8191',
    '-d',
    'auto_prepend_file=' . __DIR__ . '/pest-bootstrap.php',
    $vendor . '/pestphp/pest/bin/pest',
], $args);

chdir($root);
passthru(implode(' ', array_map('escapeshellarg', $command)), $exitCode);

exit($exitCode);
