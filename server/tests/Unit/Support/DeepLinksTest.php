<?php

use Fleetbase\Ledger\Accounting\AccountingCredentials;
use Fleetbase\Ledger\Models\AccountingLink;
use Fleetbase\QuickBooks\Auth\AppCredentials;
use Fleetbase\QuickBooks\Support\DeepLinks;

beforeEach(function () {
    config()->set('quickbooks.client_id', 'client-id');
    config()->set('quickbooks.client_secret', 'client-secret');
});

test('each kind of record opens on its own page of QuickBooks Online', function () {
    $links = new DeepLinks(new AppCredentials());

    expect($links->invoice('145'))->toBe('https://app.qbo.intuit.com/app/invoice?txnId=145')
        ->and($links->customer('58'))->toBe('https://app.qbo.intuit.com/app/customerdetail?nameId=58')
        ->and($links->payment('201'))->toBe('https://app.qbo.intuit.com/app/recvpayment?txnId=201')
        // An id never breaks out of its place in the address.
        ->and($links->invoice('1&x=2 3'))->toBe('https://app.qbo.intuit.com/app/invoice?txnId=1%26x%3D2%203');
});

test('with sandbox keys the links go to the sandbox', function () {
    config()->set('quickbooks.environment', 'sandbox');

    expect((new DeepLinks(new AppCredentials()))->invoice('145'))->toBe('https://app.sandbox.qbo.intuit.com/app/invoice?txnId=145');
});

test('keys saved in the console carry their own environment', function () {
    quickbooksDatabase();
    config()->set('quickbooks.client_id', null);
    config()->set('quickbooks.client_secret', null);
    AccountingCredentials::saveApp('quickbooks', ['client_id' => 'saved-id', 'client_secret' => 'saved-secret', 'environment' => 'sandbox']);

    expect((new DeepLinks(new AppCredentials()))->customer('58'))->toBe('https://app.sandbox.qbo.intuit.com/app/customerdetail?nameId=58');
});

test('a link is built for the kind of record it points at', function () {
    $links = new DeepLinks(new AppCredentials());

    expect($links->forLink(quickbooksLink(['external_id' => '145'])))->toBe('https://app.qbo.intuit.com/app/invoice?txnId=145')
        ->and($links->forLink(quickbooksLink(['local_type' => AccountingLink::TYPE_CUSTOMER, 'external_id' => '58'])))->toBe('https://app.qbo.intuit.com/app/customerdetail?nameId=58')
        ->and($links->forLink(quickbooksLink(['local_type' => AccountingLink::TYPE_PAYMENT, 'external_id' => '201'])))->toBe('https://app.qbo.intuit.com/app/recvpayment?txnId=201')
        // The address is built from the id, so a stored one that went stale is not used.
        ->and($links->forLink(quickbooksLink(['external_id' => '145', 'external_url' => 'https://stale.example'])))->toBe('https://app.qbo.intuit.com/app/invoice?txnId=145');
});

test('a record that is not in QuickBooks, or of a kind it has no page for, keeps whatever was stored', function () {
    $links = new DeepLinks(new AppCredentials());

    expect($links->forLink(quickbooksLink(['external_id' => null, 'external_url' => null])))->toBeNull()
        ->and($links->forLink(quickbooksLink(['external_id' => null, 'external_url' => 'https://stored.example'])))->toBe('https://stored.example')
        ->and($links->forLink(quickbooksLink(['local_type' => 'journal', 'external_id' => '9', 'external_url' => 'https://stored.example'])))->toBe('https://stored.example')
        ->and($links->forLink(quickbooksLink(['local_type' => 'journal', 'external_id' => '9'])))->toBeNull();
});
