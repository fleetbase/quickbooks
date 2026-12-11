<?php

use Carbon\CarbonImmutable;
use Fleetbase\QuickBooks\Reference\ProfileReader;
use Fleetbase\QuickBooks\Support\CompanyProfile;

beforeEach(function () {
    quickbooksDatabase();
    CarbonImmutable::setTestNow('2026-12-11 10:00:00');
});

afterEach(function () {
    CarbonImmutable::setTestNow();
});

function quickbooksPreferencesApi(): Illuminate\Http\Client\Factory
{
    return quickbooksApi([
        'GET companyinfo/' . QUICKBOOKS_TEST_REALM  => quickbooksEntity('CompanyInfo', ['CompanyName' => 'Maple Haulage Ltd', 'Country' => 'ca']),
        'GET preferences'                           => quickbooksEntity('Preferences', [
            'TaxPrefs'        => ['UsingSalesTax' => true, 'PartnerTaxEnabled' => false],
            'SalesFormsPrefs' => ['CustomTxnNumbers' => true],
            'CurrencyPrefs'   => ['MultiCurrencyEnabled' => true, 'HomeCurrency' => ['value' => 'cad']],
        ]),
    ]);
}

test('the profile is read from company info and preferences, and kept', function () {
    $http       = quickbooksPreferencesApi();
    $connection = quickbooksSavedConnection(['provider_state' => null]);

    $profile = (new ProfileReader(quickbooksClient($http)))->refresh($connection);

    expect($profile->toArray())->toBe([
        'name'                       => 'Maple Haulage Ltd',
        'country'                    => 'CA',
        'home_currency'              => 'CAD',
        'using_sales_tax'            => true,
        'automated_sales_tax'        => false,
        'custom_transaction_numbers' => true,
        'multi_currency'             => true,
        'fetched_at'                 => '2026-12-11T10:00:00+00:00',
    ])
        ->and($profile->taxMode())->toBe(CompanyProfile::TAX_CODES)
        ->and($connection->fresh()->state('profile.home_currency'))->toBe('CAD');
});

test('a profile read within the day is used as it is', function () {
    $http       = quickbooksHttp();
    $connection = quickbooksCompany(['fetched_at' => '2026-12-10T11:00:00+00:00', 'country' => 'GB']);

    expect((new ProfileReader(quickbooksClient($http)))->current($connection)->country)->toBe('GB');
    $http->assertNothingSent();
});

test('an older profile, or none, is read again', function () {
    $stale = quickbooksCompany(['fetched_at' => '2026-12-10T09:00:00+00:00', 'country' => 'GB']);
    $none  = quickbooksSavedConnection(['company_uuid' => 'company-none', 'provider_state' => ['service_item' => ['id' => '1']]]);

    expect((new ProfileReader(quickbooksClient(quickbooksPreferencesApi())))->current($stale)->country)->toBe('CA')
        ->and((new ProfileReader(quickbooksClient(quickbooksPreferencesApi())))->current($none)->country)->toBe('CA')
        // Other state stays where it was.
        ->and($none->fresh()->state('service_item'))->toBe(['id' => '1']);
});

test('what is stored is read without a call, and nothing stored is null', function () {
    $reader = new ProfileReader(quickbooksClient(quickbooksHttp()));

    expect($reader->stored(quickbooksConnection(['provider_state' => null])))->toBeNull()
        ->and($reader->stored(quickbooksConnection(['provider_state' => ['profile' => ['country' => 'US']]])))->toBeNull()
        ->and($reader->stored(quickbooksConnection())?->country)->toBe('US');
});

test('a company that leaves settings out is read with them off', function () {
    $http = quickbooksApi([
        'GET companyinfo/*' => quickbooksEntity('CompanyInfo', ['CompanyName' => 'Bare', 'Country' => '']),
        'GET preferences'   => quickbooksEntity('Preferences', []),
    ]);

    $profile = (new ProfileReader(quickbooksClient($http)))->refresh(quickbooksCompany());

    expect($profile->country)->toBeNull()
        ->and($profile->homeCurrency)->toBeNull()
        ->and($profile->taxMode())->toBe(CompanyProfile::NO_SALES_TAX)
        ->and($profile->multiCurrency)->toBeFalse();
});
