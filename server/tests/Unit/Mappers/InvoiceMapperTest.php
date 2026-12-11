<?php

use Fleetbase\Ledger\Accounting\DTO\SyncError;
use Fleetbase\Ledger\Accounting\MappingKind;
use Fleetbase\QuickBooks\Mappers\InvoiceMapper;
use Fleetbase\QuickBooks\Support\CompanyProfile;

beforeEach(function () {
    quickbooksDatabase();
    $this->mapper = new InvoiceMapper();
});

/** The profile a connection carries, as the pushers hand it to the mapper. */
function quickbooksProfileOf(Fleetbase\Ledger\Models\AccountingConnection $connection): CompanyProfile
{
    return CompanyProfile::fromArray((array) $connection->state('profile'));
}

function quickbooksMapped(InvoiceMapper $mapper, Fleetbase\Ledger\Models\AccountingConnection $connection, ?Fleetbase\Ledger\Models\Invoice $invoice = null, ?Fleetbase\Ledger\Models\AccountingLink $link = null): array
{
    return $mapper->toQuickBooks($connection, $invoice ?? quickbooksInvoice(), '58', 'item-9', quickbooksProfileOf($connection), $link);
}

test('a US company with automated sales tax gets taxable lines and Ledger\'s tax total', function () {
    $connection = quickbooksCompany(quickbooksUsAutomatedTax());

    expect(quickbooksMapped($this->mapper, $connection))->toBe([
        'CustomerRef' => ['value' => '58'],
        'TxnDate'     => '2026-12-01',
        'Line'        => [[
            'DetailType'          => 'SalesItemLineDetail',
            'Amount'              => 100.0,
            'Description'         => 'Delivery',
            'SalesItemLineDetail' => [
                'ItemRef'    => ['value' => 'item-9'],
                'Qty'        => 2.0,
                'UnitPrice'  => 50.0,
                'TaxCodeRef' => ['value' => 'TAX'],
            ],
        ]],
        'PrivateNote'  => 'Fleetbase invoice INV-0001 (invoice_abc123) https://console.example.test/ledger/billing/invoices/invoice_abc123',
        'DueDate'      => '2026-12-31',
        'TxnTaxDetail' => ['TotalTax' => 10.0],
    ]);
});

test('an untaxed line in the US is marked not taxable, and the tax total is what the lines carry', function () {
    $connection = quickbooksCompany(quickbooksUsAutomatedTax());
    $invoice    = quickbooksInvoice([], [
        ['uuid' => 'a', 'description' => 'Freight', 'quantity' => 1, 'unit_price' => 10000, 'amount' => 10000, 'tax_rate' => 8.25, 'tax_amount' => 825],
        ['uuid' => 'b', 'description' => 'Fuel surcharge', 'quantity' => 1, 'unit_price' => 1500, 'amount' => 1500, 'tax_rate' => 0, 'tax_amount' => 0],
    ]);

    $payload = quickbooksMapped($this->mapper, $connection, $invoice);

    expect(array_column(array_column($payload['Line'], 'SalesItemLineDetail'), 'TaxCodeRef'))->toBe([['value' => 'TAX'], ['value' => 'NON']])
        ->and($payload['TxnTaxDetail'])->toBe(['TotalTax' => 8.25]);
});

test('a US company with manual sales tax also names the rate mapped for the invoice\'s tax', function () {
    $connection = quickbooksCompany(quickbooksUsManualTax());
    quickbooksDefaultMappings($connection);

    expect(quickbooksMapped($this->mapper, $connection)['TxnTaxDetail'])->toBe(['TotalTax' => 10.0, 'TxnTaxCodeRef' => ['value' => 'tax-ten']]);
});

test('a US invoice with manual sales tax and no tax names no rate', function () {
    $connection = quickbooksCompany(quickbooksUsManualTax());
    $invoice    = quickbooksInvoice([], [['uuid' => 'a', 'description' => 'Freight', 'quantity' => 1, 'unit_price' => 5000, 'amount' => 5000, 'tax_rate' => 0, 'tax_amount' => 0]]);

    expect(quickbooksMapped($this->mapper, $connection, $invoice)['TxnTaxDetail'])->toBe(['TotalTax' => 0.0]);
});

test('a US invoice with manual sales tax and two rates is refused, because QuickBooks takes one', function () {
    $connection = quickbooksCompany(quickbooksUsManualTax());
    quickbooksDefaultMappings($connection);
    $invoice = quickbooksInvoice([], [
        ['uuid' => 'a', 'description' => 'Freight', 'quantity' => 1, 'unit_price' => 10000, 'amount' => 10000, 'tax_rate' => 10, 'tax_amount' => 1000],
        ['uuid' => 'b', 'description' => 'Storage', 'quantity' => 1, 'unit_price' => 10000, 'amount' => 10000, 'tax_rate' => 5, 'tax_amount' => 500],
    ]);

    $error = quickbooksSyncError(fn () => quickbooksMapped($this->mapper, $connection, $invoice));

    expect($error->class)->toBe(SyncError::FIX_RECORD)
        ->and($error->code)->toBe('several_tax_rates')
        ->and($error->message)->toContain('10% and 5%');
});

test('a US invoice with manual sales tax and an unmapped rate asks for the mapping', function () {
    $connection = quickbooksCompany(quickbooksUsManualTax());

    $error = quickbooksSyncError(fn () => quickbooksMapped($this->mapper, $connection));

    expect($error->class)->toBe(SyncError::FIX_MAPPING)->and($error->message)->toContain('10%');
});

test('outside the US each line names its mapped tax code and QuickBooks calculates the tax', function () {
    $connection = quickbooksCompany(quickbooksNonUsTax('GB', 'GBP'));
    quickbooksDefaultMappings($connection);
    $invoice = quickbooksInvoice(['currency' => 'GBP'], [
        ['uuid' => 'a', 'description' => 'Freight', 'quantity' => 1, 'unit_price' => 10000, 'amount' => 10000, 'tax_rate' => 10, 'tax_amount' => 1000],
        ['uuid' => 'b', 'description' => 'Export', 'quantity' => 1, 'unit_price' => 5000, 'amount' => 5000, 'tax_rate' => 0, 'tax_amount' => 0],
    ]);

    $payload = quickbooksMapped($this->mapper, $connection, $invoice);

    expect(array_column(array_column($payload['Line'], 'SalesItemLineDetail'), 'TaxCodeRef'))->toBe([['value' => 'tax-ten'], ['value' => 'tax-zero']])
        ->and($payload['GlobalTaxCalculation'])->toBe('TaxExcluded')
        ->and($payload)->not->toHaveKey('TxnTaxDetail');
});

test('outside the US a rate without a tax code asks for the mapping, 0% included', function () {
    $connection = quickbooksCompany(quickbooksNonUsTax());
    quickbooksMap($connection, MappingKind::TAX_RATE, '10', 'tax-ten');
    $invoice = quickbooksInvoice(['currency' => 'GBP'], [['uuid' => 'a', 'description' => 'Export', 'quantity' => 1, 'unit_price' => 5000, 'amount' => 5000, 'tax_rate' => 0, 'tax_amount' => 0]]);

    $error = quickbooksSyncError(fn () => quickbooksMapped($this->mapper, $connection, $invoice));

    expect($error->class)->toBe(SyncError::FIX_MAPPING)->and($error->message)->toContain('0%');
});

test('without sales tax an untaxed invoice goes over, and one with tax is refused', function () {
    $us    = quickbooksCompany(quickbooksNoSalesTax());
    $other = quickbooksCompany(quickbooksNoSalesTax('AU', 'AUD'));
    $plain = fn (string $currency) => quickbooksInvoice(['currency' => $currency], [['uuid' => 'a', 'description' => 'Freight', 'quantity' => 1, 'unit_price' => 5000, 'amount' => 5000, 'tax_rate' => 0, 'tax_amount' => 0]]);

    $usPayload    = quickbooksMapped($this->mapper, $us, $plain('USD'));
    $otherPayload = quickbooksMapped($this->mapper, $other, $plain('AUD'));
    $error        = quickbooksSyncError(fn () => quickbooksMapped($this->mapper, $us));

    expect($usPayload['Line'][0]['SalesItemLineDetail']['TaxCodeRef'])->toBe(['value' => 'NON'])
        ->and($usPayload)->not->toHaveKey('TxnTaxDetail')
        ->and($otherPayload['GlobalTaxCalculation'])->toBe('NotApplicable')
        ->and($otherPayload['Line'][0]['SalesItemLineDetail'])->not->toHaveKey('TaxCodeRef')
        ->and($error->class)->toBe(SyncError::FIX_RECORD)
        ->and($error->code)->toBe('sales_tax_off');
});

test('Ledger\'s number is sent only where the company takes custom numbers', function () {
    $own    = quickbooksCompany(quickbooksCustomNumbers(true));
    $theirs = quickbooksCompany(quickbooksCustomNumbers(false));

    expect(quickbooksMapped($this->mapper, $own)['DocNumber'])->toBe('INV-0001')
        ->and(quickbooksMapped($this->mapper, $theirs))->not->toHaveKey('DocNumber');
});

test('a number QuickBooks cannot hold, or no number, is refused', function () {
    $connection = quickbooksCompany(quickbooksCustomNumbers(true));

    $long  = quickbooksSyncError(fn () => quickbooksMapped($this->mapper, $connection, quickbooksInvoice(['number' => 'INV-2026-12-0000000001'])));
    $none  = quickbooksSyncError(fn () => quickbooksMapped($this->mapper, $connection, quickbooksInvoice(['number' => ' '])));
    $fits  = quickbooksMapped($this->mapper, $connection, quickbooksInvoice(['number' => str_repeat('9', 21)]));

    expect($long->code)->toBe('number_too_long')
        ->and($long->message)->toContain('21 characters')
        ->and($none->code)->toBe('invoice_without_number')
        ->and($fits['DocNumber'])->toBe(str_repeat('9', 21));
});

test('the currency is named only where the company has multi-currency', function () {
    $multi  = quickbooksCompany(quickbooksMultiCurrency(true));
    $single = quickbooksCompany(quickbooksMultiCurrency(false));

    expect(quickbooksMapped($this->mapper, $multi)['CurrencyRef'])->toBe(['value' => 'USD'])
        ->and(quickbooksMapped($this->mapper, $multi, quickbooksInvoice(['currency' => 'eur']))['CurrencyRef'])->toBe(['value' => 'EUR'])
        ->and(quickbooksMapped($this->mapper, $single))->not->toHaveKey('CurrencyRef');
});

test('a foreign currency without multi-currency, or one with three decimals, is refused', function () {
    $single = quickbooksCompany(quickbooksMultiCurrency(false));
    $multi  = quickbooksCompany(quickbooksMultiCurrency(true));

    $foreign = quickbooksSyncError(fn () => quickbooksMapped($this->mapper, $single, quickbooksInvoice(['currency' => 'EUR'])));
    $dinar   = quickbooksSyncError(fn () => quickbooksMapped($this->mapper, $multi, quickbooksInvoice(['currency' => 'KWD'])));

    expect($foreign->class)->toBe(SyncError::FIX_RECORD)
        ->and($foreign->code)->toBe('multi_currency_off')
        ->and($foreign->message)->toContain('EUR')->toContain('USD')
        ->and($dinar->class)->toBe(SyncError::GIVE_UP)
        ->and($dinar->code)->toBe('unsupported_currency');
});

test('an invoice without a currency of its own takes the connection\'s, then the company\'s', function () {
    $fromConnection = quickbooksCompany(quickbooksMultiCurrency(true), [], ['currency' => 'CAD']);
    $fromProfile    = quickbooksCompany(quickbooksMultiCurrency(true), [], ['currency' => null]);
    $invoice        = quickbooksInvoice(['currency' => null]);

    expect($this->mapper->currency($fromConnection, $invoice, quickbooksProfileOf($fromConnection)))->toBe('CAD')
        ->and($this->mapper->currency($fromProfile, $invoice, quickbooksProfileOf($fromProfile)))->toBe('USD');
});

test('a line whose amount is not its quantity times its price goes over as one unit of that amount', function () {
    $connection = quickbooksCompany();
    $invoice    = quickbooksInvoice([], [['uuid' => 'a', 'description' => 'Day rate', 'quantity' => 3, 'unit_price' => 3333, 'amount' => 10000, 'tax_rate' => 0, 'tax_amount' => 0]]);

    $line = quickbooksMapped($this->mapper, $connection, $invoice)['Line'][0];

    expect($line['Amount'])->toBe(100.0)
        ->and($line['SalesItemLineDetail']['Qty'])->toBe(1.0)
        ->and($line['SalesItemLineDetail']['UnitPrice'])->toBe(100.0);
});

test('a line without a description is named by its position', function () {
    $connection = quickbooksCompany();
    $invoice    = quickbooksInvoice([], [['uuid' => 'a', 'description' => '  ', 'quantity' => 1, 'unit_price' => 100, 'amount' => 100, 'tax_rate' => 0, 'tax_amount' => 0]]);

    expect(quickbooksMapped($this->mapper, $connection, $invoice)['Line'][0]['Description'])->toBe('Line 1');
});

test('an invoice without lines is refused', function () {
    $error = quickbooksSyncError(fn () => quickbooksMapped($this->mapper, quickbooksCompany(), quickbooksInvoice([], [])));

    expect($error->class)->toBe(SyncError::FIX_RECORD)->and($error->code)->toBe('invoice_without_lines');
});

test('an update sends back the ids QuickBooks gave the lines, so they are edited in place', function () {
    $connection = quickbooksCompany();
    $invoice    = quickbooksInvoice([], [
        ['uuid' => 'a', 'description' => 'Freight', 'quantity' => 1, 'unit_price' => 100, 'amount' => 100, 'tax_rate' => 0, 'tax_amount' => 0],
        ['uuid' => 'b', 'description' => 'New line', 'quantity' => 1, 'unit_price' => 100, 'amount' => 100, 'tax_rate' => 0, 'tax_amount' => 0],
    ]);
    $link = quickbooksLink(['data' => ['line_ids' => ['a' => '1']]]);

    $lines = quickbooksMapped($this->mapper, $connection, $invoice, $link)['Line'];

    expect($lines[0]['Id'])->toBe('1')->and($lines[1])->not->toHaveKey('Id');
});

test('the ids of the lines QuickBooks returned are matched to Ledger\'s lines in order, past its subtotal line', function () {
    $invoice = quickbooksInvoice([], [
        ['uuid' => 'a', 'description' => 'One', 'quantity' => 1, 'unit_price' => 100, 'amount' => 100, 'tax_rate' => 0, 'tax_amount' => 0],
        ['uuid' => 'b', 'description' => 'Two', 'quantity' => 1, 'unit_price' => 100, 'amount' => 100, 'tax_rate' => 0, 'tax_amount' => 0],
        ['uuid' => '', 'description' => 'Three', 'quantity' => 1, 'unit_price' => 100, 'amount' => 100, 'tax_rate' => 0, 'tax_amount' => 0],
    ]);

    $ids = $this->mapper->lineIds($invoice, ['Line' => [
        ['Id' => '1', 'DetailType' => 'SalesItemLineDetail'],
        ['DetailType' => 'SubTotalLineDetail'],
        ['Id' => 2, 'DetailType' => 'SalesItemLineDetail'],
        ['Id' => '3', 'DetailType' => 'SalesItemLineDetail'],
    ]]);

    expect($ids)->toBe(['a' => '1', 'b' => '2'])
        ->and($this->mapper->lineIds($invoice, []))->toBe([]);
});

test('the memo names the invoice, with a link only when the console\'s address is known', function () {
    config()->set('fleetbase.console.host', null);

    expect($this->mapper->note(quickbooksInvoice()))->toBe('Fleetbase invoice INV-0001 (invoice_abc123)')
        ->and($this->mapper->url(quickbooksInvoice()))->toBeNull()
        ->and($this->mapper->marker(quickbooksInvoice()))->toBe('(invoice_abc123)')
        ->and($this->mapper->marker(quickbooksInvoice(['public_id' => null])))->toBe('(invoice-1)');
});
