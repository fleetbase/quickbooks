<?php

namespace Fleetbase\QuickBooks\Support;

/**
 * Converts between Ledger's amounts (integers in the currency's smallest unit) and the
 * decimal amounts QuickBooks's API takes.
 */
final class Money
{
    /**
     * Currencies with no minor unit: Ledger's 1000 is 1000.
     */
    private const ZERO_DECIMAL = ['BIF', 'CLP', 'DJF', 'GNF', 'ISK', 'JPY', 'KMF', 'KRW', 'PYG', 'RWF', 'UGX', 'UYI', 'VND', 'VUV', 'XAF', 'XOF', 'XPF'];

    /**
     * Currencies with three decimal places: Ledger's 1234 is 1.234.
     */
    private const THREE_DECIMAL = ['BHD', 'IQD', 'JOD', 'KWD', 'LYD', 'OMR', 'TND'];

    /**
     * How many decimal places the currency has. An unknown or missing currency has two.
     */
    public static function exponent(?string $currency): int
    {
        $currency = strtoupper(trim((string) $currency));

        if (in_array($currency, self::ZERO_DECIMAL, true)) {
            return 0;
        }

        return in_array($currency, self::THREE_DECIMAL, true) ? 3 : 2;
    }

    /**
     * Whether QuickBooks can hold the currency's amounts exactly. QuickBooks keeps totals to two decimal
     * places, so a three-decimal amount would be rounded there and never match Ledger.
     */
    public static function isSupported(?string $currency): bool
    {
        return self::exponent($currency) <= 2;
    }

    /**
     * The amount as QuickBooks wants it: 1050 USD is 10.5, 1050 JPY is 1050.0.
     */
    public static function toDecimal(int|string|null $minor, ?string $currency): float
    {
        $exponent = self::exponent($currency);

        return round(((int) $minor) / (10 ** $exponent), $exponent);
    }

    /**
     * QuickBooks's decimal amount in Ledger's smallest unit: 10.5 USD is 1050.
     */
    public static function toMinor(int|float|string|null $decimal, ?string $currency): int
    {
        return (int) round(((float) $decimal) * (10 ** self::exponent($currency)));
    }

    /**
     * The amount written for a person: "10.50 USD".
     */
    public static function format(int|string|null $minor, ?string $currency): string
    {
        $exponent = self::exponent($currency);
        $amount   = number_format(((int) $minor) / (10 ** $exponent), $exponent, '.', '');

        return trim($amount . ' ' . strtoupper((string) $currency));
    }
}
