<?php

namespace Fleetbase\QuickBooks\Reference;

use Fleetbase\Ledger\Accounting\DTO\ReferenceItem;
use Fleetbase\Ledger\Accounting\ReferenceKind;
use Fleetbase\Ledger\Models\AccountingConnection;
use Fleetbase\QuickBooks\Client\QuickBooksClient;
use Fleetbase\QuickBooks\Mappers\InvoiceMapper;

/**
 * Reads the lists Ledger caches for the mapping screens: accounts, tax codes, currencies and
 * the company itself. Reading the company also refreshes its profile (see `ProfileReader`).
 */
class ReferenceFetcher
{
    /** The most rows QuickBooks returns for one query. */
    public const PAGE = 1000;

    public function __construct(protected QuickBooksClient $client, protected ProfileReader $profiles)
    {
    }

    /**
     * @return ReferenceItem[]
     */
    public function fetch(AccountingConnection $connection, string $kind): array
    {
        return match ($kind) {
            ReferenceKind::ACCOUNT      => $this->accounts($connection),
            ReferenceKind::TAX_RATE     => $this->taxCodes($connection),
            ReferenceKind::CURRENCY     => $this->currencies($connection),
            ReferenceKind::ORGANISATION => $this->company($connection),
            default                     => [],
        };
    }

    /**
     * Every active account. The type says what an account can be used for: invoices need an
     * Income account, and payments land in a Bank or Other Current Asset account.
     *
     * @return ReferenceItem[]
     */
    protected function accounts(AccountingConnection $connection): array
    {
        $items = [];

        foreach ($this->all($connection, 'Account') as $account) {
            if (empty($account['Id'])) {
                continue;
            }

            $type = isset($account['AccountType']) ? (string) $account['AccountType'] : null;

            $items[] = new ReferenceItem(
                externalId: (string) $account['Id'],
                name: $account['FullyQualifiedName'] ?? $account['Name'] ?? null,
                code: isset($account['AcctNum']) && $account['AcctNum'] !== '' ? (string) $account['AcctNum'] : null,
                type: $type,
                active: ($account['Active'] ?? true) !== false,
                attributes: array_filter([
                    'classification'   => $account['Classification'] ?? null,
                    'sub_type'         => $account['AccountSubType'] ?? null,
                    'currency'         => data_get($account, 'CurrencyRef.value'),
                    'is_revenue'       => in_array($type, ['Income', 'Other Income'], true),
                    'accepts_payments' => in_array($type, ['Bank', 'Other Current Asset'], true),
                ], fn ($value) => $value !== null),
            );
        }

        return $items;
    }

    /**
     * The tax codes a sale can carry, each with the percentage its sales tax rates add up to.
     * The two codes every US company has for "taxable" and "not taxable" are not rates, and
     * are left out.
     *
     * @return ReferenceItem[]
     */
    protected function taxCodes(AccountingConnection $connection): array
    {
        $rates = [];
        foreach ($this->all($connection, 'TaxRate') as $rate) {
            if (!empty($rate['Id'])) {
                $rates[(string) $rate['Id']] = (float) ($rate['RateValue'] ?? 0);
            }
        }

        $items = [];

        foreach ($this->all($connection, 'TaxCode') as $taxCode) {
            $id = (string) ($taxCode['Id'] ?? '');

            if ($id === '' || in_array($id, [InvoiceMapper::US_TAXABLE, InvoiceMapper::US_NOT_TAXABLE], true)) {
                continue;
            }

            $percentage = 0.0;
            foreach ((array) data_get($taxCode, 'SalesTaxRateList.TaxRateDetail', []) as $detail) {
                $percentage += $rates[(string) data_get($detail, 'TaxRateRef.value', '')] ?? 0.0;
            }

            $items[] = new ReferenceItem(
                externalId: $id,
                name: $taxCode['Name'] ?? null,
                code: isset($taxCode['Name']) ? (string) $taxCode['Name'] : null,
                type: 'TaxCode',
                active: ($taxCode['Active'] ?? true) !== false,
                attributes: array_filter([
                    'rate'        => round($percentage, 4),
                    'description' => $taxCode['Description'] ?? null,
                    'taxable'     => $taxCode['Taxable'] ?? null,
                ], fn ($value) => $value !== null),
            );
        }

        return $items;
    }

    /**
     * The home currency, and the others the company has turned on.
     *
     * @return ReferenceItem[]
     */
    protected function currencies(AccountingConnection $connection): array
    {
        $profile = $this->profiles->current($connection);
        $items   = [];

        if ($profile->homeCurrency !== null) {
            $items[$profile->homeCurrency] = new ReferenceItem(externalId: $profile->homeCurrency, name: $profile->homeCurrency, code: $profile->homeCurrency, attributes: ['home' => true]);
        }

        if ($profile->multiCurrency) {
            foreach ($this->all($connection, 'CompanyCurrency') as $currency) {
                $code = strtoupper((string) ($currency['Code'] ?? ''));

                if ($code !== '' && !isset($items[$code])) {
                    $items[$code] = new ReferenceItem(externalId: $code, name: $currency['Name'] ?? $code, code: $code, active: ($currency['Active'] ?? true) !== false);
                }
            }
        }

        return array_values($items);
    }

    /**
     * The company, read fresh. Ledger copies its name, country and currency to the connection.
     *
     * @return ReferenceItem[]
     */
    protected function company(AccountingConnection $connection): array
    {
        $profile = $this->profiles->refresh($connection);

        return [new ReferenceItem(
            externalId: (string) $connection->external_id,
            name: $profile->name,
            attributes: array_filter([
                'country'                    => $profile->country,
                'currency'                   => $profile->homeCurrency,
                'tax_mode'                   => $profile->taxMode(),
                'custom_transaction_numbers' => $profile->customTransactionNumbers,
                'multi_currency'             => $profile->multiCurrency,
            ], fn ($value) => $value !== null),
        )];
    }

    /**
     * Every row of a type, a page at a time.
     *
     * @return array<int, array<string, mixed>>
     */
    protected function all(AccountingConnection $connection, string $type): array
    {
        $rows  = [];
        $start = 1;

        do {
            $page = $this->client->query($connection, "select * from {$type} startposition {$start} maxresults " . self::PAGE)->rows($type);
            $rows = array_merge($rows, $page);
            $start += self::PAGE;
        } while (count($page) === self::PAGE);

        return $rows;
    }
}
