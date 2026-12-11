<?php

namespace Fleetbase\QuickBooks\Support;

/**
 * What the sync has to know about a QuickBooks company before it writes to it: where it is,
 * its home currency, and the settings that change what an invoice may carry.
 */
final class CompanyProfile
{
    /** A US company whose sales tax QuickBooks calculates itself. */
    public const AUTOMATED_SALES_TAX = 'automated_sales_tax';

    /** Sales tax is not set up in the company. */
    public const NO_SALES_TAX = 'no_sales_tax';

    /** Every line names a tax code (companies outside the US), or the invoice names one (US, manual sales tax). */
    public const TAX_CODES = 'tax_codes';

    public function __construct(
        public ?string $name = null,
        public ?string $country = null,
        public ?string $homeCurrency = null,
        public bool $usingSalesTax = false,
        public bool $automatedSalesTax = false,
        public bool $customTransactionNumbers = false,
        public bool $multiCurrency = false,
        public ?string $fetchedAt = null,
    ) {
    }

    public function isUs(): bool
    {
        return strtoupper((string) $this->country) === 'US';
    }

    /**
     * How tax goes on an invoice for this company.
     */
    public function taxMode(): string
    {
        if (!$this->usingSalesTax) {
            return self::NO_SALES_TAX;
        }

        return $this->isUs() && $this->automatedSalesTax ? self::AUTOMATED_SALES_TAX : self::TAX_CODES;
    }

    /**
     * Whether the user has to match Ledger's tax rates to QuickBooks tax codes.
     */
    public function needsTaxMapping(): bool
    {
        return $this->taxMode() === self::TAX_CODES;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'name'                       => $this->name,
            'country'                    => $this->country,
            'home_currency'              => $this->homeCurrency,
            'using_sales_tax'            => $this->usingSalesTax,
            'automated_sales_tax'        => $this->automatedSalesTax,
            'custom_transaction_numbers' => $this->customTransactionNumbers,
            'multi_currency'             => $this->multiCurrency,
            'fetched_at'                 => $this->fetchedAt,
        ];
    }

    /**
     * @param array<string, mixed> $data what `toArray()` gave
     */
    public static function fromArray(array $data): self
    {
        return new self(
            name: isset($data['name']) ? (string) $data['name'] : null,
            country: isset($data['country']) ? (string) $data['country'] : null,
            homeCurrency: isset($data['home_currency']) ? strtoupper((string) $data['home_currency']) : null,
            usingSalesTax: (bool) ($data['using_sales_tax'] ?? false),
            automatedSalesTax: (bool) ($data['automated_sales_tax'] ?? false),
            customTransactionNumbers: (bool) ($data['custom_transaction_numbers'] ?? false),
            multiCurrency: (bool) ($data['multi_currency'] ?? false),
            fetchedAt: isset($data['fetched_at']) ? (string) $data['fetched_at'] : null,
        );
    }
}
