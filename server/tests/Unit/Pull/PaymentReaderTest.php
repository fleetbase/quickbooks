<?php

use Carbon\Carbon;
use Fleetbase\Ledger\Accounting\DTO\PulledPayment;
use Fleetbase\Ledger\Accounting\DTO\SyncError;
use Fleetbase\Ledger\Models\AccountingLink;
use Fleetbase\Ledger\Models\AccountingSyncLog;
use Fleetbase\QuickBooks\Pull\PaymentReader;
use Illuminate\Http\Client\Factory as HttpFactory;

beforeEach(function () {
    quickbooksDatabase();
    Carbon::setTestNow('2026-12-21 12:00:00');
    $this->connection = quickbooksCompany();
});

afterEach(fn () => Carbon::setTestNow());

function quickbooksPaymentReader(HttpFactory $http): PaymentReader
{
    $parts = quickbooksParts($http);

    return new PaymentReader($parts['client'], $parts['profiles']);
}

/** Intuit's change data capture answer for payments. */
function quickbooksChanges(array $payments): array
{
    return ['CDCResponse' => [['QueryResponse' => [$payments === [] ? [] : ['Payment' => $payments, 'startPosition' => 1, 'maxResults' => count($payments)]]]], 'time' => '2026-12-21T04:00:00.000-08:00'];
}

/** A payment as QuickBooks returns it, applied to the invoices given as id => amount. */
function quickbooksPulledRecord(string $id, array $invoices = ['145' => 110], array $overrides = []): array
{
    $lines = [];
    foreach ($invoices as $invoiceId => $amount) {
        $lines[] = ['Amount' => $amount, 'LinkedTxn' => [['TxnId' => (string) $invoiceId, 'TxnType' => 'Invoice']]];
    }

    return array_merge([
        'Id'            => $id,
        'TotalAmt'      => array_sum($invoices),
        'TxnDate'       => '2026-12-20',
        'PaymentRefNum' => 'CHK-' . $id,
        'Line'          => $lines,
        'MetaData'      => ['LastUpdatedTime' => '2026-12-20T09:30:00-08:00'],
    ], $overrides);
}

/** @param PulledPayment[] $payments */
function quickbooksPulledSummary(array $payments): array
{
    return array_map(fn (PulledPayment $payment) => [$payment->externalId, $payment->invoiceExternalId, $payment->amount, $payment->currency, $payment->status], $payments);
}

function quickbooksPaymentLink(string $externalId, ?string $connectionUuid = null): AccountingLink
{
    return AccountingLink::create([
        'company_uuid'    => 'company-1',
        'connection_uuid' => $connectionUuid ?? test()->connection->uuid,
        'local_type'      => AccountingLink::TYPE_PAYMENT,
        'local_uuid'      => 'transaction-' . $externalId,
        'external_type'   => 'Payment',
        'external_id'     => $externalId,
        'state'           => AccountingLink::STATE_SYNCED,
    ]);
}

test('payments changed since the last pull are asked for in one call', function () {
    $http = quickbooksApi(['GET cdc*' => quickbooksChanges([])]);

    $payments = quickbooksPaymentReader($http)->read($this->connection, Carbon::parse('2026-12-21 11:00:00'));

    expect($payments)->toBe([])
        ->and(quickbooksCalls($http))->toBe(['GET cdc?entities=Payment&changedSince=2026-12-21T11:00:00+00:00']);
});

test('a pull reaches back at most the 30 days QuickBooks keeps changes for', function (?string $since) {
    $http = quickbooksApi(['GET cdc*' => quickbooksChanges([])]);

    quickbooksPaymentReader($http)->read($this->connection, $since === null ? null : Carbon::parse($since));

    expect(quickbooksQueryOf($http, 0)['changedSince'])->toBe('2026-11-21T12:05:00+00:00');
})->with([
    'never pulled'      => [null],
    'pulled long ago'   => ['2026-10-01 00:00:00'],
    'just over 30 days' => ['2026-11-21 11:59:00'],
]);

test('each invoice a payment pays is reported on its own, in the company\'s currency', function () {
    $http = quickbooksApi(['GET cdc*' => quickbooksChanges([quickbooksPulledRecord('300', ['145' => 110, '146' => 25.5])])]);

    $payments = quickbooksPaymentReader($http)->read($this->connection, Carbon::parse('2026-12-21 11:00:00'));

    expect(quickbooksPulledSummary($payments))->toBe([
        ['300:145', '145', 11000, 'USD', 'active'],
        ['300:146', '146', 2550, 'USD', 'active'],
    ])
        ->and($payments[0]->reference)->toBe('CHK-300')
        ->and($payments[0]->paidAt?->format('Y-m-d'))->toBe('2026-12-20')
        ->and($payments[0]->updatedAt?->format(DATE_ATOM))->toBe('2026-12-20T17:30:00+00:00')
        ->and($payments[0]->attributes)->toBe(['payment_id' => '300'])
        ->and(quickbooksCalls($http))->toBe(['GET cdc?entities=Payment&changedSince=2026-12-21T11:00:00+00:00']);
});

test('a payment in a currency of its own says so', function () {
    $http = quickbooksApi(['GET cdc*' => quickbooksChanges([quickbooksPulledRecord('300', ['145' => 80], ['CurrencyRef' => ['value' => 'cad']])])]);

    expect(quickbooksPulledSummary(quickbooksPaymentReader($http)->read($this->connection, null)))->toBe([['300:145', '145', 8000, 'CAD', 'active']]);
});

test('a company whose profile is not known yet is read once for its currency', function () {
    $connection = quickbooksCompany([], [], ['provider_state' => null]);
    $http       = quickbooksApi([
        'GET cdc*'          => quickbooksChanges([quickbooksPulledRecord('300', ['145' => 1000]), quickbooksPulledRecord('301', ['146' => 5])]),
        'GET companyinfo/*' => quickbooksEntity('CompanyInfo', ['CompanyName' => 'Acme', 'Country' => 'HU']),
        'GET preferences'   => quickbooksEntity('Preferences', ['CurrencyPrefs' => ['HomeCurrency' => ['value' => 'HUF']]]),
    ]);

    $payments = quickbooksPaymentReader($http)->read($connection, null);

    expect(array_column(quickbooksPulledSummary($payments), 3))->toBe(['HUF', 'HUF'])
        ->and(count(array_filter(quickbooksCalls($http), fn (string $call) => str_starts_with($call, 'GET preferences'))))->toBe(1);
});

test('payments Ledger sent there itself are not reported back', function () {
    $http = quickbooksApi(['GET cdc*' => quickbooksChanges([
        quickbooksPulledRecord('300', ['145' => 110], ['PrivateNote' => 'Fleetbase payment transaction_abc123']),
        quickbooksPulledRecord('301', ['146' => 5], ['PrivateNote' => 'Paid by cheque']),
    ])]);

    expect(array_column(quickbooksPulledSummary(quickbooksPaymentReader($http)->read($this->connection, null)), 0))->toBe(['301:146']);
});

test('lines that pay no invoice are left out, and a payment that applies a credit or journal entry is passed over', function () {
    $http = quickbooksApi(['GET cdc*' => quickbooksChanges([
        quickbooksPulledRecord('300', ['145' => 110], ['Line' => [
            ['Amount' => 110, 'LinkedTxn' => [['TxnId' => '145', 'TxnType' => 'Invoice']]],
            ['Amount' => 20],
            ['Amount' => 5, 'LinkedTxn' => 'none'],
            'not a line',
        ]]),
        quickbooksPulledRecord('301', ['146' => 50], ['Line' => [
            ['Amount' => 50, 'LinkedTxn' => [['TxnId' => '146', 'TxnType' => 'Invoice']]],
            ['Amount' => 50, 'LinkedTxn' => [['TxnId' => '12', 'TxnType' => 'CreditMemo']]],
        ]]),
        quickbooksPulledRecord('302', [], ['Line' => [['Amount' => 30]]]),
        quickbooksPulledRecord('303', ['147' => 10], ['Line' => 'none']),
    ])]);

    expect(array_column(quickbooksPulledSummary(quickbooksPaymentReader($http)->read($this->connection, null)), 0))->toBe(['300:145']);
});

test('a payment in a currency QuickBooks cannot hold exactly is passed over', function () {
    $http = quickbooksApi(['GET cdc*' => quickbooksChanges([quickbooksPulledRecord('300', ['145' => 1.5], ['CurrencyRef' => ['value' => 'KWD']])])]);

    expect(quickbooksPaymentReader($http)->read($this->connection, null))->toBe([]);
});

test('a payment deleted there is reported for itself and for each invoice it was pulled for', function () {
    quickbooksPaymentLink('301:145');
    quickbooksPaymentLink('301:146');
    quickbooksPaymentLink('3010:147');
    quickbooksPaymentLink('301:148', 'another-connection');
    $http = quickbooksApi(['GET cdc*' => quickbooksChanges([['domain' => 'QBO', 'status' => 'Deleted', 'Id' => '301', 'MetaData' => ['LastUpdatedTime' => '2026-12-20T10:00:00-08:00']]])]);

    $payments = quickbooksPaymentReader($http)->read($this->connection, null);

    expect(quickbooksPulledSummary($payments))->toBe([
        ['301', '', 0, null, 'deleted'],
        ['301:145', '', 0, null, 'deleted'],
        ['301:146', '', 0, null, 'deleted'],
    ])
        ->and($payments[0]->updatedAt?->format(DATE_ATOM))->toBe('2026-12-20T18:00:00+00:00');
});

test('a voided payment is reported as deleted, even one Ledger sent, and a payment of nothing is not reported', function () {
    quickbooksPaymentLink('302:145');
    $http = quickbooksApi(['GET cdc*' => quickbooksChanges([
        quickbooksPulledRecord('300', ['145' => 0], ['TotalAmt' => 0, 'PrivateNote' => 'Fleetbase payment transaction_abc123 Voided']),
        quickbooksPulledRecord('302', ['145' => 0], ['TotalAmt' => 0, 'PrivateNote' => 'Voided']),
        quickbooksPulledRecord('303', ['146' => 0], ['TotalAmt' => 0]),
    ])]);

    expect(quickbooksPulledSummary(quickbooksPaymentReader($http)->read($this->connection, null)))->toBe([
        ['300', '', 0, null, 'deleted'],
        ['302', '', 0, null, 'deleted'],
        ['302:145', '', 0, null, 'deleted'],
    ]);
});

test('rows that are not payments are ignored', function () {
    $http = quickbooksApi(['GET cdc*' => ['CDCResponse' => [
        ['QueryResponse' => [['Payment' => ['not a record', ['TotalAmt' => 5], ['Id' => '', 'TotalAmt' => 5]]]]],
        ['QueryResponse' => 'none'],
        'none',
    ]]]);

    expect(quickbooksPaymentReader($http)->read($this->connection, null))->toBe([]);
});

/** Payments numbered from $from to $to, each changed a second after the one before. */
function quickbooksPaymentRun(int $from, int $to, string $invoice = '145'): array
{
    return array_map(fn (int $i) => quickbooksPulledRecord((string) $i, [$invoice => 1], ['MetaData' => ['LastUpdatedTime' => Carbon::parse('2026-12-21 11:00:00')->addSeconds($i)->toIso8601String()]]), range($from, $to));
}

test('when QuickBooks stops at its limit of changes, the payments are read in order from where each page ended', function () {
    $deleted = ['domain' => 'QBO', 'status' => 'Deleted', 'Id' => '9000'];
    // The second page starts at the time the first ended, so it repeats the last payment.
    $http = quickbooksApi([
        'GET cdc*'   => quickbooksChanges(array_merge(quickbooksPaymentRun(1, PaymentReader::CHANGE_LIMIT), [$deleted])),
        'GET query*' => quickbooksInTurn(quickbooksRows('Payment', quickbooksPaymentRun(1, PaymentReader::PAGE_SIZE)), quickbooksRows('Payment', quickbooksPaymentRun(PaymentReader::PAGE_SIZE, PaymentReader::PAGE_SIZE + 1, '146'))),
    ]);

    $payments = quickbooksPaymentReader($http)->read($this->connection, Carbon::parse('2026-12-21 11:00:00'));

    expect(count($payments))->toBe(PaymentReader::PAGE_SIZE + 2)
        ->and(quickbooksPulledSummary([$payments[0]]))->toBe([['9000', '', 0, null, 'deleted']])
        ->and(quickbooksPulledSummary([end($payments)]))->toBe([['1001:146', '146', 100, 'USD', 'active']])
        ->and(quickbooksQueryOf($http, 1)['query'])->toBe("select * from Payment where MetaData.LastUpdatedTime >= '2026-12-21T11:00:00+00:00' orderby MetaData.LastUpdatedTime maxresults 1000")
        ->and(quickbooksQueryOf($http, 2)['query'])->toBe("select * from Payment where MetaData.LastUpdatedTime >= '2026-12-21T11:16:40+00:00' orderby MetaData.LastUpdatedTime maxresults 1000")
        ->and(AccountingSyncLog::query()->pluck('summary')->all())->toBe(['More than 1000 payments changed in QuickBooks since the last pull. They were read one by one; a payment deleted there among them may not be noticed.']);
});

test('more changed payments than a pull reads are retried later rather than half recorded', function () {
    $pages = array_map(fn (int $page) => quickbooksRows('Payment', quickbooksPaymentRun($page * PaymentReader::PAGE_SIZE + 1, ($page + 1) * PaymentReader::PAGE_SIZE)), range(0, PaymentReader::MAX_PAGES));
    $http  = quickbooksApi([
        'GET cdc*'   => quickbooksChanges(quickbooksPaymentRun(1, PaymentReader::CHANGE_LIMIT)),
        'GET query*' => quickbooksInTurn(...$pages),
    ]);

    $error = quickbooksSyncError(fn () => quickbooksPaymentReader($http)->read($this->connection, null));

    expect($error->class)->toBe(SyncError::RETRY)
        ->and($error->code)->toBe('too_many_payments')
        ->and(count(quickbooksCalls($http)))->toBe(1 + PaymentReader::MAX_PAGES);
});

test('a page of payments that all changed at the same moment is retried later rather than read forever', function () {
    $same = quickbooksRows('Payment', array_map(fn (int $i) => quickbooksPulledRecord((string) $i, ['145' => 1]), range(1, PaymentReader::PAGE_SIZE)));
    $http = quickbooksApi([
        'GET cdc*'   => quickbooksChanges(quickbooksPaymentRun(1, PaymentReader::CHANGE_LIMIT)),
        'GET query*' => $same,
    ]);

    expect(quickbooksSyncError(fn () => quickbooksPaymentReader($http)->read($this->connection, null))->code)->toBe('too_many_payments')
        ->and(count(quickbooksCalls($http)))->toBe(3);
});

test('a payment Ledger sent is not reported back even after its memo was changed there', function () {
    quickbooksPaymentLink('300');
    $http = quickbooksApi(['GET cdc*' => quickbooksChanges([quickbooksPulledRecord('300', ['145' => 110], ['PrivateNote' => 'Edited by hand'])])]);

    expect(quickbooksPaymentReader($http)->read($this->connection, null))->toBe([]);
});

test('an invoice a payment no longer pays is reported as deleted, and two lines on one invoice are one payment', function () {
    quickbooksPaymentLink('300:145');
    quickbooksPaymentLink('300:146');
    $http = quickbooksApi(['GET cdc*' => quickbooksChanges([quickbooksPulledRecord('300', [], ['Line' => [
        ['Amount' => 60, 'LinkedTxn' => [['TxnId' => '145', 'TxnType' => 'Invoice']]],
        ['Amount' => 40, 'LinkedTxn' => [['TxnId' => '145', 'TxnType' => 'Invoice']]],
        ['Amount' => 10, 'LinkedTxn' => [['TxnId' => '147', 'TxnType' => 'Invoice']]],
    ]])])]);

    expect(quickbooksPulledSummary(quickbooksPaymentReader($http)->read($this->connection, null)))->toBe([
        ['300:145', '145', 10000, 'USD', 'active'],
        ['300:147', '147', 1000, 'USD', 'active'],
        ['300:146', '', 0, null, 'deleted'],
    ]);
});

test('a payment that also applies a credit is noted in the sync log for a person, once a day', function () {
    $row  = quickbooksPulledRecord('301', ['146' => 50], ['Line' => [
        ['Amount' => 50, 'LinkedTxn' => [['TxnId' => '146', 'TxnType' => 'Invoice']]],
        ['Amount' => 50, 'LinkedTxn' => [['TxnId' => '12', 'TxnType' => 'CreditMemo']]],
    ]]);
    $http = quickbooksApi(['GET cdc*' => quickbooksChanges([$row])]);

    quickbooksPaymentReader($http)->read($this->connection, null);
    quickbooksPaymentReader($http)->read($this->connection, null);

    expect(AccountingSyncLog::query()->pluck('summary')->all())->toBe(['A payment in QuickBooks (301) also applies a credit or journal entry, so Ledger did not record it. Record it in Ledger by hand.']);
});
