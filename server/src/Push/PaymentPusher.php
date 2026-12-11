<?php

namespace Fleetbase\QuickBooks\Push;

use Fleetbase\Ledger\Accounting\AccountingSyncException;
use Fleetbase\Ledger\Accounting\DTO\PushResult;
use Fleetbase\Ledger\Models\AccountingConnection;
use Fleetbase\Ledger\Models\AccountingLink;
use Fleetbase\Ledger\Models\Invoice;
use Fleetbase\Ledger\Models\Transaction;
use Fleetbase\QuickBooks\Client\QuickBooksClient;
use Fleetbase\QuickBooks\Client\QuickBooksRequestException;
use Fleetbase\QuickBooks\Client\QuickBooksResponse;
use Fleetbase\QuickBooks\Mappers\PaymentMapper;
use Fleetbase\QuickBooks\Reference\ProfileReader;
use Fleetbase\QuickBooks\Support\DeepLinks;
use Fleetbase\QuickBooks\Support\Money;
use Fleetbase\QuickBooks\Support\QuickBooksDate;

/**
 * Records a payment taken in Ledger against its invoice in QuickBooks.
 */
class PaymentPusher
{
    /** How many payments already on the invoice are looked at for an earlier attempt. */
    public const EARLIER_ATTEMPTS = 10;

    public function __construct(
        protected QuickBooksClient $client,
        protected PaymentMapper $mapper,
        protected ProfileReader $profiles,
        protected DeepLinks $links,
    ) {
    }

    public function push(AccountingConnection $connection, Transaction $payment, Invoice $invoice, AccountingLink $invoiceLink): PushResult
    {
        if (empty($invoiceLink->external_id)) {
            throw AccountingSyncException::fixRecord("The payment's invoice is not in QuickBooks yet. Sync the invoice first, then retry.", 'invoice_not_linked');
        }

        $invoiceId = (string) $invoiceLink->external_id;

        // Built before anything is asked of QuickBooks, so a missing mapping costs no calls
        // beyond the profile, which is kept for a day.
        $payload  = $this->mapper->toQuickBooks($connection, $payment, $invoice, $invoiceId, $this->profiles->current($connection)->multiCurrency);
        $currency = $this->mapper->currency($connection, $payment, $invoice);

        $there = $this->findInvoice($connection, $invoiceId);

        if ($there === null || $this->isVoided($there)) {
            throw AccountingSyncException::giveUp('The invoice was voided or deleted in QuickBooks, so its payment was not sent.', 'invoice_voided_there');
        }

        // An earlier attempt may have created the payment without its answer arriving.
        $earlier = $this->earlierAttempt($connection, $there, (string) $payload['PrivateNote']);
        if ($earlier !== null) {
            return $this->result($earlier, null);
        }

        $due = Money::toMinor($there['Balance'] ?? 0, $currency);
        if ((int) $payment->amount > $due) {
            throw AccountingSyncException::giveUp('Already paid in QuickBooks: ' . Money::format($due, $currency) . ' is still owed on the invoice there and this payment is ' . Money::format((int) $payment->amount, $currency) . ', so it was not sent.', 'already_paid');
        }

        $customerId = (string) data_get($there, 'CustomerRef.value', '');
        if ($customerId === '') {
            throw new \RuntimeException('QuickBooks returned the invoice without its customer.');
        }

        $response = $this->client->post($connection, 'payment', array_merge(['CustomerRef' => ['value' => $customerId]], $payload));
        $saved    = $response->entity('Payment');

        if (empty($saved['Id'])) {
            throw new \RuntimeException('QuickBooks answered without the payment it saved.');
        }

        return $this->result($saved, $response);
    }

    /**
     * @return array<string, mixed>|null null when QuickBooks no longer knows the invoice
     */
    protected function findInvoice(AccountingConnection $connection, string $invoiceId): ?array
    {
        try {
            return $this->client->get($connection, 'invoice/' . rawurlencode($invoiceId))->entity('Invoice');
        } catch (QuickBooksRequestException $e) {
            if ($e->status === 404 || $e->hasFaultCode('610')) {
                return null;
            }

            throw $e;
        }
    }

    /**
     * The payment on this invoice that carries this payment's memo, if there is one. The
     * invoice lists what is applied to it; each payment among those is read and compared.
     *
     * @param array<string, mixed> $invoice the invoice as QuickBooks has it
     *
     * @return array<string, mixed>|null
     */
    protected function earlierAttempt(AccountingConnection $connection, array $invoice, string $note): ?array
    {
        $linked = array_filter((array) ($invoice['LinkedTxn'] ?? []), fn ($txn) => is_array($txn) && ($txn['TxnType'] ?? null) === 'Payment' && !empty($txn['TxnId']));

        foreach (array_slice(array_values($linked), 0, self::EARLIER_ATTEMPTS) as $txn) {
            try {
                $payment = $this->client->get($connection, 'payment/' . rawurlencode((string) $txn['TxnId']))->entity('Payment');
            } catch (QuickBooksRequestException $e) {
                if ($e->status === 404 || $e->hasFaultCode('610')) {
                    continue;
                }

                throw $e;
            }

            if (!empty($payment['Id']) && trim((string) ($payment['PrivateNote'] ?? '')) === $note) {
                return $payment;
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $invoice the invoice as QuickBooks has it
     */
    protected function isVoided(array $invoice): bool
    {
        return abs((float) ($invoice['TotalAmt'] ?? 0)) < 0.005 && stripos((string) ($invoice['PrivateNote'] ?? ''), 'Voided') !== false;
    }

    /**
     * @param array<string, mixed> $payment the payment as QuickBooks has it
     */
    protected function result(array $payment, ?QuickBooksResponse $response): PushResult
    {
        $id = (string) $payment['Id'];

        return new PushResult(
            externalId: $id,
            externalType: 'Payment',
            externalNumber: isset($payment['PaymentRefNum']) ? (string) $payment['PaymentRefNum'] : null,
            externalUrl: $this->links->payment($id),
            externalUpdatedAt: QuickBooksDate::parse(data_get($payment, 'MetaData.LastUpdatedTime')),
            providerStatus: $response?->status,
            correlationId: $response?->transactionId,
        );
    }
}
