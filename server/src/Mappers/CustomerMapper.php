<?php

namespace Fleetbase\QuickBooks\Mappers;

use Fleetbase\Ledger\Accounting\AccountingSyncException;
use Illuminate\Database\Eloquent\Model;

/**
 * Turns a Ledger customer (a Fleet-Ops contact or vendor) into a QuickBooks customer.
 */
class CustomerMapper
{
    /**
     * The name the customer is listed under in QuickBooks. It has to be unique there among
     * customers, vendors and employees, and it cannot hold a colon, a tab or a line break.
     */
    public function displayName(Model $customer): string
    {
        $name = trim((string) preg_replace('/[\s:]+/', ' ', (string) $customer->getAttribute('name')));

        if ($name === '') {
            throw AccountingSyncException::fixRecord('The customer has no name, and QuickBooks needs one. Give the customer a name, then retry.', 'customer_without_name');
        }

        return mb_substr($name, 0, 500);
    }

    public function email(Model $customer): ?string
    {
        $email = trim((string) $customer->getAttribute('email'));

        return $email === '' || mb_strlen($email) > 100 ? null : $email;
    }

    /**
     * The customer as QuickBooks takes it when it is created.
     *
     * @param string|null $currency the currency to open the customer in; QuickBooks never lets it
     *                              change afterwards. Null for the company's home currency.
     *
     * @return array<string, mixed>
     */
    public function toQuickBooks(Model $customer, ?string $currency = null): array
    {
        $payload = $this->details($customer);

        $reference = trim((string) ($customer->getAttribute('public_id') ?: ''));
        if ($reference !== '') {
            $payload['Notes'] = 'Fleetbase ID: ' . $reference;
        }

        if ($currency !== null && $currency !== '') {
            $payload['CurrencyRef'] = ['value' => strtoupper($currency)];
        }

        return $payload;
    }

    /**
     * The details Ledger overwrites on a customer that is already in QuickBooks, when the user
     * asked for that. The currency and the notes there are left alone.
     *
     * @return array<string, mixed>
     */
    public function details(Model $customer): array
    {
        $payload = ['DisplayName' => $this->displayName($customer)];

        if (($email = $this->email($customer)) !== null) {
            $payload['PrimaryEmailAddr'] = ['Address' => $email];
        }

        $phone = trim((string) $customer->getAttribute('phone'));
        if ($phone !== '') {
            $payload['PrimaryPhone'] = ['FreeFormNumber' => mb_substr($phone, 0, 30)];
        }

        if (($address = $this->address($customer)) !== null) {
            $payload['BillAddr'] = $address;
        }

        return $payload;
    }

    /**
     * @return array<string, string>|null
     */
    protected function address(Model $customer): ?array
    {
        $place = data_get($customer, 'place');

        $address = array_filter([
            'Line1'                  => trim((string) data_get($place, 'street1')),
            'Line2'                  => trim((string) data_get($place, 'street2')),
            'City'                   => trim((string) data_get($place, 'city')),
            'CountrySubDivisionCode' => trim((string) data_get($place, 'province')),
            'PostalCode'             => trim((string) data_get($place, 'postal_code')),
            'Country'                => trim((string) data_get($place, 'country')),
        ]);

        return $address === [] ? null : $address;
    }
}
