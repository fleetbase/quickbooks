<?php

use Fleetbase\Ledger\Accounting\DTO\SyncError;
use Fleetbase\QuickBooks\Mappers\CustomerMapper;

beforeEach(function () {
    $this->mapper = new CustomerMapper();
});

test('a new customer carries its details, its Fleetbase id in the notes and, when asked, a currency', function () {
    $customer = quickbooksCustomer();
    $customer->setRelation('place', (object) ['street1' => '1 Dock Road', 'street2' => '', 'city' => 'Oakland', 'province' => 'CA', 'postal_code' => '94607', 'country' => 'US']);

    expect($this->mapper->toQuickBooks($customer, 'eur'))->toBe([
        'DisplayName'      => 'Acme Freight Ltd',
        'PrimaryEmailAddr' => ['Address' => 'accounts@acme.test'],
        'PrimaryPhone'     => ['FreeFormNumber' => '+1 555 0100'],
        'BillAddr'         => ['Line1' => '1 Dock Road', 'City' => 'Oakland', 'CountrySubDivisionCode' => 'CA', 'PostalCode' => '94607', 'Country' => 'US'],
        'Notes'            => 'Fleetbase ID: contact_abc123',
        'CurrencyRef'      => ['value' => 'EUR'],
    ]);
});

test('without a currency, phone, address or Fleetbase id, those are left out', function () {
    $customer = quickbooksCustomer(['phone' => '', 'public_id' => null]);

    expect($this->mapper->toQuickBooks($customer))->toBe([
        'DisplayName'      => 'Acme Freight Ltd',
        'PrimaryEmailAddr' => ['Address' => 'accounts@acme.test'],
    ]);
});

test('an update carries the details only, so the currency and notes in QuickBooks stay', function () {
    expect($this->mapper->details(quickbooksCustomer()))->toBe([
        'DisplayName'      => 'Acme Freight Ltd',
        'PrimaryEmailAddr' => ['Address' => 'accounts@acme.test'],
        'PrimaryPhone'     => ['FreeFormNumber' => '+1 555 0100'],
    ]);
});

test('a display name loses what QuickBooks does not allow in one', function () {
    expect($this->mapper->displayName(quickbooksCustomer(['name' => "  Acme:  Freight\tWest \n"])))->toBe('Acme Freight West')
        ->and(mb_strlen($this->mapper->displayName(quickbooksCustomer(['name' => str_repeat('a', 600)]))))->toBe(500);
});

test('a customer without a name is refused', function () {
    $error = quickbooksSyncError(fn () => $this->mapper->displayName(quickbooksCustomer(['name' => ' : '])));

    expect($error->class)->toBe(SyncError::FIX_RECORD)->and($error->code)->toBe('customer_without_name');
});

test('an email QuickBooks cannot hold is left out rather than refused', function () {
    expect($this->mapper->email(quickbooksCustomer(['email' => str_repeat('a', 95) . '@x.test'])))->toBeNull()
        ->and($this->mapper->email(quickbooksCustomer(['email' => ' '])))->toBeNull()
        ->and($this->mapper->email(quickbooksCustomer(['email' => ' a@b.test '])))->toBe('a@b.test');
});
