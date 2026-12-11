<?php

use Fleetbase\QuickBooks\Support\CompanyProfile;

test('how tax goes on an invoice follows from where the company is and how its sales tax is set up', function (array $settings, string $mode, bool $needsMapping) {
    $profile = CompanyProfile::fromArray(quickbooksProfile($settings));

    expect($profile->taxMode())->toBe($mode)
        ->and($profile->needsTaxMapping())->toBe($needsMapping);
})->with([
    'US, automated sales tax'           => [quickbooksUsAutomatedTax(), CompanyProfile::AUTOMATED_SALES_TAX, false],
    'US, manual sales tax'              => [quickbooksUsManualTax(), CompanyProfile::TAX_CODES, true],
    'outside the US'                    => [quickbooksNonUsTax(), CompanyProfile::TAX_CODES, true],
    // QuickBooks only has automated sales tax in the US: the flag means nothing elsewhere.
    'outside the US, flag set anyway'   => [['automated_sales_tax' => true] + quickbooksNonUsTax('CA', 'CAD'), CompanyProfile::TAX_CODES, true],
    'US, no sales tax'                  => [quickbooksNoSalesTax(), CompanyProfile::NO_SALES_TAX, false],
    'outside the US, no sales tax'      => [quickbooksNoSalesTax('AU', 'AUD'), CompanyProfile::NO_SALES_TAX, false],
    // Sales tax off wins over a leftover "automated" flag.
    'US, sales tax off, flag left over' => [['automated_sales_tax' => true] + quickbooksNoSalesTax(), CompanyProfile::NO_SALES_TAX, false],
]);

test('the country is compared without regard to case, and no country is not the US', function () {
    expect((new CompanyProfile(country: 'us'))->isUs())->toBeTrue()
        ->and((new CompanyProfile(country: 'US'))->isUs())->toBeTrue()
        ->and((new CompanyProfile(country: 'GB'))->isUs())->toBeFalse()
        ->and((new CompanyProfile())->isUs())->toBeFalse();
});

test('a profile comes back from the connection as it was stored', function () {
    $profile = new CompanyProfile('Acme Freight LLC', 'US', 'USD', true, true, true, true, '2026-12-11T10:00:00+00:00');

    expect($profile->toArray())->toBe([
        'name'                       => 'Acme Freight LLC',
        'country'                    => 'US',
        'home_currency'              => 'USD',
        'using_sales_tax'            => true,
        'automated_sales_tax'        => true,
        'custom_transaction_numbers' => true,
        'multi_currency'             => true,
        'fetched_at'                 => '2026-12-11T10:00:00+00:00',
    ])->and(CompanyProfile::fromArray($profile->toArray()))->toEqual($profile);
});

test('a profile stored with parts missing reads as a company with nothing turned on', function () {
    $profile = CompanyProfile::fromArray(['home_currency' => 'eur', 'using_sales_tax' => 1]);

    expect($profile->name)->toBeNull()
        ->and($profile->country)->toBeNull()
        ->and($profile->homeCurrency)->toBe('EUR')
        ->and($profile->usingSalesTax)->toBeTrue()
        ->and($profile->automatedSalesTax)->toBeFalse()
        ->and($profile->customTransactionNumbers)->toBeFalse()
        ->and($profile->multiCurrency)->toBeFalse()
        ->and($profile->fetchedAt)->toBeNull()
        ->and(CompanyProfile::fromArray([])->taxMode())->toBe(CompanyProfile::NO_SALES_TAX);
});
