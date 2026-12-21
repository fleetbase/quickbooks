<?php

namespace Fleetbase\QuickBooks\Pull;

use Carbon\CarbonImmutable;
use Fleetbase\Ledger\Accounting\AccountingSyncException;
use Fleetbase\Ledger\Accounting\DTO\PulledPayment;
use Fleetbase\Ledger\Accounting\DTO\SyncError;
use Fleetbase\Ledger\Models\AccountingConnection;
use Fleetbase\Ledger\Models\AccountingLink;
use Fleetbase\Ledger\Models\AccountingSyncLog;
use Fleetbase\QuickBooks\Client\QuickBooksClient;
use Fleetbase\QuickBooks\Reference\ProfileReader;
use Fleetbase\QuickBooks\Support\Money;
use Fleetbase\QuickBooks\Support\QuickBooksDate;

/**
 * Reads the payments that changed in a QuickBooks company, for Ledger to record.
 *
 * One call to Intuit's change data capture covers every payment created, changed, voided or
 * deleted since the last pull. It reaches back 30 days at most and stops at 1000 changes; past
 * that, the payments are read page by page instead (deletions still come from the first call).
 *
 * A payment can pay several invoices, and Ledger records a payment on one invoice, so each
 * invoice a payment pays is reported on its own, as `{payment id}:{invoice id}`. Payments Ledger
 * sent there itself carry its note ("Fleetbase payment ...") and are left out: Ledger already
 * has them. A voided or deleted payment is reported as deleted, under its own id (for one
 * Ledger sent) and under each id it was earlier pulled with; so is an invoice a payment no
 * longer pays after it was edited there.
 */
class PaymentReader
{
    /** How far back Intuit keeps changes. */
    public const LOOKBACK_DAYS = 30;

    /** Most changes of one kind change data capture returns. */
    public const CHANGE_LIMIT = 1000;

    /** Payments read per page when there are more changes than that. */
    public const PAGE_SIZE = 1000;

    /** Pages read in one pull before it is left for later. */
    public const MAX_PAGES = 50;

    /** The start of the note Ledger's own payments carry (`PaymentMapper::note()`). */
    public const LEDGER_NOTE = 'Fleetbase payment ';

    private ?string $homeCurrency = null;

    public function __construct(protected QuickBooksClient $client, protected ProfileReader $profiles)
    {
    }

    /**
     * @return PulledPayment[]
     */
    public function read(AccountingConnection $connection, ?\DateTimeInterface $since): array
    {
        $this->homeCurrency = null;

        // A little short of the 30 days, so a request sent at the edge is not refused.
        $earliest = CarbonImmutable::now()->subDays(self::LOOKBACK_DAYS)->addMinutes(5);
        $since    = $since === null ? $earliest : CarbonImmutable::instance($since)->utc();
        $since    = $since->lessThan($earliest) ? $earliest : $since;
        $from     = $since->toIso8601String();

        $response = $this->client->get($connection, 'cdc', ['entities' => 'Payment', 'changedSince' => $from]);
        $rows     = $this->changedRows($response->data);

        if (count($rows) < self::CHANGE_LIMIT) {
            return $this->report($connection, $rows);
        }

        // Change data capture stopped at its limit: keep its deletions, and read the payments
        // themselves in order, page by page.
        $deleted = array_values(array_filter($rows, fn (array $row) => $this->isDeleted($row)));
        AccountingSyncLog::note($connection, AccountingSyncLog::LEVEL_WARNING, sprintf('More than %d payments changed in QuickBooks since the last pull. They were read one by one; a payment deleted there among them may not be noticed.', self::CHANGE_LIMIT), [], true);

        return $this->report($connection, array_merge($deleted, $this->pages($connection, $from)));
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    protected function pages(AccountingConnection $connection, string $from): array
    {
        // Each page starts at the time the last one ended (QuickBooks has no cursor), so a payment
        // changed while this runs is not skipped; the ones read twice at that time are dropped.
        $rows   = [];
        $cursor = $from;
        for ($page = 0; $page < self::MAX_PAGES; $page++) {
            $statement = sprintf('select * from Payment where MetaData.LastUpdatedTime >= %s orderby MetaData.LastUpdatedTime maxresults %d', QuickBooksClient::quote($cursor), self::PAGE_SIZE);
            $found     = $this->client->query($connection, $statement)->rows('Payment');
            $new       = 0;
            foreach ($found as $row) {
                $id = is_scalar($row['Id'] ?? null) ? (string) $row['Id'] : '';
                if (!array_key_exists($id, $rows)) {
                    $rows[$id] = $row;
                    $new++;
                }
            }

            if (count($found) < self::PAGE_SIZE) {
                return array_values($rows);
            }

            $last = QuickBooksDate::parse(end($found)['MetaData']['LastUpdatedTime'] ?? null);
            // A whole page changed at one moment: reading on from it would read it again.
            if ($new === 0 || $last === null) {
                break;
            }
            $cursor = $last->toIso8601String();
        }

        // Ledger only moves its bookmark when a pull reads everything, so this is tried again.
        throw new AccountingSyncException(new SyncError(SyncError::RETRY, sprintf('More payments changed in QuickBooks since the last pull than one pull reads (%d). They are read again on the next try.', self::MAX_PAGES * self::PAGE_SIZE), 'too_many_payments'));
    }

    /**
     * The payment rows in a change data capture answer.
     *
     * @param array<string, mixed> $data
     *
     * @return array<int, array<string, mixed>>
     */
    protected function changedRows(array $data): array
    {
        $rows = [];
        foreach ((array) ($data['CDCResponse'] ?? []) as $response) {
            foreach (is_array($response) && is_array($response['QueryResponse'] ?? null) ? $response['QueryResponse'] : [] as $query) {
                foreach (is_array($query) && is_array($query['Payment'] ?? null) ? $query['Payment'] : [] as $row) {
                    if (is_array($row)) {
                        $rows[] = $row;
                    }
                }
            }
        }

        return $rows;
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     *
     * @return PulledPayment[]
     */
    protected function report(AccountingConnection $connection, array $rows): array
    {
        $ids    = array_values(array_filter(array_map(fn (array $row) => is_scalar($row['Id'] ?? null) ? trim((string) $row['Id']) : '', $rows), fn (string $id) => $id !== ''));
        $pushed = $ids === [] ? [] : array_flip($this->links($connection)->whereIn('external_id', $ids)->pluck('external_id')->all());

        $payments = [];
        foreach ($rows as $row) {
            $id = is_scalar($row['Id'] ?? null) ? trim((string) $row['Id']) : '';
            if ($id === '') {
                continue;
            }

            $updatedAt = QuickBooksDate::parse($row['MetaData']['LastUpdatedTime'] ?? null);

            if ($this->isDeleted($row) || $this->isVoided($row)) {
                array_push($payments, ...$this->deletions($connection, $id, $updatedAt));
                continue;
            }

            // Ledger sent it: its link has the bare id, and its memo names Ledger's payment.
            if (isset($pushed[$id]) || str_starts_with((string) ($row['PrivateNote'] ?? ''), self::LEDGER_NOTE)) {
                continue;
            }

            array_push($payments, ...$this->applied($connection, $id, $row, $updatedAt));
        }

        return $payments;
    }

    /**
     * One entry per invoice the payment pays. A payment that also applies a credit or a journal
     * entry is left for a person: Ledger cannot record that part of it.
     *
     * @param array<string, mixed> $row
     *
     * @return PulledPayment[]
     */
    protected function applied(AccountingConnection $connection, string $id, array $row, ?CarbonImmutable $updatedAt): array
    {
        // Invoice id => amount, in QuickBooks's amounts: two lines on one invoice are one payment.
        $paid = [];
        foreach (is_array($row['Line'] ?? null) ? $row['Line'] : [] as $line) {
            foreach (is_array($line) && is_array($line['LinkedTxn'] ?? null) ? $line['LinkedTxn'] : [] as $linked) {
                if (($linked['TxnType'] ?? null) !== 'Invoice') {
                    AccountingSyncLog::note($connection, AccountingSyncLog::LEVEL_WARNING, "A payment in QuickBooks ({$id}) also applies a credit or journal entry, so Ledger did not record it. Record it in Ledger by hand.", [], true);

                    return [];
                }
                $invoiceId        = (string) ($linked['TxnId'] ?? '');
                $paid[$invoiceId] = ($paid[$invoiceId] ?? 0) + (float) ($line['Amount'] ?? 0);
            }
        }

        if ($paid === []) {
            return [];
        }

        $currency = is_string($row['CurrencyRef']['value'] ?? null) && $row['CurrencyRef']['value'] !== '' ? strtoupper($row['CurrencyRef']['value']) : $this->homeCurrency($connection);
        if (!Money::isSupported($currency)) {
            return [];
        }

        $reference = is_scalar($row['PaymentRefNum'] ?? null) && (string) $row['PaymentRefNum'] !== '' ? (string) $row['PaymentRefNum'] : null;

        $payments = [];
        foreach ($paid as $invoiceId => $amount) {
            $invoiceId = (string) $invoiceId;
            $amount    = Money::toMinor($amount, $currency);
            // A line of nothing records nothing.
            if ($amount <= 0) {
                continue;
            }

            $payments[] = new PulledPayment(
                externalId: $id . ':' . $invoiceId,
                invoiceExternalId: $invoiceId,
                amount: $amount,
                currency: $currency,
                paidAt: QuickBooksDate::parse($row['TxnDate'] ?? null),
                reference: $reference,
                updatedAt: $updatedAt,
                attributes: ['payment_id' => $id],
            );
        }

        // An invoice it was pulled for that it no longer pays: edited there since.
        foreach ($this->pulledWith($connection, $id) as $externalId) {
            if (!array_key_exists(substr($externalId, strlen($id) + 1), $paid)) {
                $payments[] = new PulledPayment($externalId, '', 0, status: 'deleted', updatedAt: $updatedAt);
            }
        }

        return $payments;
    }

    /**
     * The payment under its own id (as Ledger sent it) and under each id it was pulled with.
     *
     * @return PulledPayment[]
     */
    protected function deletions(AccountingConnection $connection, string $id, ?CarbonImmutable $updatedAt): array
    {
        return array_map(fn (string $externalId) => new PulledPayment($externalId, '', 0, status: 'deleted', updatedAt: $updatedAt), array_merge([$id], $this->pulledWith($connection, $id)));
    }

    /**
     * The ids a payment was pulled with before: `{id}:{invoice id}`.
     *
     * @return array<int, string>
     */
    protected function pulledWith(AccountingConnection $connection, string $id): array
    {
        return $this->links($connection)
            ->where('external_id', 'like', str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $id) . ':%')
            ->orderBy('external_id')
            ->pluck('external_id')
            ->all();
    }

    /**
     * @return \Illuminate\Database\Eloquent\Builder<AccountingLink>
     */
    protected function links(AccountingConnection $connection): \Illuminate\Database\Eloquent\Builder
    {
        return AccountingLink::query()->where('connection_uuid', $connection->uuid)->where('local_type', AccountingLink::TYPE_PAYMENT);
    }

    /**
     * @param array<string, mixed> $row
     */
    protected function isDeleted(array $row): bool
    {
        return strcasecmp((string) ($row['status'] ?? ''), 'Deleted') === 0;
    }

    /**
     * QuickBooks keeps a voided payment with nothing paid and "Voided" in its note (the same test
     * `PaymentPusher` applies).
     *
     * @param array<string, mixed> $row
     */
    protected function isVoided(array $row): bool
    {
        return abs((float) ($row['TotalAmt'] ?? 0)) < 0.005 && stripos((string) ($row['PrivateNote'] ?? ''), 'Voided') !== false;
    }

    protected function homeCurrency(AccountingConnection $connection): ?string
    {
        return $this->homeCurrency ??= ($this->profiles->stored($connection) ?? $this->profiles->current($connection))->homeCurrency;
    }
}
