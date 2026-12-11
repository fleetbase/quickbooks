<?php

namespace Fleetbase\QuickBooks\Support;

use Carbon\CarbonImmutable;

/**
 * Dates as QuickBooks writes and reads them: a day as `2026-12-01`, a moment as ISO 8601 with
 * the company's offset (`2026-12-01T09:30:00-08:00`).
 */
final class QuickBooksDate
{
    /**
     * A moment QuickBooks returned, in UTC. Null when there is none or it cannot be read.
     */
    public static function parse(mixed $value): ?CarbonImmutable
    {
        if ($value instanceof \DateTimeInterface) {
            return CarbonImmutable::instance($value)->utc();
        }

        if (!is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse($value, 'UTC')->utc();
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * A day for QuickBooks. A date Ledger holds is sent as the day it shows, not shifted to UTC.
     */
    public static function date(mixed $value): ?string
    {
        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d');
        }

        if (is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}/', trim($value), $matches) === 1) {
            return $matches[0];
        }

        return self::parse($value)?->format('Y-m-d');
    }
}
