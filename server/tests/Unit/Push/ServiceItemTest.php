<?php

use Fleetbase\Ledger\Accounting\DTO\SyncError;
use Fleetbase\Ledger\Accounting\ReferenceKind;
use Fleetbase\Ledger\Models\AccountingMapping;
use Fleetbase\Ledger\Models\AccountingReference;
use Fleetbase\QuickBooks\Client\QuickBooksRequestException;
use Fleetbase\QuickBooks\Push\ServiceItem;
use Illuminate\Http\Client\Factory as HttpFactory;

beforeEach(function () {
    quickbooksDatabase();
});

function quickbooksSalesAccount(string $id = 'acc-sales'): AccountingMapping
{
    return (new AccountingMapping())->forceFill(['kind' => 'sales_account', 'local_key' => '', 'external_id' => $id]);
}

test('the item kept on the connection is used without asking QuickBooks', function () {
    $http       = quickbooksHttp();
    $connection = quickbooksCompany([], quickbooksItemState());

    expect((new ServiceItem(quickbooksClient($http)))->idFor($connection, quickbooksSalesAccount()))->toBe('item-9');
    $http->assertNothingSent();
});

test('without one, the item is created on the mapped account and kept', function () {
    $http = quickbooksApi([
        'GET query?query=select * from Item where Name = *' => quickbooksRows('Item', []),
        'POST item'                                         => quickbooksEntity('Item', ['Id' => '31', 'Name' => 'Fleetbase services', 'Type' => 'Service']),
    ]);
    $connection = quickbooksCompany();

    $id = (new ServiceItem(quickbooksClient($http)))->idFor($connection, quickbooksSalesAccount());

    expect($id)->toBe('31')
        ->and(quickbooksCalls($http))->toBe(["GET query?query=select * from Item where Name = 'Fleetbase services' and Active in (true, false)", 'POST item'])
        ->and(quickbooksSent($http, 1))->toBe(['Name' => 'Fleetbase services', 'Type' => 'Service', 'IncomeAccountRef' => ['value' => 'acc-sales']])
        ->and($connection->fresh()->state('service_item'))->toBe(['id' => '31', 'name' => 'Fleetbase services', 'account' => 'acc-sales']);
});

test('an item of that name already in QuickBooks is used, and corrected when its account differs or it is inactive', function () {
    $http = quickbooksApi([
        'GET query*'  => quickbooksRows('Item', [
            ['Id' => '7', 'Name' => 'Fleetbase Services Extra', 'Type' => 'Service'],
            ['Id' => '8', 'Name' => 'fleetbase services', 'Type' => 'Service', 'Active' => false, 'SyncToken' => '4', 'IncomeAccountRef' => ['value' => 'acc-old']],
        ]),
        'POST item' => quickbooksEntity('Item', ['Id' => '8', 'Name' => 'Fleetbase services']),
    ]);
    $connection = quickbooksCompany();

    $id = (new ServiceItem(quickbooksClient($http)))->idFor($connection, quickbooksSalesAccount());

    expect($id)->toBe('8')
        ->and(quickbooksSent($http, 1))->toBe([
            'Id'               => '8',
            'SyncToken'        => '4',
            'sparse'           => true,
            'Name'             => 'Fleetbase services',
            'Active'           => true,
            'IncomeAccountRef' => ['value' => 'acc-sales'],
        ]);
});

test('an item that already fits is linked without a write', function () {
    $http = quickbooksApi([
        'GET query*' => quickbooksRows('Item', [['Id' => '8', 'Name' => 'Fleetbase services', 'Type' => 'Service', 'Active' => true, 'IncomeAccountRef' => ['value' => 'acc-sales']]]),
    ]);

    expect((new ServiceItem(quickbooksClient($http)))->idFor(quickbooksCompany(), quickbooksSalesAccount()))->toBe('8')
        ->and(quickbooksCalls($http))->toHaveCount(1);
});

test('when the mapped sales account changes, the kept item is moved to it', function () {
    $http = quickbooksApi([
        'GET item/item-9' => quickbooksEntity('Item', ['Id' => 'item-9', 'Name' => 'Fleetbase services', 'SyncToken' => '2', 'IncomeAccountRef' => ['value' => 'acc-sales']]),
        'POST item'       => quickbooksEntity('Item', ['Id' => 'item-9']),
    ]);
    $connection = quickbooksCompany([], quickbooksItemState());

    (new ServiceItem(quickbooksClient($http)))->idFor($connection, quickbooksSalesAccount('acc-new'));

    expect(quickbooksSent($http, 1)['IncomeAccountRef'])->toBe(['value' => 'acc-new'])
        ->and($connection->state('service_item.account'))->toBe('acc-new');
});

test('a kept item that QuickBooks no longer has is looked for by name, then created', function () {
    $http = quickbooksApi([
        'GET item/item-9' => quickbooksRefusal('610', 'Object Not Found'),
        'GET query*'      => quickbooksRows('Item', []),
        'POST item'       => quickbooksEntity('Item', ['Id' => '40']),
    ]);
    $connection = quickbooksCompany([], quickbooksItemState('item-9', 'Old name'));

    expect((new ServiceItem(quickbooksClient($http)))->idFor($connection, quickbooksSalesAccount()))->toBe('40');
});

test('a category or bundle with the name cannot be used', function (string $type) {
    $http = quickbooksApi(['GET query*' => quickbooksRows('Item', [['Id' => '8', 'Name' => 'Fleetbase services', 'Type' => $type]])]);

    $error = quickbooksSyncError(fn () => (new ServiceItem(quickbooksClient($http)))->idFor(quickbooksCompany(), quickbooksSalesAccount()));

    expect($error->class)->toBe(SyncError::FIX_RECORD)->and($error->code)->toBe('item_not_usable');
})->with(['Category', 'Group']);

test('a sales account that QuickBooks lists as something other than income is refused before anything is sent', function () {
    $http       = quickbooksHttp();
    $connection = quickbooksCompany();
    AccountingReference::create(['company_uuid' => $connection->company_uuid, 'connection_uuid' => $connection->uuid, 'kind' => ReferenceKind::ACCOUNT, 'external_id' => 'acc-sales', 'name' => 'Checking', 'type' => 'Bank']);

    $error = quickbooksSyncError(fn () => (new ServiceItem(quickbooksClient($http)))->idFor($connection, quickbooksSalesAccount()));

    expect($error->class)->toBe(SyncError::FIX_MAPPING)
        ->and($error->code)->toBe('sales_account_not_income')
        ->and($error->message)->toContain('Bank account');
    $http->assertNothingSent();
});

test('an Other Income account is accepted', function () {
    $http       = quickbooksApi(['GET query*' => quickbooksRows('Item', []), 'POST item' => quickbooksEntity('Item', ['Id' => '5'])]);
    $connection = quickbooksCompany();
    AccountingReference::create(['company_uuid' => $connection->company_uuid, 'connection_uuid' => $connection->uuid, 'kind' => ReferenceKind::ACCOUNT, 'external_id' => 'acc-sales', 'name' => 'Fees', 'type' => 'Other Income']);

    expect((new ServiceItem(quickbooksClient($http)))->idFor($connection, quickbooksSalesAccount()))->toBe('5');
});

test('a sales account mapping without an account is refused', function () {
    $error = quickbooksSyncError(fn () => (new ServiceItem(quickbooksClient(quickbooksHttp())))->idFor(quickbooksCompany(), quickbooksSalesAccount('')));

    expect($error->class)->toBe(SyncError::FIX_MAPPING);
});

test('an answer without the item is an error, not a link to nothing', function () {
    $http = quickbooksApi(['GET query*' => quickbooksRows('Item', []), 'POST item' => quickbooksEntity('Item', [])]);

    expect(fn () => (new ServiceItem(quickbooksClient($http)))->idFor(quickbooksCompany(), quickbooksSalesAccount()))->toThrow(RuntimeException::class, 'without the item');
});

test('a failed read other than "not found" is not taken for a missing item', function () {
    $http = quickbooksApi(['GET item/item-9' => HttpFactory::response('', 503)]);

    expect(fn () => (new ServiceItem(quickbooksClient($http)))->idFor(quickbooksCompany([], quickbooksItemState('item-9', 'Old')), quickbooksSalesAccount()))->toThrow(QuickBooksRequestException::class);
});

test('the name is the connection\'s own, else the instance\'s, without what QuickBooks does not allow', function () {
    $items = new ServiceItem(quickbooksClient(quickbooksHttp()));

    expect($items->name(quickbooksConnection(['provider_options' => ['item_name' => '  Freight:  services ']])))->toBe('Freight services')
        ->and($items->name(quickbooksConnection(['provider_options' => ['item_name' => '']])))->toBe('Fleetbase services')
        ->and(mb_strlen($items->name(quickbooksConnection(['provider_options' => ['item_name' => str_repeat('x', 150)]]))))->toBe(100);

    config()->set('quickbooks.item_name', 'Logistics');
    expect($items->name(quickbooksConnection()))->toBe('Logistics');

    config()->set('quickbooks.item_name', ' : ');
    expect($items->name(quickbooksConnection()))->toBe('Fleetbase services');
});

test('whether the kept item can still be used is one read', function () {
    $active   = quickbooksApi(['GET item/item-9' => quickbooksEntity('Item', ['Id' => 'item-9', 'Active' => true])]);
    $inactive = quickbooksApi(['GET item/item-9' => quickbooksEntity('Item', ['Id' => 'item-9', 'Active' => false])]);
    $gone     = quickbooksApi(['GET item/item-9' => quickbooksRefusal('610', 'Object Not Found')]);
    $none     = quickbooksHttp();
    $kept     = fn () => quickbooksCompany([], quickbooksItemState());

    expect((new ServiceItem(quickbooksClient($active)))->isUsable($kept()))->toBeTrue()
        ->and((new ServiceItem(quickbooksClient($inactive)))->isUsable($kept()))->toBeFalse()
        ->and((new ServiceItem(quickbooksClient($gone)))->isUsable($kept()))->toBeFalse()
        ->and((new ServiceItem(quickbooksClient($none)))->isUsable(quickbooksCompany()))->toBeFalse();
    $none->assertNothingSent();
});

test('forgetting the item clears it from the connection', function () {
    $connection = quickbooksCompany([], quickbooksItemState());

    (new ServiceItem(quickbooksClient(quickbooksHttp())))->forget($connection);

    expect($connection->fresh()->state('service_item'))->toBeNull()
        ->and($connection->fresh()->state('profile'))->not->toBeNull();
});
