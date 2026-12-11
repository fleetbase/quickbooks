<?php

namespace Fleetbase\QuickBooks\Push;

use Fleetbase\Ledger\Accounting\AccountingSyncException;
use Fleetbase\Ledger\Accounting\ReferenceKind;
use Fleetbase\Ledger\Models\AccountingConnection;
use Fleetbase\Ledger\Models\AccountingMapping;
use Fleetbase\Ledger\Models\AccountingReference;
use Fleetbase\QuickBooks\Client\QuickBooksClient;
use Fleetbase\QuickBooks\Client\QuickBooksRequestException;

/**
 * The product or service every invoice line names.
 *
 * QuickBooks does not take an income account on an invoice line: a line names an item, and the
 * item names the account. So the sync keeps one service item per connection, finds it by name or
 * creates it, and keeps its income account equal to the sales account chosen under Mapping.
 * Its id is kept on the connection, so a push normally costs no call for it.
 */
class ServiceItem
{
    /** Where the item is kept in the connection's provider state: `id`, `name` and `account`. */
    public const STATE_KEY = 'service_item';

    /** The longest item name QuickBooks takes. */
    public const NAME_LENGTH = 100;

    /** Account types QuickBooks accepts as an item's income account. */
    protected const INCOME_TYPES = ['income', 'other income'];

    public function __construct(protected QuickBooksClient $client)
    {
    }

    /**
     * The id of the item to put on invoice lines, creating or correcting it in QuickBooks when needed.
     *
     * @param AccountingMapping $salesAccount the sales account mapped for the connection
     */
    public function idFor(AccountingConnection $connection, AccountingMapping $salesAccount): string
    {
        $account = (string) $salesAccount->external_id;
        $name    = $this->name($connection);
        $state   = (array) $connection->state(self::STATE_KEY, []);

        if ($account === '') {
            throw AccountingSyncException::fixMapping('Choose a QuickBooks income account as the sales account under Mapping.', 'unmapped_sales_account');
        }

        if (!empty($state['id']) && ($state['name'] ?? null) === $name && ($state['account'] ?? null) === $account) {
            return (string) $state['id'];
        }

        $this->refuseAccountThatIsNotIncome($connection, $account);

        // The name or the sales account changed, or this is the first invoice: look at what
        // QuickBooks has, by the id that was kept and then by name.
        $item = !empty($state['id']) ? $this->read($connection, (string) $state['id']) : null;
        $item ??= $this->findByName($connection, $name);

        if ($item === null) {
            $item = $this->client->post($connection, 'item', [
                'Name'             => $name,
                'Type'             => 'Service',
                'IncomeAccountRef' => ['value' => $account],
            ])->entity('Item');
        } elseif ($this->needsUpdate($item, $name, $account)) {
            $item = $this->client->post($connection, 'item', [
                'Id'               => (string) $item['Id'],
                'SyncToken'        => (string) ($item['SyncToken'] ?? '0'),
                'sparse'           => true,
                'Name'             => $name,
                'Active'           => true,
                'IncomeAccountRef' => ['value' => $account],
            ])->entity('Item');
        }

        if (empty($item['Id'])) {
            throw new \RuntimeException('QuickBooks answered without the item it saved.');
        }

        $connection->rememberState(self::STATE_KEY, ['id' => (string) $item['Id'], 'name' => $name, 'account' => $account]);

        return (string) $item['Id'];
    }

    /**
     * Whether the item that was kept still exists in QuickBooks and is active. One read.
     */
    public function isUsable(AccountingConnection $connection): bool
    {
        $id = data_get($connection->state(self::STATE_KEY), 'id');

        if (empty($id)) {
            return false;
        }

        $item = $this->read($connection, (string) $id);

        return $item !== null && ($item['Active'] ?? true) !== false;
    }

    /**
     * Drop the kept id, so the next push looks the item up again (it was deleted in QuickBooks, say).
     */
    public function forget(AccountingConnection $connection): void
    {
        $connection->rememberState(self::STATE_KEY, null);
    }

    /**
     * The item's name: the connection's own when the user set one, else the instance's default.
     * QuickBooks uses a colon to separate an item from its parent, so a name cannot hold one.
     */
    public function name(AccountingConnection $connection): string
    {
        $name = trim((string) preg_replace('/[\s:]+/', ' ', (string) $connection->option('item_name', '')));

        if ($name === '') {
            $name = trim((string) preg_replace('/[\s:]+/', ' ', (string) config('quickbooks.item_name', ''))) ?: 'Fleetbase services';
        }

        return mb_substr($name, 0, self::NAME_LENGTH);
    }

    /**
     * @return array<string, mixed>|null null when QuickBooks no longer has the item
     */
    protected function read(AccountingConnection $connection, string $id): ?array
    {
        try {
            return $this->client->get($connection, 'item/' . rawurlencode($id))->entity('Item');
        } catch (QuickBooksRequestException $e) {
            if ($e->status === 404 || $e->hasFaultCode('610')) {
                return null;
            }

            throw $e;
        }
    }

    /**
     * The item with this name, active or not. One that is not sold as a line (a category, a
     * bundle) cannot be used, and its name cannot be given to another item either.
     *
     * @return array<string, mixed>|null
     */
    protected function findByName(AccountingConnection $connection, string $name): ?array
    {
        $items = $this->client->query($connection, 'select * from Item where Name = ' . QuickBooksClient::quote($name) . ' and Active in (true, false)')->rows('Item');

        foreach ($items as $item) {
            if (empty($item['Id']) || mb_strtolower(trim((string) ($item['Name'] ?? ''))) !== mb_strtolower($name)) {
                continue;
            }

            if (in_array($item['Type'] ?? 'Service', ['Category', 'Group'], true)) {
                throw AccountingSyncException::fixRecord("QuickBooks has a category or bundle named \"{$name}\", which cannot go on an invoice line. Choose another product or service name under Options, then retry.", 'item_not_usable');
            }

            return $item;
        }

        return null;
    }

    /**
     * @param array<string, mixed> $item the item as QuickBooks has it
     */
    protected function needsUpdate(array $item, string $name, string $account): bool
    {
        return ($item['Active'] ?? true) === false
            || (string) ($item['Name'] ?? '') !== $name
            || (string) data_get($item, 'IncomeAccountRef.value', '') !== $account;
    }

    /**
     * QuickBooks refuses an item whose income account is, say, a bank account, with a message
     * that does not say which setting to change. The cached list of accounts says what the
     * mapped account is, so the user is told before anything is sent. An account that is not in
     * the list (it was never fetched) is left for QuickBooks to judge.
     */
    protected function refuseAccountThatIsNotIncome(AccountingConnection $connection, string $account): void
    {
        try {
            $type = AccountingReference::query()
                ->where('connection_uuid', $connection->uuid)
                ->where('kind', ReferenceKind::ACCOUNT)
                ->where('external_id', $account)
                ->value('type');
        } catch (\Throwable) {
            return;
        }

        if (is_string($type) && $type !== '' && !in_array(strtolower($type), self::INCOME_TYPES, true)) {
            throw AccountingSyncException::fixMapping("The sales account chosen under Mapping is a {$type} account in QuickBooks, and invoices need an Income account. Choose an Income account.", 'sales_account_not_income');
        }
    }
}
