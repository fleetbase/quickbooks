<?php

namespace Fleetbase\QuickBooks\Client;

/**
 * A call was not sent because QuickBooks said this company is over its limit of calls. The
 * queue waits until `retryAt` instead of spending a call on an answer it already knows.
 */
class QuickBooksThrottledException extends \RuntimeException
{
    public function __construct(public \DateTimeInterface $retryAt)
    {
        parent::__construct("QuickBooks's limit of calls for this company is reached.");
    }
}
