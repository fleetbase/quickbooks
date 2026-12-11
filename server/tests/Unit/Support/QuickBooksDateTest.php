<?php

use Carbon\CarbonImmutable;
use Fleetbase\QuickBooks\Support\QuickBooksDate;

test('a moment QuickBooks returned is read as UTC, whatever offset the company writes it in', function () {
    expect(QuickBooksDate::parse('2026-12-01T09:30:00-08:00')?->toIso8601String())->toBe('2026-12-01T17:30:00+00:00')
        ->and(QuickBooksDate::parse('2026-12-01T17:30:00Z')?->getTimestamp())->toBe(QuickBooksDate::parse('2026-12-01T09:30:00-08:00')?->getTimestamp())
        // Without an offset there is nothing to shift by: it is taken as UTC.
        ->and(QuickBooksDate::parse('2026-12-01T09:30:00')?->toIso8601String())->toBe('2026-12-01T09:30:00+00:00')
        ->and(QuickBooksDate::parse(new DateTimeImmutable('2026-12-01 12:30:00', new DateTimeZone('Europe/Kyiv')))?->toIso8601String())->toBe('2026-12-01T10:30:00+00:00');
});

test('anything that is not a time reads as nothing', function () {
    expect(QuickBooksDate::parse(null))->toBeNull()
        ->and(QuickBooksDate::parse(''))->toBeNull()
        ->and(QuickBooksDate::parse('   '))->toBeNull()
        ->and(QuickBooksDate::parse(12345))->toBeNull()
        ->and(QuickBooksDate::parse(['2026-12-01']))->toBeNull()
        ->and(QuickBooksDate::parse('not a date at all'))->toBeNull()
        ->and(QuickBooksDate::date(null))->toBeNull()
        ->and(QuickBooksDate::date(''))->toBeNull()
        ->and(QuickBooksDate::date('nonsense'))->toBeNull();
});

test('a day for QuickBooks is the day Ledger shows, not that day shifted to UTC', function () {
    expect(QuickBooksDate::date('2026-12-01'))->toBe('2026-12-01')
        ->and(QuickBooksDate::date(' 2026-12-01 23:30:00 '))->toBe('2026-12-01')
        ->and(QuickBooksDate::date('2026-12-01T23:30:00-08:00'))->toBe('2026-12-01')
        // 23:30 in New York is already the 2nd in UTC.
        ->and(QuickBooksDate::date(CarbonImmutable::parse('2026-12-01 23:30:00', 'America/New_York')))->toBe('2026-12-01')
        ->and(QuickBooksDate::date(new DateTime('2026-12-01 00:10:00', new DateTimeZone('Asia/Tokyo'))))->toBe('2026-12-01')
        // Not written as a day first: read as a moment.
        ->and(QuickBooksDate::date('1 December 2026'))->toBe('2026-12-01');
});
