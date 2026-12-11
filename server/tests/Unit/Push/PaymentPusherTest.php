<?php

use Fleetbase\Ledger\Accounting\DTO\SyncError;
use Fleetbase\QuickBooks\Client\QuickBooksRequestException;
use Fleetbase\QuickBooks\Mappers\PaymentMapper;
use Fleetbase\QuickBooks\Push\PaymentPusher;
use Illuminate\Http\Client\Factory as HttpFactory;

beforeEach(function () {
    quickbooksDatabase();
    $this->connection = quickbooksCompany();
    quickbooksDefaultMappings($this->connection);
});

function quickbooksPaymentPusher(HttpFactory $http): PaymentPusher
{
    $parts = quickbooksParts($http);

    return new PaymentPusher($parts['client'], new PaymentMapper(), $parts['profiles'], $parts['links']);
}

function quickbooksOpenInvoice(array $overrides = []): array
{
    return quickbooksEntity('Invoice', array_merge(['Id' => '145', 'TotalAmt' => 110, 'Balance' => 110, 'CustomerRef' => ['value' => '58'], 'PrivateNote' => 'Fleetbase invoice INV-0001'], $overrides));
}

test('a payment is recorded for the invoice\'s customer in QuickBooks', function () {
    $http = quickbooksApi([
        'GET invoice/145' => quickbooksOpenInvoice(),
        'POST payment'    => HttpFactory::response(quickbooksEntity('Payment', ['Id' => '300', 'PaymentRefNum' => 'transaction_abc123', 'MetaData' => ['LastUpdatedTime' => '2026-12-11T02:00:00-08:00']]), 200, ['intuit_tid' => 'tid-3']),
    ]);

    $result = quickbooksPaymentPusher($http)->push($this->connection, quickbooksPayment(), quickbooksInvoice(), quickbooksLink());
    $sent   = quickbooksSent($http, 1);

    expect(quickbooksCalls($http))->toBe(['GET invoice/145', 'POST payment'])
        ->and(array_key_first($sent))->toBe('CustomerRef')
        ->and($sent['CustomerRef'])->toBe(['value' => '58'])
        ->and($sent['Line'][0]['LinkedTxn'])->toBe([['TxnId' => '145', 'TxnType' => 'Invoice']])
        ->and($sent)->not->toHaveKey('CurrencyRef')
        ->and($result->externalId)->toBe('300')
        ->and($result->externalType)->toBe('Payment')
        ->and($result->externalNumber)->toBe('transaction_abc123')
        ->and($result->externalUrl)->toBe('https://app.qbo.intuit.com/app/recvpayment?txnId=300')
        ->and($result->correlationId)->toBe('tid-3');
});

test('a company with multi-currency is told the currency', function () {
    $connection = quickbooksCompany(quickbooksMultiCurrency(true));
    quickbooksDefaultMappings($connection);
    $http = quickbooksApi(['GET invoice/145' => quickbooksOpenInvoice(), 'POST payment' => quickbooksEntity('Payment', ['Id' => '300'])]);

    quickbooksPaymentPusher($http)->push($connection, quickbooksPayment(), quickbooksInvoice(), quickbooksLink());

    expect(quickbooksSent($http, 1)['CurrencyRef'])->toBe(['value' => 'USD']);
});

test('a payment an earlier attempt already recorded is linked, not recorded twice', function () {
    $http = quickbooksApi([
        'GET invoice/145' => quickbooksOpenInvoice(['Balance' => 0, 'LinkedTxn' => [['TxnId' => '299', 'TxnType' => 'Payment'], ['TxnId' => '12', 'TxnType' => 'CreditMemo'], ['TxnId' => '300', 'TxnType' => 'Payment']]]),
        'GET payment/299' => quickbooksEntity('Payment', ['Id' => '299', 'PrivateNote' => 'Fleetbase payment transaction_other']),
        'GET payment/300' => quickbooksEntity('Payment', ['Id' => '300', 'PrivateNote' => 'Fleetbase payment transaction_abc123 ']),
    ]);

    $result = quickbooksPaymentPusher($http)->push($this->connection, quickbooksPayment(), quickbooksInvoice(), quickbooksLink());

    expect($result->externalId)->toBe('300')
        ->and(quickbooksCalls($http))->toBe(['GET invoice/145', 'GET payment/299', 'GET payment/300']);
});

test('a payment applied there that was since deleted is passed over', function () {
    $http = quickbooksApi([
        'GET invoice/145' => quickbooksOpenInvoice(['LinkedTxn' => [['TxnId' => '299', 'TxnType' => 'Payment']]]),
        'GET payment/299' => quickbooksRefusal('610', 'Object Not Found'),
        'POST payment'    => quickbooksEntity('Payment', ['Id' => '301']),
    ]);

    expect(quickbooksPaymentPusher($http)->push($this->connection, quickbooksPayment(), quickbooksInvoice(), quickbooksLink())->externalId)->toBe('301');
});

test('a failed read of an applied payment is not taken for a missing one', function () {
    $http = quickbooksApi([
        'GET invoice/145' => quickbooksOpenInvoice(['LinkedTxn' => [['TxnId' => '299', 'TxnType' => 'Payment']]]),
        'GET payment/299' => HttpFactory::response('', 503),
    ]);

    expect(fn () => quickbooksPaymentPusher($http)->push($this->connection, quickbooksPayment(), quickbooksInvoice(), quickbooksLink()))->toThrow(QuickBooksRequestException::class);
});

test('a payment larger than what is owed in QuickBooks is not forced', function () {
    $http = quickbooksApi(['GET invoice/145' => quickbooksOpenInvoice(['Balance' => 50])]);

    $error = quickbooksSyncError(fn () => quickbooksPaymentPusher($http)->push($this->connection, quickbooksPayment(), quickbooksInvoice(), quickbooksLink()));

    expect($error->class)->toBe(SyncError::GIVE_UP)
        ->and($error->code)->toBe('already_paid')
        ->and($error->message)->toContain('50.00 USD')->toContain('110.00 USD');
});

test('a payment on an invoice voided or deleted in QuickBooks is given up', function (bool $deleted) {
    $http = quickbooksApi(['GET invoice/145' => $deleted ? quickbooksRefusal('610', 'Object Not Found') : quickbooksOpenInvoice(['TotalAmt' => 0, 'Balance' => 0, 'PrivateNote' => 'Voided'])]);

    $error = quickbooksSyncError(fn () => quickbooksPaymentPusher($http)->push($this->connection, quickbooksPayment(), quickbooksInvoice(), quickbooksLink()));

    expect($error->class)->toBe(SyncError::GIVE_UP)->and($error->code)->toBe('invoice_voided_there');
})->with(['voided' => false, 'deleted' => true]);

test('nothing is asked of QuickBooks for an invoice not sent yet or a payment account not mapped', function () {
    $http     = quickbooksHttp();
    $bare     = quickbooksCompany();
    $unlinked = quickbooksSyncError(fn () => quickbooksPaymentPusher($http)->push($this->connection, quickbooksPayment(), quickbooksInvoice(), quickbooksLink(['external_id' => null])));
    $unmapped = quickbooksSyncError(fn () => quickbooksPaymentPusher($http)->push($bare, quickbooksPayment(), quickbooksInvoice(), quickbooksLink()));

    expect($unlinked->code)->toBe('invoice_not_linked')
        ->and($unmapped->class)->toBe(SyncError::FIX_MAPPING);
    $http->assertNothingSent();
});

test('an invoice that comes back without its customer, or a payment answer without the payment, is an error', function () {
    $noCustomer = quickbooksApi(['GET invoice/145' => quickbooksOpenInvoice(['CustomerRef' => null])]);
    $noPayment  = quickbooksApi(['GET invoice/145' => quickbooksOpenInvoice(), 'POST payment' => quickbooksEntity('Payment', [])]);

    expect(fn () => quickbooksPaymentPusher($noCustomer)->push($this->connection, quickbooksPayment(), quickbooksInvoice(), quickbooksLink()))->toThrow(RuntimeException::class, 'without its customer')
        ->and(fn () => quickbooksPaymentPusher($noPayment)->push($this->connection, quickbooksPayment(), quickbooksInvoice(), quickbooksLink()))->toThrow(RuntimeException::class, 'without the payment');
});
