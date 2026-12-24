<?php

use Carbon\CarbonImmutable;
use Fleetbase\QuickBooks\Support\RetryAfter;

beforeEach(fn () => CarbonImmutable::setTestNow('2026-12-11 10:00:00'));
afterEach(fn () => CarbonImmutable::setTestNow());

test('a wait is read from seconds or a date, capped, and never less than a second', function (?string $header, int $seconds) {
    expect(RetryAfter::seconds($header))->toBe($seconds);
})->with([
    'seconds'                  => ['42', 42],
    'seconds with spaces'      => [' 42 ', 42],
    'no wait'                  => ['0', 1],
    'more than the cap'        => ['86400', 900],
    'more digits than an int'  => ['99999999999999999999999', 900],
    'a date'                   => ['Fri, 11 Dec 2026 10:02:00 GMT', 120],
    'a date past the cap'      => ['Sat, 12 Dec 2026 10:00:00 GMT', 900],
    'a date already past'      => ['Fri, 11 Dec 2026 09:00:00 GMT', 1],
    // Anything else is not a wait QuickBooks named: the configured wait is used.
    'a negative number'        => ['-5', 60],
    'a date in another format' => ['2026-12-11T10:02:00Z', 60],
    'words'                    => ['soon', 60],
    'empty'                    => ['', 60],
    'missing'                  => [null, 60],
]);

test('the configured wait is the operator\'s choice, so it is not capped', function () {
    config()->set('quickbooks.throttle_wait', 1800);

    expect(RetryAfter::seconds(null))->toBe(1800);

    config()->set('quickbooks.throttle_wait', 0);

    expect(RetryAfter::seconds(null))->toBe(1);
});
