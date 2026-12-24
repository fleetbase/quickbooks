<?php

namespace Fleetbase\QuickBooks\Support;

use Carbon\CarbonImmutable;

/**
 * How long to wait after QuickBooks says a company is over its limit of calls.
 *
 * HTTP allows `Retry-After` as a number of seconds or as a date. A date, or anything that cannot
 * be read, would otherwise count as no wait at all, so it is read as a date or the configured
 * wait is used. A wait QuickBooks names is capped, so one odd answer cannot hold a company's
 * sync for hours.
 */
final class RetryAfter
{
    /** The longest wait taken from QuickBooks's answer: 15 minutes. */
    public const MAX_SECONDS = 900;

    /**
     * Seconds to wait, at least one, so the queue never retries at once.
     */
    public static function seconds(?string $header): int
    {
        $header = trim((string) $header);
        $now    = CarbonImmutable::now()->getTimestamp();

        if ($header !== '' && ctype_digit($header)) {
            $seconds = min((int) $header, self::MAX_SECONDS);
        } elseif ($header !== '' && ($date = \DateTimeImmutable::createFromFormat('D, d M Y H:i:s \G\M\T', $header, new \DateTimeZone('UTC'))) !== false) {
            $seconds = min($date->getTimestamp() - $now, self::MAX_SECONDS);
        } else {
            $seconds = (int) config('quickbooks.throttle_wait', 60);
        }

        return max(1, $seconds);
    }
}
