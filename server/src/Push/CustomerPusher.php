<?php

namespace Fleetbase\QuickBooks\Push;

use Fleetbase\Ledger\Accounting\AccountingSync;
use Fleetbase\Ledger\Accounting\AccountingSyncException;
use Fleetbase\Ledger\Accounting\DTO\PushResult;
use Fleetbase\Ledger\Models\AccountingConnection;
use Fleetbase\Ledger\Models\AccountingLink;
use Fleetbase\Ledger\Models\Invoice;
use Fleetbase\QuickBooks\Client\QuickBooksClient;
use Fleetbase\QuickBooks\Client\QuickBooksRequestException;
use Fleetbase\QuickBooks\Client\QuickBooksResponse;
use Fleetbase\QuickBooks\Mappers\CustomerMapper;
use Fleetbase\QuickBooks\Reference\ProfileReader;
use Fleetbase\QuickBooks\Support\DeepLinks;
use Fleetbase\QuickBooks\Support\QuickBooksDate;
use Illuminate\Database\Eloquent\Model;

/**
 * Finds the customer in QuickBooks, or creates it.
 *
 * Duplicate customers are the complaint heard most about accounting integrations, so an existing
 * customer is always preferred. In order: the link Ledger already has; one customer with the
 * same email; one customer with exactly the same name. Only when none of those exists is a
 * customer created. When several customers match, nothing is guessed and nothing is sent: a
 * person decides.
 */
class CustomerPusher
{
    public function __construct(
        protected QuickBooksClient $client,
        protected CustomerMapper $mapper,
        protected DeepLinks $links,
        protected ProfileReader $profiles,
    ) {
    }

    public function push(AccountingConnection $connection, Model $customer, ?AccountingLink $link = null): PushResult
    {
        if ($link !== null && $link->existsThere()) {
            return $this->pushLinked($connection, $customer, $link);
        }

        $name  = $this->mapper->displayName($customer);
        $email = $this->mapper->email($customer);

        if ($email !== null && $connection->option('match_customers_by_email', true)) {
            $matches = $this->findExact($connection, 'PrimaryEmailAddr', $email);

            // Several people at one company often share an accounts address: the one that
            // also has the customer's name is the customer.
            if (count($matches) > 1) {
                $named   = array_values(array_filter($matches, fn (array $match) => mb_strtolower(trim((string) ($match['DisplayName'] ?? ''))) === mb_strtolower($name)));
                $matches = count($named) === 1 ? $named : $matches;
            }

            if (count($matches) > 1) {
                throw $this->severalMatch($matches, "the email {$email}");
            }

            if ($matches !== []) {
                return $this->result($matches[0], null, 'email');
            }
        }

        if ($connection->option('match_customers_by_name', true)) {
            $matches = $this->findExact($connection, 'DisplayName', $name);

            if ($matches !== []) {
                return $this->result($matches[0], null, 'name');
            }
        }

        try {
            $response = $this->client->post($connection, 'customer', $this->mapper->toQuickBooks($customer, $this->currencyForNewCustomer($connection)));
        } catch (QuickBooksRequestException $e) {
            // Names are unique across customers, vendors and employees, inactive ones included,
            // and only active customers were searched above.
            if ($e->hasFaultCode('6240')) {
                throw AccountingSyncException::fixRecord("QuickBooks already has a customer, vendor or employee named \"{$name}\" that is inactive or is not a customer, and names are unique there. Make it active, or rename it in QuickBooks, then retry.", 'duplicate_name');
            }

            throw $e;
        }

        return $this->result($this->saved($response), $response, 'created');
    }

    /**
     * The customer is already linked. The customer in QuickBooks is the accountant's to
     * maintain, so it is only overwritten with Ledger's details when the user asked for that.
     */
    protected function pushLinked(AccountingConnection $connection, Model $customer, AccountingLink $link): PushResult
    {
        $id = (string) $link->external_id;

        if (!$connection->setting('update_contacts')) {
            return new PushResult(
                externalId: $id,
                externalType: 'Customer',
                externalNumber: $link->external_number,
                externalUrl: $this->links->customer($id),
                externalUpdatedAt: $link->external_updated_at,
            );
        }

        try {
            $current = $this->client->get($connection, 'customer/' . rawurlencode($id))->entity('Customer');
        } catch (QuickBooksRequestException $e) {
            $current = $e->status === 404 || $e->hasFaultCode('610') ? null : throw $e;
        }

        if ($current === null || ($current['Active'] ?? true) === false) {
            throw AccountingSyncException::fixRecord('This customer was deleted or made inactive in QuickBooks, and an inactive customer cannot be invoiced. Make it active in QuickBooks, then retry.', 'customer_inactive');
        }

        // A sparse update changes only what is sent, so the notes, terms and currency the
        // accountant set stay as they are.
        $response = $this->client->post($connection, 'customer', array_merge($this->mapper->details($customer), [
            'Id'        => $id,
            'SyncToken' => (string) ($current['SyncToken'] ?? '0'),
            'sparse'    => true,
        ]));

        return $this->result($this->saved($response), $response, 'updated');
    }

    /**
     * Active customers whose field equals the value, ignoring case. The answer is checked
     * again here, so nothing rests on how QuickBooks compares text.
     *
     * @return array<int, array<string, mixed>>
     */
    protected function findExact(AccountingConnection $connection, string $field, string $value): array
    {
        $rows = $this->client->query($connection, "select * from Customer where {$field} = " . QuickBooksClient::quote($value))->rows('Customer');

        return array_values(array_filter($rows, function (array $row) use ($field, $value): bool {
            $there = $field === 'PrimaryEmailAddr' ? data_get($row, 'PrimaryEmailAddr.Address') : ($row[$field] ?? null);

            return !empty($row['Id']) && ($row['Active'] ?? true) !== false && mb_strtolower(trim((string) $there)) === mb_strtolower($value);
        }));
    }

    /**
     * The currency a new customer is opened in. QuickBooks fixes a customer's currency when it
     * is created and only invoices it in that currency, so a customer made for an invoice in a
     * foreign currency is opened in that currency. It applies only where the company has
     * multi-currency; otherwise QuickBooks uses the home currency.
     */
    protected function currencyForNewCustomer(AccountingConnection $connection): ?string
    {
        $profile = $this->profiles->current($connection);

        if (!$profile->multiCurrency) {
            return null;
        }

        try {
            $job      = AccountingSync::job();
            $currency = $job !== null && $job->local_type === AccountingLink::TYPE_INVOICE
                // The base query keeps the soft-delete scope but not the model's eager loads
                // (an invoice always loads its lines), so this reads one column.
                ? Invoice::query()->toBase()->where('uuid', $job->local_uuid)->value('currency')
                : null;
        } catch (\Throwable) {
            $currency = null;
        }

        $currency = strtoupper((string) $currency);

        return $currency !== '' && $currency !== $profile->homeCurrency ? $currency : null;
    }

    /**
     * Several customers match and none is obviously the one: leave them all alone and ask.
     * Nothing is linked, so the invoice waits with this message until a person has settled it
     * in QuickBooks and clicks Retry.
     *
     * @param array<int, array<string, mixed>> $matches
     */
    protected function severalMatch(array $matches, string $what): AccountingSyncException
    {
        $names = implode(', ', array_map(fn (array $match) => '"' . ($match['DisplayName'] ?? '?') . '"', array_slice($matches, 0, 5)));

        return AccountingSyncException::fixRecord(count($matches) . " QuickBooks customers have {$what}: {$names}. Merge them or make the ones that are not this customer inactive in QuickBooks, then retry.", 'several_customers_match');
    }

    /**
     * @return array<string, mixed>
     */
    protected function saved(QuickBooksResponse $response): array
    {
        $customer = $response->entity('Customer');

        if (empty($customer['Id'])) {
            throw new \RuntimeException('QuickBooks answered without the customer it saved.');
        }

        return $customer;
    }

    /**
     * @param array<string, mixed> $customer the customer as QuickBooks has it
     */
    protected function result(array $customer, ?QuickBooksResponse $response, string $matchedBy): PushResult
    {
        $id = (string) $customer['Id'];

        return new PushResult(
            externalId: $id,
            externalType: 'Customer',
            externalNumber: null,
            externalUrl: $this->links->customer($id),
            externalUpdatedAt: QuickBooksDate::parse(data_get($customer, 'MetaData.LastUpdatedTime')),
            attributes: array_filter([
                'matched_by' => $matchedBy,
                'name'       => $customer['DisplayName'] ?? null,
                // Invoices for this customer have to be in this currency.
                'currency'   => data_get($customer, 'CurrencyRef.value'),
            ]),
            providerStatus: $response?->status,
            correlationId: $response?->transactionId,
        );
    }
}
