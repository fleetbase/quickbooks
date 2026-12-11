<?php

namespace Fleetbase\QuickBooks\Mappers;

use Fleetbase\Ledger\Accounting\AccountingMappings;
use Fleetbase\Ledger\Accounting\AccountingSyncException;
use Fleetbase\Ledger\Models\AccountingConnection;
use Fleetbase\Ledger\Models\AccountingLink;
use Fleetbase\Ledger\Models\Invoice;
use Fleetbase\QuickBooks\Support\CompanyProfile;
use Fleetbase\QuickBooks\Support\Money;
use Fleetbase\QuickBooks\Support\QuickBooksDate;
use Fleetbase\Support\Utils;

/**
 * Turns a Ledger invoice into a QuickBooks invoice.
 *
 * How tax is written depends on the company (see `CompanyProfile::taxMode()`):
 *
 *   - a US company with automated sales tax: each line says only whether it is taxable, and
 *     the invoice carries Ledger's tax total, which replaces what QuickBooks would calculate;
 *   - a US company with manual sales tax: the same, and the invoice names the tax code mapped
 *     for its tax rate (QuickBooks takes one tax code for a whole US invoice);
 *   - a company outside the US: each line names the tax code mapped for its rate, and
 *     QuickBooks calculates the tax on amounts sent without tax;
 *   - a company without sales tax: no tax is sent, and an invoice that has tax is refused.
 */
class InvoiceMapper
{
    /** The longest invoice number QuickBooks takes. */
    public const NUMBER_LENGTH = 21;

    /** The two codes a US invoice line can carry. */
    public const US_TAXABLE     = 'TAX';
    public const US_NOT_TAXABLE = 'NON';

    /**
     * @param string              $customerId the customer's id in QuickBooks
     * @param string              $itemId     the item every line names (see `Push\ServiceItem`)
     * @param AccountingLink|null $link       the invoice's link, when it is already in QuickBooks
     *
     * @return array<string, mixed>
     */
    public function toQuickBooks(AccountingConnection $connection, Invoice $invoice, string $customerId, string $itemId, CompanyProfile $profile, ?AccountingLink $link = null): array
    {
        $currency = $this->currency($connection, $invoice, $profile);
        $taxMode  = $profile->taxMode();

        $payload = [
            'CustomerRef' => ['value' => $customerId],
            'TxnDate'     => QuickBooksDate::date($invoice->date ?? $invoice->created_at) ?? date('Y-m-d'),
            'Line'        => $this->lines($connection, $invoice, $itemId, $profile, $currency, (array) $link?->stored('line_ids', [])),
            'PrivateNote' => $this->note($invoice),
        ];

        if (($dueDate = QuickBooksDate::date($invoice->due_date)) !== null) {
            $payload['DueDate'] = $dueDate;
        }

        // QuickBooks numbers invoices itself unless the company turned on custom transaction
        // numbers. Where it does, a number sent here would be ignored or refused, so it is
        // left out and Ledger's number stays in the memo.
        if ($profile->customTransactionNumbers) {
            $payload['DocNumber'] = $this->number($invoice);
        }

        // A company without multi-currency does not take a currency at all.
        if ($profile->multiCurrency && $currency !== null) {
            $payload['CurrencyRef'] = ['value' => $currency];
        }

        $tax = $this->taxTotal($invoice);

        if ($taxMode === CompanyProfile::NO_SALES_TAX) {
            if ($tax > 0) {
                throw AccountingSyncException::fixRecord('The invoice has tax, and sales tax is not set up in this QuickBooks company. Set up sales tax in QuickBooks, refresh the lists under Mapping, then retry.', 'sales_tax_off');
            }

            if (!$profile->isUs()) {
                $payload['GlobalTaxCalculation'] = 'NotApplicable';
            }
        } elseif ($profile->isUs()) {
            $payload['TxnTaxDetail'] = ['TotalTax' => Money::toDecimal($tax, $currency)];

            if ($taxMode === CompanyProfile::TAX_CODES && $tax > 0) {
                $payload['TxnTaxDetail']['TxnTaxCodeRef'] = ['value' => $this->usTaxCode($connection, $invoice)];
            }
        } else {
            // Ledger's amounts are before tax.
            $payload['GlobalTaxCalculation'] = 'TaxExcluded';
        }

        return $payload;
    }

    /**
     * The invoice number as QuickBooks takes it.
     */
    public function number(Invoice $invoice): string
    {
        $number = trim((string) $invoice->number);

        if ($number === '') {
            throw AccountingSyncException::fixRecord('The invoice has no number. Give it one, then retry.', 'invoice_without_number');
        }

        if (mb_strlen($number) > self::NUMBER_LENGTH) {
            throw AccountingSyncException::fixRecord("The invoice number {$number} is longer than the " . self::NUMBER_LENGTH . ' characters QuickBooks takes. Shorten it, or turn off Custom transaction numbers in QuickBooks so it numbers the invoice itself, then retry.', 'number_too_long');
        }

        return $number;
    }

    /**
     * The memo only the accountant sees. It names the invoice in Fleetbase, which is also how an
     * invoice that an earlier attempt already created is recognised.
     */
    public function note(Invoice $invoice): string
    {
        $note = 'Fleetbase invoice ' . trim((string) $invoice->number . ' (' . ($invoice->public_id ?: $invoice->uuid) . ')');

        if (($url = $this->url($invoice)) !== null) {
            $note .= ' ' . $url;
        }

        return mb_substr($note, 0, 4000);
    }

    /**
     * What marks an invoice in QuickBooks as this Ledger invoice: its Fleetbase id, as the memo holds it.
     */
    public function marker(Invoice $invoice): string
    {
        return '(' . ($invoice->public_id ?: $invoice->uuid) . ')';
    }

    /**
     * The invoice's page in the Fleetbase console, when the console's address is known.
     */
    public function url(Invoice $invoice): ?string
    {
        if (empty($invoice->public_id) || empty(config('fleetbase.console.host'))) {
            return null;
        }

        return Utils::consoleUrl('ledger/billing/invoices/' . $invoice->public_id);
    }

    /**
     * Which line in QuickBooks belongs to which Ledger line, to send back on the next update so
     * QuickBooks edits the lines instead of replacing them. QuickBooks returns the lines in the
     * order they were sent, followed by a subtotal line of its own.
     *
     * @param array<string, mixed> $quickbooksInvoice the invoice as QuickBooks returned it
     *
     * @return array<string, string> Ledger line uuid => QuickBooks line id
     */
    public function lineIds(Invoice $invoice, array $quickbooksInvoice): array
    {
        $returned = array_values(array_filter(
            (array) ($quickbooksInvoice['Line'] ?? []),
            fn ($line) => is_array($line) && ($line['DetailType'] ?? null) === 'SalesItemLineDetail'
        ));
        $ids = [];

        foreach ($invoice->items->values() as $index => $item) {
            $lineId = $returned[$index]['Id'] ?? null;

            if ((is_string($lineId) || is_int($lineId)) && (string) $lineId !== '' && !empty($item->uuid)) {
                $ids[(string) $item->uuid] = (string) $lineId;
            }
        }

        return $ids;
    }

    /**
     * The invoice's tax, in minor units: what its lines add up to.
     */
    public function taxTotal(Invoice $invoice): int
    {
        return (int) $invoice->items->sum(fn ($item) => (int) $item->tax_amount);
    }

    /**
     * The currency the invoice goes over in, after checking QuickBooks can take it.
     */
    public function currency(AccountingConnection $connection, Invoice $invoice, CompanyProfile $profile): ?string
    {
        $currency = strtoupper((string) ($invoice->currency ?: $connection->currency ?: $profile->homeCurrency)) ?: null;

        if (!Money::isSupported($currency)) {
            throw AccountingSyncException::giveUp("QuickBooks keeps amounts to two decimal places and {$currency} has three, so this invoice cannot be sent without changing its amounts. Enter it in QuickBooks by hand.", 'unsupported_currency');
        }

        if ($currency !== null && $profile->homeCurrency !== null && $currency !== $profile->homeCurrency && !$profile->multiCurrency) {
            throw AccountingSyncException::fixRecord("The invoice is in {$currency} and this QuickBooks company only works in {$profile->homeCurrency}. Turn on multi-currency in QuickBooks (it cannot be turned off again), refresh the lists under Mapping, then retry.", 'multi_currency_off');
        }

        return $currency;
    }

    /**
     * @param array<string, string> $lineIds Ledger line uuid => QuickBooks line id, from the last push
     *
     * @return array<int, array<string, mixed>>
     */
    protected function lines(AccountingConnection $connection, Invoice $invoice, string $itemId, CompanyProfile $profile, ?string $currency, array $lineIds): array
    {
        if ($invoice->items->isEmpty()) {
            throw AccountingSyncException::fixRecord('The invoice has no lines, and QuickBooks needs at least one. Add a line, then retry.', 'invoice_without_lines');
        }

        $taxMode  = $profile->taxMode();
        $mappings = AccountingMappings::for($connection);
        $lines    = [];

        foreach ($invoice->items->values() as $index => $item) {
            $quantity = (float) ($item->quantity ?? 1);
            $unit     = (int) $item->unit_price;
            $amount   = (int) $item->amount;

            // QuickBooks checks that a line's amount is its quantity times its price. A line
            // where that does not hold (a rate entered as one amount) goes over as one unit.
            if ((int) round($quantity * $unit) !== $amount) {
                $quantity = 1.0;
                $unit     = $amount;
            }

            $detail = [
                'ItemRef'   => ['value' => $itemId],
                'Qty'       => $quantity,
                'UnitPrice' => Money::toDecimal($unit, $currency),
            ];

            $taxed = (int) $item->tax_amount > 0 || (float) $item->tax_rate > 0;

            if ($profile->isUs()) {
                $detail['TaxCodeRef'] = ['value' => $taxed && $taxMode !== CompanyProfile::NO_SALES_TAX ? self::US_TAXABLE : self::US_NOT_TAXABLE];
            } elseif ($taxMode === CompanyProfile::TAX_CODES) {
                $taxCode = $mappings->taxRate((float) $item->tax_rate)?->external_id;

                // Outside the US every line names a tax code, even for "no tax".
                if (empty($taxCode)) {
                    throw AccountingSyncException::fixMapping('Match tax ' . AccountingMappings::taxKey((float) $item->tax_rate) . '% to a QuickBooks tax code under Mapping.', 'unmapped_tax_rate');
                }

                $detail['TaxCodeRef'] = ['value' => (string) $taxCode];
            }

            $line = [
                'DetailType'          => 'SalesItemLineDetail',
                'Amount'              => Money::toDecimal($amount, $currency),
                'Description'         => mb_substr(trim((string) $item->description), 0, 4000) ?: 'Line ' . ($index + 1),
                'SalesItemLineDetail' => $detail,
            ];

            // With its id a line is updated in place; without, QuickBooks adds it as new.
            if (!empty($item->uuid) && !empty($lineIds[$item->uuid])) {
                $line['Id'] = (string) $lineIds[$item->uuid];
            }

            $lines[] = $line;
        }

        return $lines;
    }

    /**
     * The tax code a US invoice with manual sales tax names. QuickBooks takes one for the whole
     * invoice, so the taxed lines must share one rate.
     */
    protected function usTaxCode(AccountingConnection $connection, Invoice $invoice): string
    {
        $rates = $invoice->items
            ->filter(fn ($item) => (float) $item->tax_rate > 0)
            ->map(fn ($item) => AccountingMappings::taxKey((float) $item->tax_rate))
            ->unique()
            ->values();

        if ($rates->count() > 1) {
            throw AccountingSyncException::fixRecord('The invoice has lines taxed at ' . $rates->implode('% and ') . '%, and a US QuickBooks company takes one sales tax rate per invoice. Split the invoice by tax rate, or enter it in QuickBooks by hand.', 'several_tax_rates');
        }

        $taxCode = $rates->isEmpty() ? null : AccountingMappings::for($connection)->taxRate((float) $rates->first())?->external_id;

        if (empty($taxCode)) {
            throw AccountingSyncException::fixMapping('Match tax ' . ($rates->first() ?? '0') . '% to a QuickBooks sales tax rate under Mapping.', 'unmapped_tax_rate');
        }

        return (string) $taxCode;
    }
}
