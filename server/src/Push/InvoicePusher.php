<?php

namespace Fleetbase\QuickBooks\Push;

use Fleetbase\Ledger\Accounting\AccountingMappings;
use Fleetbase\Ledger\Accounting\AccountingSyncException;
use Fleetbase\Ledger\Accounting\DTO\PushResult;
use Fleetbase\Ledger\Accounting\DTO\SyncError;
use Fleetbase\Ledger\Models\AccountingConnection;
use Fleetbase\Ledger\Models\AccountingLink;
use Fleetbase\Ledger\Models\Invoice;
use Fleetbase\QuickBooks\Client\QuickBooksClient;
use Fleetbase\QuickBooks\Client\QuickBooksRequestException;
use Fleetbase\QuickBooks\Client\QuickBooksResponse;
use Fleetbase\QuickBooks\Mappers\InvoiceMapper;
use Fleetbase\QuickBooks\Reference\ProfileReader;
use Fleetbase\QuickBooks\Support\DeepLinks;
use Fleetbase\QuickBooks\Support\Money;
use Fleetbase\QuickBooks\Support\QuickBooksDate;

/**
 * Creates, updates and voids a Ledger invoice in QuickBooks.
 */
class InvoicePusher
{
    public function __construct(
        protected QuickBooksClient $client,
        protected InvoiceMapper $mapper,
        protected ServiceItem $items,
        protected ProfileReader $profiles,
        protected DeepLinks $links,
    ) {
    }

    /**
     * Create the invoice in QuickBooks, or update it when the link says it is already there.
     *
     * @param AccountingLink      $contact the customer's link to its QuickBooks customer
     * @param AccountingLink|null $link    the invoice's own link, when it was sent before
     */
    public function push(AccountingConnection $connection, Invoice $invoice, AccountingLink $contact, ?AccountingLink $link = null): PushResult
    {
        if (empty($contact->external_id)) {
            throw AccountingSyncException::fixRecord("The invoice's customer is not linked to a QuickBooks customer yet. Sort out the customer in the sync log, then retry.", 'customer_not_linked');
        }

        $profile  = $this->profiles->current($connection);
        $existing = $link !== null && $link->existsThere() ? $link : null;

        // QuickBooks fixes a customer's currency when it is created, and only invoices the
        // customer in it.
        $currency         = $this->mapper->currency($connection, $invoice, $profile);
        $customerCurrency = strtoupper((string) $contact->stored('currency', ''));
        if ($customerCurrency !== '' && $currency !== null && $customerCurrency !== $currency) {
            throw AccountingSyncException::fixRecord("The invoice is in {$currency} and its customer is a {$customerCurrency} customer in QuickBooks, which only invoices a customer in its own currency. Create a {$currency} customer in QuickBooks under another name and invoice that one by hand, or change the invoice's currency.", 'customer_currency_mismatch');
        }

        $salesAccount = AccountingMappings::for($connection)->salesAccount();
        if ($salesAccount === null) {
            throw AccountingSyncException::fixMapping('Choose a QuickBooks income account as the sales account under Mapping.', 'unmapped_sales_account');
        }

        $itemId  = $this->items->idFor($connection, $salesAccount);
        $payload = $this->mapper->toQuickBooks($connection, $invoice, (string) $contact->external_id, $itemId, $profile, $existing);

        try {
            return $existing === null
                ? $this->create($connection, $invoice, $payload)
                : $this->update($connection, $invoice, $existing, $payload);
        } catch (QuickBooksRequestException $e) {
            // QuickBooks says something the invoice refers to does not exist, without a
            // dependable way to tell what. The item is the one reference the user never
            // chose, so it is looked at: when it is gone or inactive it is forgotten, and the
            // next attempt finds or creates one.
            if ($e->hasFaultCode('2500', '610') && !$this->items->isUsable($connection)) {
                $this->items->forget($connection);

                throw new AccountingSyncException(new SyncError(SyncError::RETRY, 'The product or service used on invoice lines was deleted or made inactive in QuickBooks. Ledger will set it up again and retry by itself.', 'item_missing', null, $e->status, $e->body, $e->transactionId), $e);
            }

            throw $e;
        }
    }

    /**
     * Void the invoice in QuickBooks. An invoice with a payment is left for a person: voiding it
     * would also undo the payment's link to it.
     */
    public function void(AccountingConnection $connection, Invoice $invoice, AccountingLink $link): PushResult
    {
        if (empty($link->external_id)) {
            return PushResult::skipped('The invoice was never sent to QuickBooks, so there is nothing to void there.');
        }

        $current = $this->find($connection, (string) $link->external_id);

        if ($current === null || $this->isVoided($current)) {
            return $this->result($invoice, $current ?? ['Id' => $link->external_id, 'DocNumber' => $link->external_number], null, PushResult::VOIDED);
        }

        if ($this->hasPayments($current)) {
            return $this->result($invoice, $current, null, PushResult::NEEDS_ATTENTION, 'The invoice has a payment or credit applied in QuickBooks, so it was not voided there. Remove the payment in QuickBooks and retry, or raise a credit memo there.');
        }

        $response = $this->client->post($connection, 'invoice', [
            'Id'        => (string) $current['Id'],
            'SyncToken' => (string) ($current['SyncToken'] ?? '0'),
        ], ['operation' => 'void']);

        return $this->result($invoice, $this->saved($response), $response, PushResult::VOIDED);
    }

    /**
     * @param array<string, mixed> $payload
     */
    protected function create(AccountingConnection $connection, Invoice $invoice, array $payload): PushResult
    {
        try {
            $response = $this->client->post($connection, 'invoice', $payload);
        } catch (QuickBooksRequestException $e) {
            $earlier = $this->earlierAttempt($connection, $invoice, $payload, $e);

            if ($earlier === null) {
                throw $e;
            }

            return $this->result($invoice, $earlier, null);
        }

        return $this->result($invoice, $this->saved($response), $response);
    }

    /**
     * @param array<string, mixed> $payload
     */
    protected function update(AccountingConnection $connection, Invoice $invoice, AccountingLink $link, array $payload): PushResult
    {
        $current = $this->find($connection, (string) $link->external_id);

        if ($current === null || $this->isVoided($current)) {
            throw AccountingSyncException::fixRecord('The invoice was deleted or voided in QuickBooks. Choose Recreate or Stop syncing for it in the sync log.', SyncError::CODE_DELETED_THERE);
        }

        // Changing the amounts of an invoice that is paid, in part or in full, would leave the
        // payment applied to something else than what was paid. The change stays in Ledger
        // and a person is told.
        if ($this->hasPayments($current)) {
            throw AccountingSyncException::fixRecord("The invoice has a payment or credit applied in QuickBooks, so Ledger's changes were not sent. Make the change in QuickBooks by hand if it is still needed.", SyncError::CODE_LOCKED_THERE);
        }

        // Someone edited the invoice in QuickBooks after Ledger last wrote it. Nothing is
        // overwritten until the user says so; "Overwrite" clears the stored time, which
        // skips this check on the next attempt.
        $updatedThere = QuickBooksDate::parse(data_get($current, 'MetaData.LastUpdatedTime'));
        if ($link->external_updated_at !== null && $updatedThere !== null && $updatedThere->getTimestamp() > $link->external_updated_at->getTimestamp()) {
            throw AccountingSyncException::fixRecord('The invoice was changed in QuickBooks after Ledger last sent it. Choose Overwrite or Stop syncing for it in the sync log.', SyncError::CODE_CHANGED_THERE);
        }

        try {
            $response = $this->sendUpdate($connection, $current, $payload);
        } catch (QuickBooksRequestException $e) {
            if ($e->hasFaultCode('6200', '6210')) {
                throw AccountingSyncException::fixRecord("The invoice is in a period that is closed in QuickBooks, so QuickBooks no longer accepts changes to it. Ledger's changes were not sent.", SyncError::CODE_LOCKED_THERE);
            }

            // QuickBooks gives every version of a record a token and refuses an update that
            // carries an old one. Something else wrote the invoice between the read above and
            // this write: read it once more and send again, once.
            if (!$e->hasFaultCode('5010')) {
                throw $e;
            }

            $current = $this->find($connection, (string) $link->external_id);
            if ($current === null) {
                throw $e;
            }

            $response = $this->sendUpdate($connection, $current, $payload);
        }

        return $this->result($invoice, $this->saved($response), $response);
    }

    /**
     * A sparse update: what is sent replaces what is there, and everything else stays (the
     * terms, the message to the customer, the email status).
     *
     * @param array<string, mixed> $current the invoice as QuickBooks has it
     * @param array<string, mixed> $payload
     */
    protected function sendUpdate(AccountingConnection $connection, array $current, array $payload): QuickBooksResponse
    {
        return $this->client->post($connection, 'invoice', array_merge($payload, [
            'Id'        => (string) $current['Id'],
            'SyncToken' => (string) ($current['SyncToken'] ?? '0'),
            'sparse'    => true,
        ]));
    }

    /**
     * The invoice as QuickBooks has it now, or null when QuickBooks no longer knows it.
     *
     * @return array<string, mixed>|null
     */
    protected function find(AccountingConnection $connection, string $invoiceId): ?array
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
     * When QuickBooks refuses a new invoice because its number is taken, check whether the
     * invoice holding the number is this very one, created by an earlier attempt whose answer
     * never arrived. QuickBooks's request id covers a retry of the same request; this covers
     * a retry whose request differs (the profile was refreshed in between, say).
     *
     * It is ours when its memo names this Ledger invoice.
     *
     * @param array<string, mixed> $payload what was sent
     *
     * @return array<string, mixed>|null the invoice in QuickBooks, or null when the number belongs to another invoice
     */
    protected function earlierAttempt(AccountingConnection $connection, Invoice $invoice, array $payload, QuickBooksRequestException $refusal): ?array
    {
        if (!$refusal->hasFaultCode('6140') || empty($payload['DocNumber'])) {
            return null;
        }

        $candidates = $this->client->query($connection, 'select * from Invoice where DocNumber = ' . QuickBooksClient::quote((string) $payload['DocNumber']))->rows('Invoice');

        foreach ($candidates as $candidate) {
            if (!empty($candidate['Id']) && str_contains((string) ($candidate['PrivateNote'] ?? ''), $this->mapper->marker($invoice))) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * QuickBooks keeps a voided invoice, with every amount at zero and "Voided" in its memo.
     *
     * @param array<string, mixed> $invoice the invoice as QuickBooks has it
     */
    protected function isVoided(array $invoice): bool
    {
        return abs((float) ($invoice['TotalAmt'] ?? 0)) < 0.005 && stripos((string) ($invoice['PrivateNote'] ?? ''), 'Voided') !== false;
    }

    /**
     * @param array<string, mixed> $invoice the invoice as QuickBooks has it
     */
    protected function hasPayments(array $invoice): bool
    {
        if (!empty($invoice['LinkedTxn'])) {
            return true;
        }

        return isset($invoice['Balance'], $invoice['TotalAmt']) && (float) $invoice['TotalAmt'] - (float) $invoice['Balance'] > 0.005;
    }

    /**
     * @return array<string, mixed>
     */
    protected function saved(QuickBooksResponse $response): array
    {
        $invoice = $response->entity('Invoice');

        if (empty($invoice['Id'])) {
            throw new \RuntimeException('QuickBooks answered without the invoice it saved.');
        }

        return $invoice;
    }

    /**
     * What Ledger keeps about the invoice in QuickBooks. Unless a state is given, the totals of
     * the two systems are compared and any difference is flagged for a person: the invoice is
     * in QuickBooks either way.
     *
     * @param array<string, mixed> $quickbooks the invoice as QuickBooks returned it
     */
    protected function result(Invoice $invoice, array $quickbooks, ?QuickBooksResponse $response, ?string $state = null, ?string $message = null): PushResult
    {
        $id       = (string) $quickbooks['Id'];
        $currency = data_get($quickbooks, 'CurrencyRef.value') ?: $invoice->currency;

        if ($state === null) {
            $state = PushResult::SYNCED;

            if (isset($quickbooks['TotalAmt'])) {
                $there = Money::toMinor($quickbooks['TotalAmt'], $currency);
                $here  = (int) $invoice->total_amount;

                if ($there !== $here) {
                    $state   = PushResult::NEEDS_ATTENTION;
                    $message = "QuickBooks's total is " . Money::format($there, $currency) . " and Ledger's is " . Money::format($here, $currency) . ', a difference of ' . Money::format(abs($there - $here), $currency) . '. Check the tax on this invoice in QuickBooks, and the tax codes matched under Mapping.';
                }
            }
        }

        return new PushResult(
            externalId: $id,
            externalType: 'Invoice',
            externalNumber: isset($quickbooks['DocNumber']) && (string) $quickbooks['DocNumber'] !== '' ? (string) $quickbooks['DocNumber'] : null,
            externalUrl: $this->links->invoice($id),
            externalUpdatedAt: QuickBooksDate::parse(data_get($quickbooks, 'MetaData.LastUpdatedTime')),
            state: $state,
            message: $message,
            attributes: array_filter([
                // Sent back on the next update so QuickBooks edits the lines instead of adding new ones.
                'line_ids' => $this->mapper->lineIds($invoice, $quickbooks),
            ]),
            providerStatus: $response?->status,
            correlationId: $response?->transactionId,
        );
    }
}
