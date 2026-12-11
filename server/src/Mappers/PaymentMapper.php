<?php

namespace Fleetbase\QuickBooks\Mappers;

use Fleetbase\Ledger\Accounting\AccountingMappings;
use Fleetbase\Ledger\Accounting\AccountingSyncException;
use Fleetbase\Ledger\Models\AccountingConnection;
use Fleetbase\Ledger\Models\Invoice;
use Fleetbase\Ledger\Models\Transaction;
use Fleetbase\QuickBooks\Support\Money;
use Fleetbase\QuickBooks\Support\QuickBooksDate;

/**
 * Turns a payment taken in Ledger into a QuickBooks payment applied to one invoice.
 */
class PaymentMapper
{
    /** The longest payment reference QuickBooks takes. */
    public const REFERENCE_LENGTH = 21;

    /**
     * The payment without its customer, which the pusher adds: QuickBooks wants the customer
     * the invoice is for there, and only the invoice in QuickBooks says who that is.
     *
     * @param string $invoiceId    the invoice's id in QuickBooks
     * @param bool   $withCurrency whether to name the currency (only a company with multi-currency takes one)
     *
     * @return array<string, mixed>
     */
    public function toQuickBooks(AccountingConnection $connection, Transaction $payment, Invoice $invoice, string $invoiceId, bool $withCurrency = false): array
    {
        $currency = $this->currency($connection, $payment, $invoice);
        $account  = AccountingMappings::for($connection)->paymentAccount((string) $payment->payment_method);

        // Without an account QuickBooks puts the money in Undeposited Funds, where it waits
        // for someone to deposit it by hand. The mapped account says where it really went.
        if ($account === null || empty($account->external_id)) {
            throw AccountingSyncException::fixMapping('Choose the QuickBooks account payments are received into, under Mapping.', 'unmapped_payment_account');
        }

        $amount  = Money::toDecimal((int) $payment->amount, $currency);
        $payload = [
            'TotalAmt'            => $amount,
            'TxnDate'             => QuickBooksDate::date($payment->settled_at ?? $payment->created_at) ?? date('Y-m-d'),
            'DepositToAccountRef' => ['value' => (string) $account->external_id],
            'PaymentRefNum'       => $this->reference($payment),
            'PrivateNote'         => $this->note($payment),
            'Line'                => [[
                'Amount'    => $amount,
                'LinkedTxn' => [['TxnId' => $invoiceId, 'TxnType' => 'Invoice']],
            ]],
        ];

        if ($withCurrency && $currency !== null) {
            $payload['CurrencyRef'] = ['value' => $currency];
        }

        return $payload;
    }

    /**
     * The reference shown on the payment in QuickBooks: the end of the payment's Fleetbase id,
     * which is the part that differs from one payment to the next.
     */
    public function reference(Transaction $payment): string
    {
        return mb_substr((string) ($payment->public_id ?: $payment->uuid), -self::REFERENCE_LENGTH);
    }

    /**
     * The memo on the payment. It holds the whole Fleetbase id, which is how a payment that an
     * earlier attempt already created is recognised.
     */
    public function note(Transaction $payment): string
    {
        return 'Fleetbase payment ' . ($payment->public_id ?: $payment->uuid);
    }

    /**
     * The currency the payment is sent in, which has to be the invoice's.
     */
    public function currency(AccountingConnection $connection, Transaction $payment, Invoice $invoice): ?string
    {
        $invoiceCurrency = strtoupper((string) ($invoice->currency ?: $connection->currency)) ?: null;
        $paymentCurrency = strtoupper((string) $payment->currency) ?: $invoiceCurrency;

        if ($paymentCurrency !== $invoiceCurrency) {
            throw AccountingSyncException::fixRecord("The payment is in {$paymentCurrency} and its invoice is in {$invoiceCurrency}. QuickBooks takes a payment in the invoice's currency, so record this one in QuickBooks by hand.", 'payment_currency_mismatch');
        }

        if (!Money::isSupported($invoiceCurrency)) {
            throw AccountingSyncException::giveUp("QuickBooks keeps amounts to two decimal places and {$invoiceCurrency} has three, so this payment cannot be sent without changing its amount. Enter it in QuickBooks by hand.", 'unsupported_currency');
        }

        return $invoiceCurrency;
    }
}
