<?php

namespace Fleetbase\QuickBooks\Support;

use Carbon\CarbonImmutable;
use Fleetbase\Ledger\Accounting\AccountingSyncException;
use Fleetbase\Ledger\Accounting\DTO\SyncError;
use Fleetbase\QuickBooks\Client\QuickBooksRequestException;
use Fleetbase\QuickBooks\Client\QuickBooksThrottledException;
use Illuminate\Http\Client\ConnectionException;

/**
 * Says what kind of failure an exception is, so Ledger's queue knows what to do next: try again,
 * wait, ask the user to reconnect, to fix a mapping or to fix the record, or give up.
 *
 * QuickBooks answers a refused call with a `Fault` whose errors carry a numeric code. The codes
 * below are the ones a sync of customers, invoices and payments meets; anything else that
 * QuickBooks refuses is shown to the user in QuickBooks's own words.
 */
class QuickBooksErrorClassifier
{
    /**
     * What a fault code means: class, Ledger's code, and the message. `:detail` is replaced by
     * what QuickBooks said, and `:field` by the field it named, in brackets, or by nothing.
     *
     * @var array<int, array{0: string, 1: string, 2: string}>
     */
    protected const FAULT_CODES = [
        5010 => [SyncError::RETRY, 'stale_object', 'The record changed in QuickBooks while it was being sent. Ledger will try again by itself.'],
        610  => [SyncError::FIX_RECORD, SyncError::CODE_DELETED_THERE, 'QuickBooks could not find this record. It was deleted there, or made inactive.'],
        2500 => [SyncError::FIX_MAPPING, 'invalid_reference', 'QuickBooks no longer has an account, tax code or item this connection is mapped to (:detail). Refresh the lists under Mapping and choose again.'],
        6140 => [SyncError::FIX_RECORD, 'duplicate_number', 'QuickBooks already has an invoice with this number. Change the invoice number in Ledger, or the one in QuickBooks, then retry.'],
        6240 => [SyncError::FIX_RECORD, 'duplicate_name', 'QuickBooks already has a customer, vendor or employee with this name, and names are unique across all three (inactive ones included). Rename one of them, then retry.'],
        6200 => [SyncError::FIX_RECORD, 'period_locked', "The record's date is in a period that is closed in QuickBooks. Change the closing date in QuickBooks, or the date in Ledger, then retry."],
        6210 => [SyncError::FIX_RECORD, 'period_locked', "The record's date is in a period that is closed in QuickBooks. Change the closing date in QuickBooks, or the date in Ledger, then retry."],
        6540 => [SyncError::FIX_RECORD, SyncError::CODE_LOCKED_THERE, 'The payment was already deposited in QuickBooks, so QuickBooks no longer accepts changes to it.'],
        6190 => [SyncError::REAUTHORISE, 'subscription_ended', "The QuickBooks company's subscription has ended or is suspended, so it accepts no changes. Renew it in QuickBooks, then reconnect."],
        6000 => [SyncError::FIX_RECORD, 'rejected', 'QuickBooks did not accept this record: :detail'],
        2050 => [SyncError::FIX_RECORD, 'too_long', 'A value on this record:field is longer than QuickBooks accepts (:detail). Shorten it in Ledger, then retry.'],
        2010 => [SyncError::FIX_RECORD, 'invalid_property', 'QuickBooks did not accept a value on this record:field (:detail). Check its names, dates and amounts, then retry.'],
    ];

    public function classify(\Throwable $exception): SyncError
    {
        if ($exception instanceof AccountingSyncException) {
            return $exception->error;
        }

        if ($exception instanceof QuickBooksThrottledException) {
            return new SyncError(SyncError::WAIT, $this->limitMessage($exception->retryAt), 'rate_limit', $exception->retryAt);
        }

        if ($exception instanceof ConnectionException) {
            return SyncError::retry('QuickBooks could not be reached, or took too long to answer. Ledger will try again by itself.', 'network');
        }

        if ($exception instanceof QuickBooksRequestException) {
            return $this->classifyResponse($exception);
        }

        return SyncError::retry($exception->getMessage() ?: class_basename($exception), 'unexpected');
    }

    protected function classifyResponse(QuickBooksRequestException $exception): SyncError
    {
        $status  = $exception->status;
        $retryAt = null;

        // The status first: a token endpoint that is over its limit or down also names an
        // `error`, and that is no reason to ask anyone to reconnect.
        if ($status === 429) {
            $retryAt                  = CarbonImmutable::now()->addSeconds(RetryAfter::seconds($exception->header('Retry-After')));
            [$class, $code, $message] = [SyncError::WAIT, 'rate_limit', $this->limitMessage($retryAt)];
        } elseif ($status >= 500) {
            [$class, $code, $message] = [SyncError::RETRY, 'unavailable', 'QuickBooks is unavailable right now. Ledger will try again by itself.'];
        } elseif ($exception->oauthError() !== null) {
            // An answer from the token endpoint.
            [$class, $code, $message] = $exception->oauthError() === 'invalid_client'
                ? [SyncError::RETRY, 'invalid_client', "Intuit did not accept this instance's app keys. An administrator has to check them under Admin, QuickBooks Online."]
                : [SyncError::REAUTHORISE, 'refresh_refused', 'QuickBooks no longer accepts this connection: it expired or was disconnected in QuickBooks. Reconnect QuickBooks to carry on; held records resume by themselves.'];
        } elseif ($status === 401) {
            [$class, $code, $message] = [SyncError::REAUTHORISE, 'unauthorised', "QuickBooks no longer accepts this connection's access: it expired or was disconnected in QuickBooks. Reconnect QuickBooks to carry on; held records resume by themselves."];
        } elseif ($status === 403) {
            [$class, $code, $message] = [SyncError::REAUTHORISE, 'forbidden', 'QuickBooks refused access to this company. The person who connected it may no longer be an admin there, or the company was disconnected. Reconnect QuickBooks to carry on.'];
        } else {
            [$class, $code, $message] = $this->rejected($exception);
        }

        return new SyncError($class, $message, $code, $retryAt, $status, $exception->body, $exception->transactionId);
    }

    /**
     * QuickBooks understood the call and refused it.
     *
     * @return array{0: string, 1: string, 2: string}
     */
    protected function rejected(QuickBooksRequestException $exception): array
    {
        $faults = $exception->faults();
        $detail = $this->detail($faults);

        foreach ($faults as $fault) {
            if (ctype_digit($fault['code']) && isset(self::FAULT_CODES[(int) $fault['code']])) {
                [$class, $code, $message] = self::FAULT_CODES[(int) $fault['code']];
                $said                     = $fault['detail'] ?: $fault['message'];

                // A currency QuickBooks cannot use comes back as a plain business error.
                if ($fault['code'] === '6000' && preg_match('/currenc/i', $said) === 1) {
                    return [SyncError::FIX_RECORD, 'currency_not_possible', 'QuickBooks cannot take this record in its currency: ' . $said . ' Turn on multi-currency in QuickBooks, or check the currency of the customer there.'];
                }

                $field = $fault['element'] !== '' ? ' (' . $fault['element'] . ')' : '';

                return [$class, $code, trim(str_replace([':detail', ':field'], [$said, $field], $message))];
            }
        }

        if ($exception->faultType() === 'AuthenticationFault' || $exception->faultType() === 'AUTHENTICATION') {
            return [SyncError::REAUTHORISE, 'unauthorised', "QuickBooks no longer accepts this connection's access. Reconnect QuickBooks to carry on; held records resume by themselves."];
        }

        if ($exception->status === 404) {
            return [SyncError::FIX_RECORD, 'not_found', 'QuickBooks could not find this record. It may have been deleted there.'];
        }

        return [SyncError::FIX_RECORD, 'rejected', $detail !== '' ? 'QuickBooks did not accept this record: ' . $detail : "QuickBooks did not accept this record (HTTP {$exception->status})."];
    }

    /**
     * What QuickBooks said, in its own words, for the sync log.
     *
     * @param array<int, array{code: string, message: string, detail: string, element: string}> $faults
     */
    protected function detail(array $faults): string
    {
        $said = array_map(fn (array $fault) => $fault['detail'] ?: $fault['message'], $faults);

        return implode(' ', array_values(array_unique(array_filter($said))));
    }

    protected function limitMessage(\DateTimeInterface $retryAt): string
    {
        $time = CarbonImmutable::instance($retryAt)->utc()->format('H:i') . ' UTC';

        return "QuickBooks's limit of calls for this company is reached. Sync is paused until {$time} and resumes by itself.";
    }
}
