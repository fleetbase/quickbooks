<?php

use Fleetbase\Ledger\Accounting\DTO\SyncError;
use Fleetbase\Ledger\Accounting\MappingKind;
use Fleetbase\QuickBooks\Mappers\PaymentMapper;

beforeEach(function () {
    quickbooksDatabase();
    $this->connection = quickbooksCompany();
    $this->mapper     = new PaymentMapper();
});

test('a payment is applied to its invoice and deposited to the mapped account', function () {
    quickbooksDefaultMappings($this->connection);

    expect($this->mapper->toQuickBooks($this->connection, quickbooksPayment(), quickbooksInvoice(), '145'))->toBe([
        'TotalAmt'            => 110.0,
        'TxnDate'             => '2026-12-05',
        'DepositToAccountRef' => ['value' => 'acc-bank'],
        'PaymentRefNum'       => 'transaction_abc123',
        'PrivateNote'         => 'Fleetbase payment transaction_abc123',
        'Line'                => [['Amount' => 110.0, 'LinkedTxn' => [['TxnId' => '145', 'TxnType' => 'Invoice']]]],
    ]);
});

test('the account mapped for the payment method wins over the default', function () {
    quickbooksDefaultMappings($this->connection);
    quickbooksMap($this->connection, MappingKind::PAYMENT_ACCOUNT, 'card', 'acc-clearing');

    $payload = $this->mapper->toQuickBooks($this->connection, quickbooksPayment(['payment_method' => 'card']), quickbooksInvoice(), '145');

    expect($payload['DepositToAccountRef'])->toBe(['value' => 'acc-clearing']);
});

test('the currency is named only when asked', function () {
    quickbooksDefaultMappings($this->connection);

    expect($this->mapper->toQuickBooks($this->connection, quickbooksPayment(), quickbooksInvoice(), '145', true)['CurrencyRef'])->toBe(['value' => 'USD']);
});

test('without a mapped account nothing is sent', function () {
    $error = quickbooksSyncError(fn () => $this->mapper->toQuickBooks($this->connection, quickbooksPayment(), quickbooksInvoice(), '145'));

    expect($error->class)->toBe(SyncError::FIX_MAPPING);
});

test('the reference is the end of the Fleetbase id, which QuickBooks keeps to 21 characters', function () {
    expect($this->mapper->reference(quickbooksPayment(['public_id' => 'transaction_0123456789abcdef'])))->toBe('tion_0123456789abcdef')
        ->and(mb_strlen($this->mapper->reference(quickbooksPayment(['public_id' => null, 'uuid' => '6f1c1a5e-1b9e-4d0e-9a1f-1f2e3d4c5b6a']))))->toBe(21)
        ->and($this->mapper->note(quickbooksPayment(['public_id' => null])))->toBe('Fleetbase payment transaction-1');
});

test('a payment in another currency than its invoice, or in a three-decimal currency, is refused', function () {
    $mismatch = quickbooksSyncError(fn () => $this->mapper->currency($this->connection, quickbooksPayment(['currency' => 'EUR']), quickbooksInvoice()));
    $dinar    = quickbooksSyncError(fn () => $this->mapper->currency($this->connection, quickbooksPayment(['currency' => 'KWD']), quickbooksInvoice(['currency' => 'KWD'])));

    expect($mismatch->class)->toBe(SyncError::FIX_RECORD)
        ->and($mismatch->code)->toBe('payment_currency_mismatch')
        ->and($dinar->class)->toBe(SyncError::GIVE_UP)
        ->and($this->mapper->currency($this->connection, quickbooksPayment(['currency' => null]), quickbooksInvoice()))->toBe('USD');
});
