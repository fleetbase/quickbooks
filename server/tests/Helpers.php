<?php

/*
 * What the tests share. Pest loads this file before any test (it is one of the files it looks
 * for in the test directory).
 */

use Carbon\CarbonImmutable;
use Fleetbase\Ledger\Accounting\MappingKind;
use Fleetbase\Ledger\Models\AccountingConnection;
use Fleetbase\Ledger\Models\AccountingCredential;
use Fleetbase\Ledger\Models\AccountingLink;
use Fleetbase\Ledger\Models\AccountingMapping;
use Fleetbase\Ledger\Models\Invoice;
use Fleetbase\Ledger\Models\InvoiceItem;
use Fleetbase\Ledger\Models\Transaction;
use Fleetbase\QuickBooks\Auth\AppCredentials;
use Fleetbase\QuickBooks\Client\QuickBooksClient;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository as CacheRepository;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Events\Dispatcher;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Str;

/** The id of the QuickBooks company (Intuit calls it the realm id) the test connections are for. */
const QUICKBOOKS_TEST_REALM = '4620816365000000001';

/** The addresses of the Accounting API, as the package's config has them. */
const QUICKBOOKS_TEST_API         = 'https://quickbooks.api.intuit.com';
const QUICKBOOKS_TEST_SANDBOX_API = 'https://sandbox-quickbooks.api.intuit.com';

/** Intuit's token endpoint, as the package's config has it. */
const QUICKBOOKS_TEST_TOKEN_URL = 'https://oauth.platform.intuit.com/oauth2/v1/tokens/bearer';

/*
 * The config repository is one object for the whole run, so every test starts from the
 * package's own values: no app keys (no environment is set), production, no redirect override.
 */
uses()->beforeEach(function () {
    config()->set('quickbooks', require dirname(__DIR__) . '/config/quickbooks.php');
    config()->set('fleetbase.console', ['host' => 'console.example.test', 'secure' => true]);
})->in('Unit');

/**
 * A plain record standing in for a Fleet-Ops contact or vendor.
 */
class QuickBooksTestCustomer extends Model
{
    protected $guarded = [];

    protected $primaryKey = 'uuid';

    public $incrementing = false;

    protected $keyType = 'string';
}

/**
 * An empty sqlite database with Ledger's accounting sync tables, made by Ledger's own
 * migrations so the tests follow whatever Ledger's schema is, and core's settings table.
 */
function quickbooksDatabase(): Capsule
{
    $container  = Container::getInstance();
    $capsule    = new Capsule($container);
    $dispatcher = new Dispatcher($container);

    $capsule->setEventDispatcher($dispatcher);
    Model::setEventDispatcher($dispatcher);
    Model::clearBootedModels();
    $capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''], 'testing');
    // Core's own models (settings) name the `mysql` connection: here it is the same database.
    $capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''], 'mysql');
    $capsule->setAsGlobal();
    $capsule->bootEloquent();
    $capsule->getDatabaseManager()->setDefaultConnection('testing');
    $capsule->getConnection('mysql')->setPdo($capsule->getConnection('testing')->getPdo());

    $container->instance('db', $capsule->getDatabaseManager());
    $container->bind('db.schema', fn () => $capsule->getConnection('testing')->getSchemaBuilder());
    Facade::clearResolvedInstance('db');
    Facade::clearResolvedInstance('db.schema');

    // Core's settings table, which Ledger reads for the public address of the API.
    $capsule->getConnection('testing')->getSchemaBuilder()->create('settings', function ($table) {
        $table->increments('id');
        $table->string('key')->unique();
        $table->text('value')->nullable();
    });

    $migrations = dirname((new ReflectionClass(AccountingConnection::class))->getFileName(), 3) . '/migrations';
    foreach (glob($migrations . '/*_create_ledger_accounting_*_table.php') as $migration) {
        (require $migration)->up();
    }

    return $capsule;
}

/**
 * A connection to a QuickBooks company, with a token, that is not saved anywhere. It carries the
 * company's profile as if it had just been read (a US company with automated sales tax, see
 * `quickbooksProfile()`), so a push makes no profile calls. Pass `'provider_state' => null`
 * for a connection whose profile was never read.
 *
 * @param array<string, mixed> $attributes
 * @param string|null          $accessToken null for a connection without a credential
 */
function quickbooksConnection(array $attributes = [], ?string $accessToken = 'access-token'): AccountingConnection
{
    $connection = new AccountingConnection();
    $connection->forceFill(array_merge([
        'uuid'           => (string) Str::uuid(),
        'company_uuid'   => 'company-1',
        'provider'       => 'quickbooks',
        'status'         => AccountingConnection::STATUS_CONNECTED,
        'external_id'    => QUICKBOOKS_TEST_REALM,
        'currency'       => 'USD',
        'provider_state' => quickbooksState(),
    ], $attributes));

    $credential = null;
    if ($accessToken !== null) {
        $credential = new AccountingCredential();
        $credential->forceFill(['uuid' => (string) Str::uuid(), 'kind' => AccountingCredential::KIND_TOKEN, 'access_token' => $accessToken, 'refresh_token' => 'refresh-token']);
    }
    $connection->setRelation('credential', $credential);

    return $connection;
}

/**
 * A company's profile as `ProfileReader` keeps it on the connection. By default a US company in
 * USD with automated sales tax, QuickBooks's own invoice numbers and one currency, read just now.
 * Combine the helpers below for anything else:
 *
 *     quickbooksProfile(quickbooksUsManualTax() + quickbooksCustomNumbers())
 *
 * @param array<string, mixed> $overrides
 *
 * @return array<string, mixed>
 */
function quickbooksProfile(array $overrides = []): array
{
    return array_merge([
        'name'                       => 'Acme Freight LLC',
        'country'                    => 'US',
        'home_currency'              => 'USD',
        'using_sales_tax'            => true,
        'automated_sales_tax'        => true,
        'custom_transaction_numbers' => false,
        'multi_currency'             => false,
        'fetched_at'                 => CarbonImmutable::now()->toIso8601String(),
    ], $overrides);
}

/**
 * A connection's provider state: the profile, and whatever else the test wants kept (the
 * service item, say).
 *
 * @param array<string, mixed> $profile overrides for `quickbooksProfile()`
 * @param array<string, mixed> $more    other keys of the state
 *
 * @return array<string, mixed>
 */
function quickbooksState(array $profile = [], array $more = []): array
{
    return array_merge(['profile' => quickbooksProfile($profile)], $more);
}

/** A US company whose sales tax QuickBooks calculates itself. */
function quickbooksUsAutomatedTax(): array
{
    return ['country' => 'US', 'home_currency' => 'USD', 'using_sales_tax' => true, 'automated_sales_tax' => true];
}

/** A US company with sales tax set up the old way: the invoice names one tax code. */
function quickbooksUsManualTax(): array
{
    return ['country' => 'US', 'home_currency' => 'USD', 'using_sales_tax' => true, 'automated_sales_tax' => false];
}

/** A company outside the US: every line names a tax code. */
function quickbooksNonUsTax(string $country = 'GB', string $currency = 'GBP'): array
{
    return ['country' => $country, 'home_currency' => $currency, 'using_sales_tax' => true, 'automated_sales_tax' => false];
}

/** A company where sales tax is not set up. */
function quickbooksNoSalesTax(string $country = 'US', string $currency = 'USD'): array
{
    return ['country' => $country, 'home_currency' => $currency, 'using_sales_tax' => false, 'automated_sales_tax' => false];
}

/** Custom transaction numbers on (QuickBooks takes Ledger's invoice number) or off. */
function quickbooksCustomNumbers(bool $on = true): array
{
    return ['custom_transaction_numbers' => $on];
}

function quickbooksMultiCurrency(bool $on = true): array
{
    return ['multi_currency' => $on];
}

/**
 * The service item as `ServiceItem` keeps it once it is set up, for the default mappings: with
 * it in the state a push makes no item calls.
 *
 * @return array<string, array<string, string>>
 */
function quickbooksItemState(string $id = 'item-9', string $name = 'Fleetbase services', string $account = 'acc-sales'): array
{
    return ['service_item' => ['id' => $id, 'name' => $name, 'account' => $account]];
}

/**
 * A connection saved in the test database, so mappings can be attached to it.
 *
 * @param array<string, mixed> $attributes
 */
function quickbooksSavedConnection(array $attributes = [], ?string $accessToken = 'access-token'): AccountingConnection
{
    $connection = quickbooksConnection($attributes, $accessToken);
    $credential = $connection->getRelation('credential');
    $connection->unsetRelation('credential');
    $connection->public_id ??= 'accounting_' . Str::random(8);
    $connection->save();
    $connection->setRelation('credential', $credential);

    return $connection;
}

/**
 * Choose what a connection maps to in QuickBooks.
 */
function quickbooksMap(AccountingConnection $connection, string $kind, string $localKey, ?string $externalId, ?string $externalCode = null): AccountingMapping
{
    return AccountingMapping::create([
        'company_uuid'    => $connection->company_uuid,
        'connection_uuid' => $connection->uuid,
        'kind'            => $kind,
        'local_key'       => $localKey,
        'external_id'     => $externalId,
        'external_code'   => $externalCode,
    ]);
}

/**
 * The mappings nearly every push needs: a sales account, a bank account and two tax codes.
 */
function quickbooksDefaultMappings(AccountingConnection $connection): void
{
    quickbooksMap($connection, MappingKind::SALES_ACCOUNT, '', 'acc-sales', 'Sales');
    quickbooksMap($connection, MappingKind::PAYMENT_ACCOUNT, '', 'acc-bank', 'Checking');
    quickbooksMap($connection, MappingKind::TAX_RATE, '0', 'tax-zero', 'Exempt');
    quickbooksMap($connection, MappingKind::TAX_RATE, '10', 'tax-ten', 'Standard');
}

/**
 * Have Ledger answer "nothing mapped" with null instead of an error, as it does for a provider
 * that says a connection needs no mapping of some kind (QuickBooks says so for tax codes when
 * the company has automated sales tax or none). This is how the tests reach the code that copes
 * with Ledger returning nothing. Returns a callback that puts things back.
 *
 * @param array<string, bool> $needs what the stand-in provider says it needs
 */
function quickbooksWithoutMappingNeeds(array $needs = ['sales_account' => false, 'payment_accounts' => false, 'tax_rates' => false]): Closure
{
    $provider = new class($needs) extends Fleetbase\Ledger\Accounting\AbstractAccountingProvider implements Fleetbase\Ledger\Accounting\Contracts\DescribesMappingNeeds {
        public function __construct(private array $needs)
        {
        }

        public function key(): string
        {
            return 'quickbooks';
        }

        public function label(): string
        {
            return 'QuickBooks';
        }

        public function authorizeUrl(string $state, string $redirectUri): string
        {
            return '';
        }

        public function handleCallback(array $query, string $redirectUri): Fleetbase\Ledger\Accounting\DTO\AuthorizationResult
        {
            throw new LogicException('Not used.');
        }

        public function refresh(AccountingCredential $credential): Fleetbase\Ledger\Accounting\DTO\TokenSet
        {
            throw new LogicException('Not used.');
        }

        public function mappingNeeds(AccountingConnection $connection): array
        {
            return $this->needs;
        }
    };

    $container = Container::getInstance();
    $registry  = new Fleetbase\Ledger\Accounting\AccountingProviderRegistry($container);
    $registry->register('quickbooks', $provider);
    $container->instance(Fleetbase\Ledger\Accounting\AccountingProviderRegistry::class, $registry);

    return fn () => $container->forgetInstance(Fleetbase\Ledger\Accounting\AccountingProviderRegistry::class);
}

/**
 * An HTTP client that fails the test if a call is made that the test did not expect.
 *
 * @param array<string, mixed>|callable $responses what `Http::fake()` takes
 */
function quickbooksHttp(array|callable $responses = []): HttpFactory
{
    $http = new HttpFactory();
    $http->preventStrayRequests();
    $http->fake($responses);

    return $http;
}

function quickbooksClient(HttpFactory $http, ?CacheRepository $cache = null): QuickBooksClient
{
    return new QuickBooksClient($http, $cache ?? new CacheRepository(new ArrayStore()), new AppCredentials());
}

/**
 * A fake QuickBooks Accounting API. Each key is a call as "METHOD path?query" (with `*` as a
 * wildcard, see `quickbooksCall()` for what a call looks like), each value what QuickBooks
 * answers: a body for a 200, a ready response, or a callback taking the request. The first key
 * that matches wins. A call the test did not list fails the test.
 *
 * @param array<string, mixed> $routes
 */
function quickbooksApi(array $routes): HttpFactory
{
    $http = new HttpFactory();
    $http->fake(function (Illuminate\Http\Client\Request $request) use ($routes) {
        $call = quickbooksCall($request);

        foreach ($routes as $pattern => $answer) {
            if (Str::is($pattern, $call)) {
                $answer = $answer instanceof Closure ? $answer($request) : $answer;

                return is_array($answer) ? HttpFactory::response($answer) : $answer;
            }
        }

        throw new LogicException("The test did not expect the QuickBooks call [{$call}].");
    });

    return $http;
}

/**
 * Answers for one route that differ from call to call: the first call gets the first answer,
 * and the last answer repeats.
 */
function quickbooksInTurn(mixed ...$answers): Closure
{
    $call = 0;

    return function (Illuminate\Http\Client\Request $request) use (&$call, $answers) {
        $answer = $answers[min($call++, count($answers) - 1)];

        return $answer instanceof Closure ? $answer($request) : $answer;
    };
}

/**
 * A request as "METHOD path?query", relative to the test company on QuickBooks's API (either
 * environment's address), with the query decoded:
 *
 *     GET invoice/145
 *     POST invoice?operation=void
 *     GET query?query=select * from Customer where DisplayName = 'Acme Freight Ltd'
 *
 * `minorversion` and `requestid` go on every call or every write, so they are left out here;
 * `quickbooksQuery()` reads them. A call to another company or another host keeps its full address.
 */
function quickbooksCall(Illuminate\Http\Client\Request $request): string
{
    $url   = $request->url();
    $path  = (string) strtok($url, '?');
    $query = quickbooksQuery($request);
    unset($query['minorversion'], $query['requestid']);

    foreach ([QUICKBOOKS_TEST_API, QUICKBOOKS_TEST_SANDBOX_API] as $api) {
        $base = $api . '/v3/company/' . QUICKBOOKS_TEST_REALM . '/';

        if (str_starts_with($path, $base)) {
            $path = substr($path, strlen($base));
            break;
        }
    }

    $pairs = [];
    foreach ($query as $key => $value) {
        $pairs[] = $key . '=' . $value;
    }

    return $request->method() . ' ' . rawurldecode($path) . ($pairs === [] ? '' : '?' . implode('&', $pairs));
}

/**
 * The query string of a request, decoded.
 *
 * @return array<string, string>
 */
function quickbooksQuery(Illuminate\Http\Client\Request $request): array
{
    parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

    return $query;
}

/**
 * The query string of the nth call a fake HTTP client saw, decoded.
 *
 * @return array<string, string>
 */
function quickbooksQueryOf(HttpFactory $http, int $index): array
{
    return quickbooksQuery($http->recorded()->values()[$index][0]);
}

/**
 * The calls a fake HTTP client saw, in order.
 *
 * @return string[]
 */
function quickbooksCalls(HttpFactory $http): array
{
    return $http->recorded()->map(fn (array $pair) => quickbooksCall($pair[0]))->all();
}

/**
 * The JSON body of the nth call a fake HTTP client saw.
 *
 * @return array<string, mixed>
 */
function quickbooksSent(HttpFactory $http, int $index): array
{
    return $http->recorded()->values()[$index][0]->data();
}

/**
 * A customer as an invoice has it.
 *
 * @param array<string, mixed> $attributes
 */
function quickbooksCustomer(array $attributes = []): QuickBooksTestCustomer
{
    $customer = new QuickBooksTestCustomer();
    $customer->forceFill(array_merge([
        'uuid'      => 'customer-1',
        'public_id' => 'contact_abc123',
        'name'      => 'Acme Freight Ltd',
        'email'     => 'accounts@acme.test',
        'phone'     => '+1 555 0100',
    ], $attributes));

    return $customer;
}

/**
 * An invoice with its lines, not saved anywhere.
 *
 * @param array<string, mixed>             $attributes
 * @param array<int, array<string, mixed>> $items      each a line's attributes; one 100.00 line taxed at 10% by default
 */
function quickbooksInvoice(array $attributes = [], ?array $items = null): Invoice
{
    $items ??= [['uuid' => 'item-1', 'description' => 'Delivery', 'quantity' => 2, 'unit_price' => 5000, 'amount' => 10000, 'tax_rate' => 10, 'tax_amount' => 1000]];

    $invoice = new Invoice();
    $invoice->forceFill(array_merge([
        'uuid'         => 'invoice-1',
        'public_id'    => 'invoice_abc123',
        'company_uuid' => 'company-1',
        'number'       => 'INV-0001',
        'date'         => '2026-12-01',
        'due_date'     => '2026-12-31',
        'currency'     => 'USD',
        'subtotal'     => 10000,
        'tax'          => 1000,
        'total_amount' => 11000,
        'status'       => 'sent',
    ], $attributes));

    $invoice->setRelation('items', collect($items)->map(function (array $item) {
        $line = new InvoiceItem();
        $line->forceFill($item);

        return $line;
    }));
    $invoice->setRelation('customer', quickbooksCustomer());
    $invoice->setRelation('order', null);

    return $invoice;
}

/**
 * A payment taken in Ledger, not saved anywhere.
 *
 * @param array<string, mixed> $attributes
 */
function quickbooksPayment(array $attributes = []): Transaction
{
    $payment = new Transaction();
    $payment->forceFill(array_merge([
        'uuid'           => 'transaction-1',
        'public_id'      => 'transaction_abc123',
        'amount'         => 11000,
        'currency'       => 'USD',
        'payment_method' => 'bank_transfer',
        'settled_at'     => '2026-12-05 10:00:00',
    ], $attributes));

    return $payment;
}

/**
 * A record's link to its QuickBooks record, not saved anywhere.
 *
 * @param array<string, mixed> $attributes
 */
function quickbooksLink(array $attributes = []): AccountingLink
{
    $link = new AccountingLink();
    $link->forceFill(array_merge([
        'local_type'  => AccountingLink::TYPE_INVOICE,
        'local_uuid'  => 'invoice-1',
        'external_id' => '145',
        'state'       => AccountingLink::STATE_SYNCED,
    ], $attributes));

    return $link;
}

/**
 * The body QuickBooks answers a refused call with: a `Fault` holding one error.
 *
 * @return array<string, mixed>
 */
function quickbooksFault(string $code, string $message = '', string $detail = '', string $type = 'ValidationFault', string $element = ''): array
{
    return [
        'Fault' => [
            'Error' => [['Message' => $message, 'Detail' => $detail, 'code' => $code, 'element' => $element]],
            'type'  => $type,
        ],
        'time' => '2026-12-11T02:00:00.000-08:00',
    ];
}

/**
 * A refused call as the fake API answers it: the fault with QuickBooks's status for it (400 for
 * nearly everything it refuses).
 */
function quickbooksRefusal(string $code, string $message = '', string $detail = '', int $status = 400, array $headers = []): GuzzleHttp\Promise\PromiseInterface
{
    return HttpFactory::response(quickbooksFault($code, $message, $detail), $status, $headers);
}

/**
 * A job of Ledger's queue, for running a callback the way the queue runs a push:
 * `AccountingSync::during(quickbooksJob(), 'key', fn () => ...)`.
 *
 * @param array<string, mixed> $attributes
 */
function quickbooksJob(array $attributes = []): Fleetbase\Ledger\Models\AccountingSyncJob
{
    $job = new Fleetbase\Ledger\Models\AccountingSyncJob();
    $job->forceFill(array_merge(['uuid' => 'job-1', 'action' => 'push_invoice', 'local_type' => AccountingLink::TYPE_INVOICE, 'local_uuid' => 'invoice-1'], $attributes));

    return $job;
}

/**
 * Run a call that must refuse with an `AccountingSyncException`, and return the error it carried.
 * Fails the test when the call succeeds or throws anything else.
 */
function quickbooksSyncError(Closure $call): Fleetbase\Ledger\Accounting\DTO\SyncError
{
    try {
        $call();
    } catch (Fleetbase\Ledger\Accounting\AccountingSyncException $e) {
        return $e->error;
    }

    throw new LogicException('The call was expected to throw an AccountingSyncException and did not.');
}

/**
 * A connection saved in the test database, with the given company profile and provider state.
 *
 * @param array<string, mixed> $profile what differs from the default profile (a US company with automated sales tax)
 * @param array<string, mixed> $state   more provider state (`quickbooksItemState()`, say)
 */
function quickbooksCompany(array $profile = [], array $state = [], array $attributes = []): AccountingConnection
{
    // Ledger keeps one connection per company and provider, so each gets a company of its own.
    return quickbooksSavedConnection(array_merge(['company_uuid' => 'company-' . Str::random(8), 'provider_state' => quickbooksState($profile, $state)], $attributes));
}

/**
 * Every collaborator a pusher needs, on one fake QuickBooks.
 *
 * @return array{client: QuickBooksClient, items: Fleetbase\QuickBooks\Push\ServiceItem, profiles: Fleetbase\QuickBooks\Reference\ProfileReader, links: Fleetbase\QuickBooks\Support\DeepLinks}
 */
function quickbooksParts(HttpFactory $http): array
{
    $client = quickbooksClient($http);

    return [
        'client'   => $client,
        'items'    => new Fleetbase\QuickBooks\Push\ServiceItem($client),
        'profiles' => new Fleetbase\QuickBooks\Reference\ProfileReader($client),
        'links'    => new Fleetbase\QuickBooks\Support\DeepLinks(new AppCredentials()),
    ];
}

/**
 * A QuickBooks record as the API returns it, wrapped under its type with the time QuickBooks adds.
 *
 * @param array<string, mixed> $record
 *
 * @return array<string, mixed>
 */
function quickbooksEntity(string $type, array $record): array
{
    return [$type => $record, 'time' => '2026-12-11T02:00:00.000-08:00'];
}

/**
 * The answer to a query.
 *
 * @param array<int, array<string, mixed>> $rows
 *
 * @return array<string, mixed>
 */
function quickbooksRows(string $type, array $rows): array
{
    return ['QueryResponse' => $rows === [] ? [] : [$type => $rows, 'startPosition' => 1, 'maxResults' => count($rows)], 'time' => '2026-12-11T02:00:00.000-08:00'];
}
