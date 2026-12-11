<?php

namespace Fleetbase\QuickBooks\Support;

use Fleetbase\Ledger\Models\AccountingLink;
use Fleetbase\QuickBooks\Auth\AppCredentials;

/**
 * Where a record opens in QuickBooks Online. The address is the same for every company (the
 * browser opens whichever company the user is signed in to), and differs for sandbox companies.
 */
class DeepLinks
{
    public function __construct(protected AppCredentials $credentials)
    {
    }

    public function invoice(string $invoiceId): string
    {
        return $this->credentials->appUrl() . '/app/invoice?txnId=' . rawurlencode($invoiceId);
    }

    public function customer(string $customerId): string
    {
        return $this->credentials->appUrl() . '/app/customerdetail?nameId=' . rawurlencode($customerId);
    }

    public function payment(string $paymentId): string
    {
        return $this->credentials->appUrl() . '/app/recvpayment?txnId=' . rawurlencode($paymentId);
    }

    /**
     * The address for a record Ledger has linked, or what was stored when it was linked.
     */
    public function forLink(AccountingLink $link): ?string
    {
        if (empty($link->external_id)) {
            return $link->external_url;
        }

        return match ($link->local_type) {
            AccountingLink::TYPE_INVOICE  => $this->invoice((string) $link->external_id),
            AccountingLink::TYPE_CUSTOMER => $this->customer((string) $link->external_id),
            AccountingLink::TYPE_PAYMENT  => $this->payment((string) $link->external_id),
            default                       => $link->external_url,
        };
    }
}
