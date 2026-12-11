<?php

namespace Fleetbase\QuickBooks\Reference;

use Carbon\CarbonImmutable;
use Fleetbase\Ledger\Models\AccountingConnection;
use Fleetbase\QuickBooks\Client\QuickBooksClient;
use Fleetbase\QuickBooks\Support\CompanyProfile;

/**
 * Reads a company's profile from QuickBooks and keeps it on the connection.
 *
 * It costs two reads (company info and preferences), so it is kept for a day: a setting the
 * accountant changes in QuickBooks, such as turning on custom transaction numbers, is picked up
 * by the next day's sync, or at once when the user refreshes the lists on the Mapping tab.
 */
class ProfileReader
{
    /** Where the profile is kept in the connection's provider state. */
    public const STATE_KEY = 'profile';

    /** Hours a stored profile is used before it is read again. */
    public const MAX_AGE_HOURS = 24;

    public function __construct(protected QuickBooksClient $client)
    {
    }

    /**
     * The profile as it was last read, however old. Null when it was never read. Makes no call.
     */
    public function stored(AccountingConnection $connection): ?CompanyProfile
    {
        $stored = $connection->state(self::STATE_KEY);

        return is_array($stored) && !empty($stored['fetched_at']) ? CompanyProfile::fromArray($stored) : null;
    }

    /**
     * The profile, read from QuickBooks when there is none stored or it is more than a day old.
     */
    public function current(AccountingConnection $connection): CompanyProfile
    {
        $stored = $this->stored($connection);

        if ($stored !== null && CarbonImmutable::parse((string) $stored->fetchedAt)->greaterThan(CarbonImmutable::now()->subHours(self::MAX_AGE_HOURS))) {
            return $stored;
        }

        return $this->refresh($connection);
    }

    /**
     * Read the profile from QuickBooks now and keep it.
     */
    public function refresh(AccountingConnection $connection): CompanyProfile
    {
        $company      = $this->client->get($connection, 'companyinfo/' . rawurlencode((string) $connection->external_id))->entity('CompanyInfo') ?? [];
        $preferences  = $this->client->get($connection, 'preferences')->entity('Preferences') ?? [];
        $homeCurrency = data_get($preferences, 'CurrencyPrefs.HomeCurrency.value');

        $profile = new CompanyProfile(
            name: isset($company['CompanyName']) ? (string) $company['CompanyName'] : null,
            country: isset($company['Country']) && $company['Country'] !== '' ? strtoupper((string) $company['Country']) : null,
            homeCurrency: is_string($homeCurrency) && $homeCurrency !== '' ? strtoupper($homeCurrency) : null,
            usingSalesTax: (bool) data_get($preferences, 'TaxPrefs.UsingSalesTax', false),
            automatedSalesTax: (bool) data_get($preferences, 'TaxPrefs.PartnerTaxEnabled', false),
            customTransactionNumbers: (bool) data_get($preferences, 'SalesFormsPrefs.CustomTxnNumbers', false),
            multiCurrency: (bool) data_get($preferences, 'CurrencyPrefs.MultiCurrencyEnabled', false),
            fetchedAt: CarbonImmutable::now()->toIso8601String(),
        );

        $connection->rememberState(self::STATE_KEY, $profile->toArray());

        return $profile;
    }
}
