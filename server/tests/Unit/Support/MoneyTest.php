<?php

use Fleetbase\QuickBooks\Support\Money;

test('amounts convert between minor units and the decimals QuickBooks takes', function () {
    expect(Money::toDecimal(1050, 'USD'))->toBe(10.5)
        ->and(Money::toDecimal('1050', 'usd'))->toBe(10.5)
        ->and(Money::toDecimal(null, 'USD'))->toBe(0.0)
        ->and(Money::toDecimal(1050, 'JPY'))->toBe(1050.0)
        ->and(Money::toDecimal(1050, null))->toBe(10.5)
        ->and(Money::toDecimal(-250, 'USD'))->toBe(-2.5)
        ->and(Money::toMinor(10.5, 'USD'))->toBe(1050)
        ->and(Money::toMinor('19.99', 'EUR'))->toBe(1999)
        // 0.29 * 100 is 28.999999999999996 as a float: it is rounded, not cut.
        ->and(Money::toMinor(0.29, 'USD'))->toBe(29)
        ->and(Money::toMinor(110, 'USD'))->toBe(11000)
        ->and(Money::toMinor(null, 'USD'))->toBe(0)
        ->and(Money::toMinor(1050, 'JPY'))->toBe(1050);
});

test('every amount in cents survives the trip to QuickBooks and back', function () {
    foreach ([1, 5, 29, 57, 115, 1999, 10001, 123456789] as $minor) {
        expect(Money::toMinor(Money::toDecimal($minor, 'USD'), 'USD'))->toBe($minor);
    }
});

test('a currency is known by how many decimal places it has', function () {
    expect(Money::exponent('KWD'))->toBe(3)
        ->and(Money::exponent(' jpy '))->toBe(0)
        ->and(Money::exponent('USD'))->toBe(2)
        ->and(Money::exponent('XXX'))->toBe(2)
        ->and(Money::exponent(null))->toBe(2);
});

test('three decimal currencies are recognised as not fitting QuickBooks', function () {
    expect(Money::isSupported('KWD'))->toBeFalse()
        ->and(Money::isSupported('bhd'))->toBeFalse()
        ->and(Money::isSupported('JPY'))->toBeTrue()
        ->and(Money::isSupported('USD'))->toBeTrue()
        ->and(Money::isSupported(null))->toBeTrue();
});

test('amounts are written for people with their currency', function () {
    expect(Money::format(1050, 'USD'))->toBe('10.50 USD')
        ->and(Money::format(1050, 'jpy'))->toBe('1050 JPY')
        ->and(Money::format(2, 'USD'))->toBe('0.02 USD')
        ->and(Money::format(1234, 'KWD'))->toBe('1.234 KWD')
        ->and(Money::format(5, null))->toBe('0.05');
});
