<?php

use Fleetbase\Ledger\Accounting\ReferenceKind;
use Fleetbase\QuickBooks\Reference\ProfileReader;
use Fleetbase\QuickBooks\Reference\ReferenceFetcher;
use Illuminate\Http\Client\Factory as HttpFactory;

beforeEach(function () {
    quickbooksDatabase();
});

function quickbooksFetcher(HttpFactory $http): ReferenceFetcher
{
    $client = quickbooksClient($http);

    return new ReferenceFetcher($client, new ProfileReader($client));
}

test('accounts come with their type, number, and what they can be used for', function () {
    $http = quickbooksApi(['GET query?query=select * from Account startposition 1 maxresults 1000' => quickbooksRows('Account', [
        ['Id' => '1', 'Name' => 'Sales', 'FullyQualifiedName' => 'Revenue:Sales', 'AcctNum' => '4000', 'AccountType' => 'Income', 'Classification' => 'Revenue', 'AccountSubType' => 'SalesOfProductIncome', 'CurrencyRef' => ['value' => 'USD']],
        ['Id' => '2', 'Name' => 'Checking', 'AcctNum' => '', 'AccountType' => 'Bank', 'Active' => false],
        ['Name' => 'No id'],
    ])]);

    $items = quickbooksFetcher($http)->fetch(quickbooksCompany(), ReferenceKind::ACCOUNT);

    expect($items)->toHaveCount(2)
        ->and($items[0]->externalId)->toBe('1')
        ->and($items[0]->name)->toBe('Revenue:Sales')
        ->and($items[0]->code)->toBe('4000')
        ->and($items[0]->type)->toBe('Income')
        ->and($items[0]->active)->toBeTrue()
        ->and($items[0]->attributes)->toBe(['classification' => 'Revenue', 'sub_type' => 'SalesOfProductIncome', 'currency' => 'USD', 'is_revenue' => true, 'accepts_payments' => false])
        ->and($items[1]->name)->toBe('Checking')
        ->and($items[1]->code)->toBeNull()
        ->and($items[1]->active)->toBeFalse()
        ->and($items[1]->attributes)->toBe(['is_revenue' => false, 'accepts_payments' => true]);
});

test('a long list is read a page at a time', function () {
    $page = array_map(fn (int $n) => ['Id' => (string) $n, 'Name' => "Account {$n}", 'AccountType' => 'Expense'], range(1, 1000));
    $http = quickbooksApi([
        'GET query?query=select * from Account startposition 1 maxresults 1000'    => quickbooksRows('Account', $page),
        'GET query?query=select * from Account startposition 1001 maxresults 1000' => quickbooksRows('Account', [['Id' => '1001', 'Name' => 'Last', 'AccountType' => 'Bank']]),
    ]);

    expect(quickbooksFetcher($http)->fetch(quickbooksCompany(), ReferenceKind::ACCOUNT))->toHaveCount(1001)
        ->and(quickbooksCalls($http))->toHaveCount(2);
});

test('tax codes carry the sum of their sales rates, and the US taxable and not-taxable codes are left out', function () {
    $http = quickbooksApi([
        'GET query?query=select * from TaxRate*' => quickbooksRows('TaxRate', [['Id' => '3', 'RateValue' => 6.25], ['Id' => '4', 'RateValue' => 2], ['Id' => '5']]),
        'GET query?query=select * from TaxCode*' => quickbooksRows('TaxCode', [
            ['Id' => 'TAX', 'Name' => 'TAX'],
            ['Id' => 'NON', 'Name' => 'NON'],
            ['Id' => '7', 'Name' => 'Oakland', 'Description' => 'County and city', 'Taxable' => true, 'SalesTaxRateList' => ['TaxRateDetail' => [['TaxRateRef' => ['value' => '3']], ['TaxRateRef' => ['value' => '4']]]]],
            ['Id' => '8', 'Name' => 'Exempt', 'Active' => false],
        ]),
    ]);

    $items = quickbooksFetcher($http)->fetch(quickbooksCompany(), ReferenceKind::TAX_RATE);

    expect(array_map(fn ($item) => [$item->externalId, $item->name, $item->type, $item->active, $item->attributes], $items))->toBe([
        ['7', 'Oakland', 'TaxCode', true, ['rate' => 8.25, 'description' => 'County and city', 'taxable' => true]],
        ['8', 'Exempt', 'TaxCode', false, ['rate' => 0.0]],
    ]);
});

test('currencies are the home currency, and the others only where multi-currency is on', function () {
    $single = quickbooksHttp();
    $multi  = quickbooksApi(['GET query?query=select * from CompanyCurrency*' => quickbooksRows('CompanyCurrency', [
        ['Code' => 'eur', 'Name' => 'Euro'],
        ['Code' => 'USD', 'Name' => 'US Dollar'],
        ['Code' => 'GBP', 'Name' => 'Pound', 'Active' => false],
        ['Name' => 'No code'],
    ])]);

    $home   = quickbooksFetcher($single)->fetch(quickbooksCompany(), ReferenceKind::CURRENCY);
    $others = quickbooksFetcher($multi)->fetch(quickbooksCompany(quickbooksMultiCurrency(true)), ReferenceKind::CURRENCY);

    expect(array_map(fn ($item) => [$item->externalId, $item->attributes], $home))->toBe([['USD', ['home' => true]]])
        ->and(array_map(fn ($item) => [$item->externalId, $item->name, $item->active], $others))->toBe([['USD', 'USD', true], ['EUR', 'Euro', true], ['GBP', 'Pound', false]]);
    $single->assertNothingSent();
});

test('the company is read fresh, which also refreshes the profile', function () {
    $http = quickbooksApi([
        'GET companyinfo/*' => quickbooksEntity('CompanyInfo', ['CompanyName' => 'Acme Freight LLC', 'Country' => 'US']),
        'GET preferences'   => quickbooksEntity('Preferences', ['TaxPrefs' => ['UsingSalesTax' => true, 'PartnerTaxEnabled' => true], 'CurrencyPrefs' => ['HomeCurrency' => ['value' => 'USD']]]),
    ]);
    $connection = quickbooksCompany(['country' => 'GB']);

    $items = quickbooksFetcher($http)->fetch($connection, ReferenceKind::ORGANISATION);

    expect($items)->toHaveCount(1)
        ->and($items[0]->externalId)->toBe(QUICKBOOKS_TEST_REALM)
        ->and($items[0]->name)->toBe('Acme Freight LLC')
        ->and($items[0]->attributes)->toBe(['country' => 'US', 'currency' => 'USD', 'tax_mode' => 'automated_sales_tax', 'custom_transaction_numbers' => false, 'multi_currency' => false])
        ->and($connection->fresh()->state('profile.country'))->toBe('US');
});

test('a kind QuickBooks has no list for is empty', function () {
    $http = quickbooksHttp();

    expect(quickbooksFetcher($http)->fetch(quickbooksCompany(), 'tracking_category'))->toBe([]);
    $http->assertNothingSent();
});
