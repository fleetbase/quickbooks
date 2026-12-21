<?php

namespace Fleetbase\QuickBooks;

use Fleetbase\Ledger\Accounting\Capability;
use Fleetbase\Ledger\Accounting\Contracts\ReceivesWebhooks;
use Fleetbase\Ledger\Models\AccountingConnection;
use Fleetbase\QuickBooks\Auth\AppCredentials;
use Fleetbase\QuickBooks\Auth\QuickBooksOAuth;
use Fleetbase\QuickBooks\Pull\PaymentReader;
use Fleetbase\QuickBooks\Push\CustomerPusher;
use Fleetbase\QuickBooks\Push\InvoicePusher;
use Fleetbase\QuickBooks\Push\PaymentPusher;
use Fleetbase\QuickBooks\Reference\ProfileReader;
use Fleetbase\QuickBooks\Reference\ReferenceFetcher;
use Fleetbase\QuickBooks\Support\DeepLinks;
use Fleetbase\QuickBooks\Support\IntuitWebhook;
use Fleetbase\QuickBooks\Support\QuickBooksErrorClassifier;
use Illuminate\Http\Request;

/**
 * QuickBooks Online on a Ledger that takes webhooks: payments recorded in QuickBooks are read back
 * when Intuit says they changed, instead of every company being polled around the clock.
 *
 * It is registered in place of `QuickBooksProvider` only when Ledger has `ReceivesWebhooks`, so
 * the extension still loads on an older Ledger. Payments are only pulled once the instance has
 * the Intuit app's webhook verifier token; until then it behaves exactly like its parent.
 */
class QuickBooksWebhookProvider extends QuickBooksProvider implements ReceivesWebhooks
{
    public function __construct(
        AppCredentials $credentials,
        QuickBooksOAuth $oauth,
        CustomerPusher $customers,
        InvoicePusher $invoices,
        PaymentPusher $payments,
        ReferenceFetcher $reference,
        ProfileReader $profiles,
        QuickBooksErrorClassifier $classifier,
        DeepLinks $links,
        protected PaymentReader $reader,
    ) {
        parent::__construct($credentials, $oauth, $customers, $invoices, $payments, $reference, $profiles, $classifier, $links);
    }

    public function capabilities(): array
    {
        return array_merge(parent::capabilities(), [Capability::PULL_PAYMENTS => $this->webhookReady()]);
    }

    public function credentialFields(): array
    {
        return array_merge(parent::credentialFields(), [
            ['key' => 'webhook_verifier_token', 'label' => 'Webhook verifier token', 'secret' => true, 'help' => 'From the Webhooks page of your app in the Intuit developer portal. With it, payments recorded in QuickBooks are read back into Ledger.'],
        ]);
    }

    public function webhookReady(): bool
    {
        return $this->credentials->webhookVerifierToken() !== null;
    }

    public function verifyWebhook(Request $request): bool
    {
        return IntuitWebhook::verifies((string) $request->getContent(), $request->headers->get(IntuitWebhook::SIGNATURE_HEADER), $this->credentials->webhookVerifierToken());
    }

    /**
     * @return array<int, string>
     */
    public function webhookTenants(Request $request): array
    {
        return IntuitWebhook::paymentRealms((string) $request->getContent());
    }

    public function pullPayments(AccountingConnection $connection, ?\DateTimeInterface $since = null): array
    {
        return $this->reader->read($connection, $since);
    }
}
