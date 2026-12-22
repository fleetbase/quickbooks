<?php

namespace Fleetbase\QuickBooks;

use Fleetbase\Ledger\Accounting\AbstractAccountingProvider;
use Fleetbase\Ledger\Accounting\AccountingSyncException;
use Fleetbase\Ledger\Accounting\Capability;
use Fleetbase\Ledger\Accounting\Contracts\DescribesCredentialSource;
use Fleetbase\Ledger\Accounting\Contracts\DescribesMappingNeeds;
use Fleetbase\Ledger\Accounting\DTO\AuthorizationResult;
use Fleetbase\Ledger\Accounting\DTO\PushResult;
use Fleetbase\Ledger\Accounting\DTO\SyncError;
use Fleetbase\Ledger\Accounting\DTO\TokenSet;
use Fleetbase\Ledger\Models\AccountingConnection;
use Fleetbase\Ledger\Models\AccountingCredential;
use Fleetbase\Ledger\Models\AccountingLink;
use Fleetbase\Ledger\Models\Invoice;
use Fleetbase\Ledger\Models\Transaction;
use Fleetbase\QuickBooks\Auth\AppCredentials;
use Fleetbase\QuickBooks\Auth\QuickBooksOAuth;
use Fleetbase\QuickBooks\Client\QuickBooksRequestException;
use Fleetbase\QuickBooks\Push\CustomerPusher;
use Fleetbase\QuickBooks\Push\InvoicePusher;
use Fleetbase\QuickBooks\Push\PaymentPusher;
use Fleetbase\QuickBooks\Reference\ProfileReader;
use Fleetbase\QuickBooks\Reference\ReferenceFetcher;
use Fleetbase\QuickBooks\Support\DeepLinks;
use Fleetbase\QuickBooks\Support\QuickBooksErrorClassifier;
use Illuminate\Database\Eloquent\Model;

/**
 * QuickBooks Online as a provider for Ledger's accounting sync.
 *
 * Ledger owns the connection, the queue, the mappings and the log. This class answers its
 * questions about QuickBooks and hands the work to the classes that know each part: OAuth,
 * the three pushers, the reference lists and the error classifier.
 *
 * Version 1 sends customers, invoices and payments to QuickBooks. It does not read payments
 * back from QuickBooks: reads are what Intuit meters, so every company is not polled around the
 * clock. On a Ledger that takes webhooks, `QuickBooksWebhookProvider` reads them back when Intuit
 * says they changed.
 */
class QuickBooksProvider extends AbstractAccountingProvider implements DescribesMappingNeeds, DescribesCredentialSource
{
    public const KEY = 'quickbooks';

    public function __construct(
        protected AppCredentials $credentials,
        protected QuickBooksOAuth $oauth,
        protected CustomerPusher $customers,
        protected InvoicePusher $invoices,
        protected PaymentPusher $payments,
        protected ReferenceFetcher $reference,
        protected ProfileReader $profiles,
        protected QuickBooksErrorClassifier $classifier,
        protected DeepLinks $links,
    ) {
    }

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return 'QuickBooks Online';
    }

    public function capabilities(): array
    {
        return [
            Capability::PUSH_CONTACTS     => true,
            Capability::PUSH_INVOICES     => true,
            Capability::UPDATE_INVOICES   => true,
            Capability::VOID_INVOICES     => true,
            Capability::PUSH_PAYMENTS     => true,
            Capability::PULL_PAYMENTS     => false,
            // One authorisation covers exactly one QuickBooks company.
            Capability::MULTIPLE_TENANTS  => false,
            Capability::ADMIN_CREDENTIALS => true,
        ];
    }

    public function credentialFields(): array
    {
        return [
            ['key' => 'client_id', 'label' => 'Client ID', 'help' => 'From the Keys and credentials page of your app in the Intuit developer portal.'],
            ['key' => 'client_secret', 'label' => 'Client secret', 'secret' => true, 'help' => 'Shown next to the client ID. Use the pair that matches the environment below.'],
            ['key' => 'environment', 'label' => 'Environment', 'help' => 'production for real companies, sandbox for the development keys and sandbox companies.'],
        ];
    }

    public function isConfigured(): bool
    {
        return $this->credentials->configured();
    }

    public function credentialSource(): string
    {
        return $this->credentials->source();
    }

    /**
     * A US company with automated sales tax, and any company without sales tax, has no tax
     * codes to match. Until the company's profile has been read, tax codes are asked for.
     */
    public function mappingNeeds(AccountingConnection $connection): array
    {
        try {
            $profile = $this->profiles->stored($connection) ?? $this->profiles->current($connection);
        } catch (\Throwable) {
            return ['sales_account' => true, 'payment_accounts' => true, 'tax_rates' => true];
        }

        return ['sales_account' => true, 'payment_accounts' => true, 'tax_rates' => $profile->needsTaxMapping()];
    }

    public function authorizeUrl(string $state, string $redirectUri): string
    {
        return $this->oauth->authorizeUrl($state, $redirectUri);
    }

    public function handleCallback(array $query, string $redirectUri): AuthorizationResult
    {
        if (!empty($query['error'])) {
            throw new \RuntimeException($query['error'] === 'access_denied' ? 'QuickBooks was not connected: the request was declined in QuickBooks.' : 'QuickBooks did not complete the connection (' . $query['error'] . ').');
        }

        if (empty($query['code']) || !is_string($query['code'])) {
            throw new \RuntimeException('QuickBooks returned without an authorisation code. Start the connection again.');
        }

        // Intuit names the company the user picked next to the code.
        if (empty($query['realmId']) || !is_scalar($query['realmId'])) {
            throw new \RuntimeException('QuickBooks returned without saying which company was connected. Start the connection again and choose a company.');
        }

        $tokens = $this->oauth->exchangeCode($query['code'], $redirectUri);

        return new AuthorizationResult($tokens, [$this->oauth->describeCompany($tokens->accessToken, (string) $query['realmId'])]);
    }

    public function refresh(AccountingCredential $credential): TokenSet
    {
        if (empty($credential->refresh_token)) {
            throw AccountingSyncException::reauthorise('The QuickBooks connection has no refresh token. Reconnect QuickBooks to carry on.', 'no_refresh_token');
        }

        try {
            return $this->oauth->refresh((string) $credential->refresh_token);
        } catch (QuickBooksRequestException $e) {
            // Wrong app keys are the instance's problem, not this connection's: every
            // connection would be told to reconnect for nothing.
            if ($e->oauthError() === 'invalid_client') {
                throw new AccountingSyncException(new SyncError(SyncError::RETRY, "Intuit did not accept this instance's app keys. An administrator has to check them under Admin, QuickBooks Online.", 'invalid_client', null, $e->status, $e->body, $e->transactionId), $e);
            }

            // `invalid_grant` (or a bare 400 or 401) is a refusal of this connection's token.
            // Anything else (over the limit, down) is left to the classifier, which waits or
            // retries instead of asking the user to reconnect.
            if ($e->oauthError() === 'invalid_grant' || in_array($e->status, [400, 401], true)) {
                throw new AccountingSyncException(new SyncError(SyncError::REAUTHORISE, 'QuickBooks no longer accepts this connection: it was not used for 100 days, reached its five-year limit, or was disconnected in QuickBooks. Reconnect QuickBooks to carry on; held records resume by themselves.', 'refresh_refused', null, $e->status, $e->body, $e->transactionId), $e);
            }

            throw $e;
        }
    }

    /**
     * Tell Intuit to forget the connection. Ledger disconnects on its side whatever happens
     * here, so a failure (the token was already revoked from QuickBooks, say) is let go.
     */
    public function disconnect(AccountingConnection $connection): void
    {
        $token = $connection->credential?->refresh_token ?: $connection->credential?->access_token;

        if (empty($token) || !$this->credentials->configured()) {
            return;
        }

        try {
            $this->oauth->revoke((string) $token);
        } catch (\Throwable) {
        }
    }

    public function fetchReferenceData(AccountingConnection $connection, string $kind): array
    {
        return $this->reference->fetch($connection, $kind);
    }

    public function pushContact(AccountingConnection $connection, Model $customer, ?AccountingLink $link = null): PushResult
    {
        return $this->customers->push($connection, $customer, $link);
    }

    public function pushInvoice(AccountingConnection $connection, Invoice $invoice, AccountingLink $contact, ?AccountingLink $link = null): PushResult
    {
        return $this->invoices->push($connection, $invoice, $contact, $link);
    }

    public function voidInvoice(AccountingConnection $connection, Invoice $invoice, AccountingLink $link): PushResult
    {
        return $this->invoices->void($connection, $invoice, $link);
    }

    public function pushPayment(AccountingConnection $connection, Transaction $payment, Invoice $invoice, AccountingLink $invoiceLink): PushResult
    {
        return $this->payments->push($connection, $payment, $invoice, $invoiceLink);
    }

    public function classify(\Throwable $exception): SyncError
    {
        return $this->classifier->classify($exception);
    }

    public function deepLink(AccountingConnection $connection, AccountingLink $link): ?string
    {
        return $this->links->forLink($link);
    }
}
