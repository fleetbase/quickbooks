<?php

use Carbon\Carbon;
use Fleetbase\Ledger\Accounting\AccountingCredentials;
use Fleetbase\Ledger\Accounting\Capability;
use Fleetbase\Ledger\Accounting\Contracts\ReceivesWebhooks;
use Fleetbase\QuickBooks\Auth\AppCredentials;
use Fleetbase\QuickBooks\Auth\QuickBooksOAuth;
use Fleetbase\QuickBooks\Mappers\CustomerMapper;
use Fleetbase\QuickBooks\Mappers\InvoiceMapper;
use Fleetbase\QuickBooks\Mappers\PaymentMapper;
use Fleetbase\QuickBooks\Pull\PaymentReader;
use Fleetbase\QuickBooks\Push\CustomerPusher;
use Fleetbase\QuickBooks\Push\InvoicePusher;
use Fleetbase\QuickBooks\Push\PaymentPusher;
use Fleetbase\QuickBooks\QuickBooksWebhookProvider;
use Fleetbase\QuickBooks\Reference\ReferenceFetcher;
use Fleetbase\QuickBooks\Support\QuickBooksErrorClassifier;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Request;

beforeEach(function () {
    quickbooksDatabase();
    config()->set('quickbooks.client_id', 'client-id');
    config()->set('quickbooks.client_secret', 'client-secret');
});

function quickbooksWebhookProvider(HttpFactory $http): QuickBooksWebhookProvider
{
    $parts       = quickbooksParts($http);
    $credentials = new AppCredentials();

    return new QuickBooksWebhookProvider(
        $credentials,
        new QuickBooksOAuth($http, $credentials),
        new CustomerPusher($parts['client'], new CustomerMapper(), $parts['links'], $parts['profiles']),
        new InvoicePusher($parts['client'], new InvoiceMapper(), $parts['items'], $parts['profiles'], $parts['links']),
        new PaymentPusher($parts['client'], new PaymentMapper(), $parts['profiles'], $parts['links']),
        new ReferenceFetcher($parts['client'], $parts['profiles']),
        $parts['profiles'],
        new QuickBooksErrorClassifier(),
        $parts['links'],
        new PaymentReader($parts['client'], $parts['profiles']),
    );
}

function quickbooksWebhookRequest(string $body, ?string $signature): Request
{
    $server = $signature === null ? [] : ['HTTP_INTUIT_SIGNATURE' => $signature];

    return Request::create('/ledger/accounting/quickbooks/webhook', 'POST', [], [], [], $server, $body);
}

test('payments are pulled only once the webhook verifier token is set', function () {
    $provider = quickbooksWebhookProvider(quickbooksHttp());

    expect($provider)->toBeInstanceOf(ReceivesWebhooks::class)
        ->and($provider->webhookReady())->toBeFalse()
        ->and($provider->capabilities()[Capability::PULL_PAYMENTS])->toBeFalse()
        ->and($provider->capabilities()[Capability::PUSH_PAYMENTS])->toBeTrue();

    config()->set('quickbooks.webhook_verifier_token', 'verifier-token');

    expect($provider->webhookReady())->toBeTrue()
        ->and($provider->capabilities()[Capability::PULL_PAYMENTS])->toBeTrue();
});

test('an administrator can also enter the webhook verifier token, which is kept secret', function () {
    $fields = quickbooksWebhookProvider(quickbooksHttp())->credentialFields();

    expect(array_column($fields, 'key'))->toBe(['client_id', 'client_secret', 'environment', 'webhook_verifier_token'])
        ->and($fields[3]['secret'])->toBeTrue();

    // Ledger keeps what is entered under the fields the provider names, the token masked.
    config()->set('quickbooks.client_id', null);
    AccountingCredentials::saveApp('quickbooks', ['client_id' => 'saved-id', 'client_secret' => 'saved-secret', 'webhook_verifier_token' => 'saved-token'], $fields);

    expect((new AppCredentials())->webhookVerifierToken())->toBe('saved-token');
});

test('a webhook is genuine only when signed with the verifier token', function () {
    config()->set('quickbooks.webhook_verifier_token', 'verifier-token');
    $provider = quickbooksWebhookProvider(quickbooksHttp());
    $body     = '[{"type":"qbo.payment.created.v1","intuitaccountid":"9341"}]';

    expect($provider->verifyWebhook(quickbooksWebhookRequest($body, base64_encode(hash_hmac('sha256', $body, 'verifier-token', true)))))->toBeTrue()
        ->and($provider->verifyWebhook(quickbooksWebhookRequest($body, base64_encode(hash_hmac('sha256', $body, 'another', true)))))->toBeFalse()
        ->and($provider->verifyWebhook(quickbooksWebhookRequest($body, null)))->toBeFalse();

    config()->set('quickbooks.webhook_verifier_token', null);

    expect($provider->verifyWebhook(quickbooksWebhookRequest($body, base64_encode(hash_hmac('sha256', $body, '', true)))))->toBeFalse();
});

test('a webhook names the companies whose payments changed', function () {
    $body = '[{"type":"qbo.payment.created.v1","intuitaccountid":"9341"},{"type":"qbo.customer.updated.v1","intuitaccountid":"9342"}]';

    expect(quickbooksWebhookProvider(quickbooksHttp())->webhookTenants(quickbooksWebhookRequest($body, 'any')))->toBe(['9341']);
});

test('a pull reads the payments that changed since the time Ledger gives', function () {
    Carbon::setTestNow('2026-12-21 12:00:00');
    $http = quickbooksApi(['GET cdc*' => ['CDCResponse' => [['QueryResponse' => [['Payment' => [['Id' => '300', 'TotalAmt' => 5, 'Line' => [['Amount' => 5, 'LinkedTxn' => [['TxnId' => '145', 'TxnType' => 'Invoice']]]]]]]]]]]]);

    $payments = quickbooksWebhookProvider($http)->pullPayments(quickbooksCompany(), Carbon::parse('2026-12-21 11:00:00'));

    expect(array_map(fn ($payment) => [$payment->externalId, $payment->amount], $payments))->toBe([['300:145', 500]])
        ->and(quickbooksCalls($http))->toBe(['GET cdc?entities=Payment&changedSince=2026-12-21T11:00:00+00:00']);
    Carbon::setTestNow();
});
