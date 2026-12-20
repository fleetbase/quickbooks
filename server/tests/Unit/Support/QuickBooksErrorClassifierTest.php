<?php

use Carbon\CarbonImmutable;
use Fleetbase\Ledger\Accounting\AccountingSyncException;
use Fleetbase\Ledger\Accounting\DTO\SyncError;
use Fleetbase\QuickBooks\Client\QuickBooksRequestException;
use Fleetbase\QuickBooks\Client\QuickBooksThrottledException;
use Fleetbase\QuickBooks\Support\QuickBooksErrorClassifier;
use Illuminate\Http\Client\ConnectionException;

beforeEach(fn () => CarbonImmutable::setTestNow('2026-12-11 10:00:00'));
afterEach(fn () => CarbonImmutable::setTestNow());

/** What the classifier makes of an answer from QuickBooks. */
function quickbooksClassified(int $status, array|string $body = '', array $headers = [], ?string $transactionId = 'tid-7'): SyncError
{
    $body = is_array($body) ? (string) json_encode($body) : $body;

    return (new QuickBooksErrorClassifier())->classify(new QuickBooksRequestException('POST', QUICKBOOKS_TEST_API . '/v3/company/1/invoice', $status, $body, $headers, $transactionId));
}

// -- Fault codes ------------------------------------------------------------------------------

test('each fault code the sync meets says what the queue should do next', function (string $code, string $class, string $ledgerCode, string $says) {
    $error = quickbooksClassified(400, quickbooksFault($code, 'What QuickBooks calls it', 'What QuickBooks says about it.'));

    expect($error->class)->toBe($class)
        ->and($error->code)->toBe($ledgerCode)
        ->and($error->message)->toContain($says)
        ->and($error->providerStatus)->toBe(400)
        ->and($error->providerBody)->toContain('"code":"' . $code . '"')
        ->and($error->correlationId)->toBe('tid-7')
        ->and($error->retryAt)->toBeNull();
})->with([
    'stale object'            => ['5010', SyncError::RETRY, 'stale_object', 'changed in QuickBooks while it was being sent'],
    'object not found'        => ['610', SyncError::FIX_RECORD, SyncError::CODE_DELETED_THERE, 'deleted there, or made inactive'],
    'invalid reference'       => ['2500', SyncError::FIX_MAPPING, 'invalid_reference', '(What QuickBooks says about it.). Refresh the lists under Mapping'],
    'duplicate doc number'    => ['6140', SyncError::FIX_RECORD, 'duplicate_number', 'already has an invoice with this number'],
    'duplicate name'          => ['6240', SyncError::FIX_RECORD, 'duplicate_name', 'names are unique across all three'],
    'closed period'           => ['6200', SyncError::FIX_RECORD, 'period_locked', 'period that is closed in QuickBooks'],
    'closed period, password' => ['6210', SyncError::FIX_RECORD, 'period_locked', 'period that is closed in QuickBooks'],
    'deposited payment'       => ['6540', SyncError::FIX_RECORD, SyncError::CODE_LOCKED_THERE, 'already deposited in QuickBooks'],
    'subscription ended'      => ['6190', SyncError::REAUTHORISE, 'subscription_ended', 'subscription has ended or is suspended'],
    'business validation'     => ['6000', SyncError::FIX_RECORD, 'rejected', 'QuickBooks did not accept this record: What QuickBooks says about it.'],
    'value too long'          => ['2050', SyncError::FIX_RECORD, 'too_long', 'longer than QuickBooks accepts (What QuickBooks says about it.). Shorten it in Ledger, then retry.'],
    'invalid property'        => ['2010', SyncError::FIX_RECORD, 'invalid_property', 'QuickBooks did not accept a value on this record (What QuickBooks says about it.). Check'],
]);

test('a value QuickBooks refuses is named by its field when QuickBooks names one', function () {
    $named   = quickbooksClassified(400, quickbooksFault('2050', 'String length is either shorter or longer than supported by specification', 'String length specified does not match the supported length. Min:0 Max:21 supplied length:25', 'ValidationFault', 'DocNumber'));
    $unnamed = quickbooksClassified(400, quickbooksFault('2010', 'Request has invalid or unsupported property', 'Property Name:Can not construct instance of java.math.BigDecimal specified is unsupported or invalid'));

    expect($named->message)->toBe('A value on this record (DocNumber) is longer than QuickBooks accepts (String length specified does not match the supported length. Min:0 Max:21 supplied length:25). Shorten it in Ledger, then retry.')
        ->and($unnamed->message)->toBe('QuickBooks did not accept a value on this record (Property Name:Can not construct instance of java.math.BigDecimal specified is unsupported or invalid). Check its names, dates and amounts, then retry.');
});

test('the class of every answer is one Ledger knows', function (string $code) {
    expect(quickbooksClassified(400, quickbooksFault($code))->class)->toBeIn(SyncError::CLASSES);
})->with(['5010', '610', '2500', '6140', '6240', '6200', '6210', '6540', '6190', '6000', '2050', '2010', '9999']);

test('what QuickBooks said is its detail, or its message when it gave no detail', function () {
    expect(quickbooksClassified(400, quickbooksFault('6000', 'A business validation error has occurred while processing your request', 'Business Validation Error: The transaction date is prior to the start date.'))->message)
        ->toBe('QuickBooks did not accept this record: Business Validation Error: The transaction date is prior to the start date.')
        ->and(quickbooksClassified(400, quickbooksFault('6000', 'A business validation error has occurred'))->message)
        ->toBe('QuickBooks did not accept this record: A business validation error has occurred')
        ->and(quickbooksClassified(400, quickbooksFault('2500', 'Invalid Reference Id', 'Invalid Reference Id : Accounts element id 91 not found'))->message)
        ->toBe('QuickBooks no longer has an account, tax code or item this connection is mapped to (Invalid Reference Id : Accounts element id 91 not found). Refresh the lists under Mapping and choose again.');
});

test('a business error about the currency says what to do about the currency', function () {
    $error = quickbooksClassified(400, quickbooksFault('6000', 'A business validation error has occurred', 'Business Validation Error: Multi Currency should be enabled to perform this operation.'));

    expect($error->class)->toBe(SyncError::FIX_RECORD)
        ->and($error->code)->toBe('currency_not_possible')
        ->and($error->message)->toBe('QuickBooks cannot take this record in its currency: Business Validation Error: Multi Currency should be enabled to perform this operation. Turn on multi-currency in QuickBooks, or check the currency of the customer there.')
        // Only a business error is read that way: another code that mentions a currency keeps its own meaning.
        ->and(quickbooksClassified(400, quickbooksFault('2500', 'Invalid Reference Id', 'Invalid Reference Id : Currency element id XYZ not found'))->code)->toBe('invalid_reference');
});

test('with several errors in one fault, the first one the sync knows decides', function () {
    $body = ['Fault' => ['type' => 'ValidationFault', 'Error' => [
        ['Message' => 'Required param missing', 'Detail' => 'Required parameter Line is missing in the request', 'code' => '2020'],
        ['Message' => 'Duplicate Name Exists Error', 'Detail' => 'The name supplied already exists.', 'code' => '6240'],
        ['Message' => 'Stale Object Error', 'Detail' => 'Stale Object Error : You and another user were working on the same thing.', 'code' => '5010'],
    ]]];

    expect(quickbooksClassified(400, $body)->code)->toBe('duplicate_name');
});

test('a code the sync does not know is shown in QuickBooks\'s own words', function () {
    $several = ['Fault' => ['type' => 'ValidationFault', 'Error' => [
        ['Message' => 'Required param missing', 'Detail' => 'Required parameter Line is missing in the request', 'code' => '2020', 'element' => 'Line'],
        ['Message' => 'Unsupported operation', 'code' => '500'],
        // Said twice: shown once.
        ['Message' => 'Unsupported operation', 'code' => '500'],
    ]]];

    $error = quickbooksClassified(400, $several);

    expect($error->class)->toBe(SyncError::FIX_RECORD)
        ->and($error->code)->toBe('rejected')
        ->and($error->message)->toBe('QuickBooks did not accept this record: Required parameter Line is missing in the request Unsupported operation')
        ->and(quickbooksClassified(400, quickbooksFault('not-a-number', 'Odd', 'Something odd.'))->message)->toBe('QuickBooks did not accept this record: Something odd.');
});

test('a refusal that says nothing is still a refusal of the record', function (string|array $body) {
    $error = quickbooksClassified(400, $body, [], null);

    expect($error->class)->toBe(SyncError::FIX_RECORD)
        ->and($error->code)->toBe('rejected')
        ->and($error->message)->toBe('QuickBooks did not accept this record (HTTP 400).')
        ->and($error->correlationId)->toBeNull();
})->with([
    'no body'            => [''],
    'not JSON'           => ['<html>Bad Request</html>'],
    'an empty fault'     => [['Fault' => ['Error' => [], 'type' => 'ValidationFault']]],
    'an error of blanks' => [quickbooksFault('', '', '')],
]);

// -- Statuses ---------------------------------------------------------------------------------

test('a 401 or a 403 asks the user to reconnect', function () {
    $expired   = quickbooksClassified(401, ['fault' => ['error' => [['message' => 'message=AuthenticationFailed; errorCode=003200; statusCode=401', 'detail' => 'Token expired', 'code' => '3200']], 'type' => 'AUTHENTICATION']]);
    $noBody    = quickbooksClassified(401);
    $forbidden = quickbooksClassified(403, ['fault' => ['error' => [['message' => 'message=ApplicationAuthorizationFailed; errorCode=003100; statusCode=403', 'code' => '3100']], 'type' => 'AUTHORIZATION']]);

    expect($expired->class)->toBe(SyncError::REAUTHORISE)
        ->and($expired->code)->toBe('unauthorised')
        ->and($expired->providerStatus)->toBe(401)
        ->and($noBody->class)->toBe(SyncError::REAUTHORISE)
        ->and($noBody->code)->toBe('unauthorised')
        ->and($forbidden->class)->toBe(SyncError::REAUTHORISE)
        ->and($forbidden->code)->toBe('forbidden')
        ->and($forbidden->message)->toContain('may no longer be an admin');
});

test('a status wins over whatever fault code comes with it', function () {
    // A gateway's 401 that happens to carry a code the table knows is still a 401.
    expect(quickbooksClassified(401, quickbooksFault('6000', 'x', 'y'))->code)->toBe('unauthorised')
        ->and(quickbooksClassified(503, quickbooksFault('6140', 'x', 'y'))->code)->toBe('unavailable')
        ->and(quickbooksClassified(429, quickbooksFault('6140', 'x', 'y'))->code)->toBe('rate_limit');
});

test('an authentication fault under another status still asks to reconnect', function (string $type) {
    $error = quickbooksClassified(400, ['Fault' => ['Error' => [['Message' => 'Authentication failed', 'code' => '100']], 'type' => $type]]);

    expect($error->class)->toBe(SyncError::REAUTHORISE)->and($error->code)->toBe('unauthorised');
})->with(['AuthenticationFault', 'AUTHENTICATION']);

test('a 429 waits for as long as QuickBooks says, or for the configured time', function () {
    $said   = quickbooksClassified(429, quickbooksFault('3001', 'ThrottleExceeded'), ['Retry-After' => ['42']]);
    $silent = quickbooksClassified(429);
    config()->set('quickbooks.throttle_wait', 0);
    $atOnce = quickbooksClassified(429);

    expect($said->class)->toBe(SyncError::WAIT)
        ->and($said->code)->toBe('rate_limit')
        ->and($said->retryAt->format('H:i:s'))->toBe('10:00:42')
        ->and($said->message)->toBe("QuickBooks's limit of calls for this company is reached. Sync is paused until 10:00 UTC and resumes by itself.")
        ->and($said->providerStatus)->toBe(429)
        ->and($silent->retryAt->format('H:i:s'))->toBe('10:01:00')
        ->and($silent->message)->toContain('until 10:01 UTC')
        // Never "now": the queue would spin.
        ->and($atOnce->retryAt->format('H:i:s'))->toBe('10:00:01');
});

test('a 429 reads a wait given as a date, and never waits longer than the cap', function (string $retryAfter, string $until) {
    expect(quickbooksClassified(429, '', ['Retry-After' => [$retryAfter]])->retryAt->format('H:i:s'))->toBe($until);
})->with([
    'a date'                 => ['Fri, 11 Dec 2026 10:02:00 GMT', '10:02:00'],
    'a date already past'    => ['Fri, 11 Dec 2026 09:00:00 GMT', '10:00:01'],
    'something unreadable'   => ['soon', '10:01:00'],
    'a day, more than a cap' => ['86400', '10:15:00'],
]);

test('a 5xx is retried', function (int $status, string $body) {
    $error = quickbooksClassified($status, $body);

    expect($error->class)->toBe(SyncError::RETRY)
        ->and($error->code)->toBe('unavailable')
        ->and($error->providerStatus)->toBe($status)
        ->and($error->providerBody)->toBe($body);
})->with([
    [500, '{"Fault":{"Error":[{"Message":"An application error has occurred while processing your request","code":"10000"}],"type":"SystemFault"}}'],
    [502, '<html>Bad Gateway</html>'],
    [503, 'Service Unavailable'],
    [504, ''],
]);

test('a 404 without a fault the sync knows is a record that is gone', function () {
    $error = quickbooksClassified(404, 'Not Found');

    expect($error->class)->toBe(SyncError::FIX_RECORD)->and($error->code)->toBe('not_found');
});

// -- The token endpoint -----------------------------------------------------------------------

test('a refused refresh asks to reconnect, and wrong app keys do not', function () {
    $revoked = quickbooksClassified(400, ['error' => 'invalid_grant', 'error_description' => 'Incorrect Token type or clientID']);
    $keys    = quickbooksClassified(401, ['error' => 'invalid_client']);

    expect($revoked->class)->toBe(SyncError::REAUTHORISE)
        ->and($revoked->code)->toBe('refresh_refused')
        ->and($revoked->providerStatus)->toBe(400)
        ->and($revoked->providerBody)->toContain('invalid_grant')
        // Reconnecting would not help: the queue keeps trying until an administrator fixes the keys.
        ->and($keys->class)->toBe(SyncError::RETRY)
        ->and($keys->code)->toBe('invalid_client')
        ->and($keys->message)->toContain('An administrator has to check them');
});

test('the token endpoint being down is retried, not taken for a dead connection', function () {
    $error = quickbooksClassified(503, ['error' => 'temporarily_unavailable']);

    expect($error->class)->toBe(SyncError::RETRY)->and($error->code)->toBe('unavailable');
});

test('the token endpoint being over its limit waits', function () {
    $error = quickbooksClassified(429, ['error' => 'rate_limit_exceeded'], ['Retry-After' => '30']);

    expect($error->class)->toBe(SyncError::WAIT)->and($error->retryAt?->format('H:i:s'))->toBe('10:00:30');
});

// -- Exceptions that are not answers ----------------------------------------------------------

test('a call held back for the limit waits until the limit resets', function () {
    $error = (new QuickBooksErrorClassifier())->classify(new QuickBooksThrottledException(CarbonImmutable::parse('2026-12-11 10:00:42', 'UTC')));

    expect($error->class)->toBe(SyncError::WAIT)
        ->and($error->code)->toBe('rate_limit')
        ->and($error->retryAt->format('H:i:s'))->toBe('10:00:42')
        ->and($error->message)->toContain('paused until 10:00 UTC')
        ->and($error->providerStatus)->toBeNull();
});

test('the time in the message is UTC whatever zone the pause was kept in', function () {
    $error = (new QuickBooksErrorClassifier())->classify(new QuickBooksThrottledException(new DateTimeImmutable('2026-12-11 19:30:00', new DateTimeZone('Asia/Tokyo'))));

    expect($error->message)->toContain('paused until 10:30 UTC');
});

test('QuickBooks being unreachable is retried', function () {
    $error = (new QuickBooksErrorClassifier())->classify(new ConnectionException('cURL error 28: Operation timed out'));

    expect($error->class)->toBe(SyncError::RETRY)
        ->and($error->code)->toBe('network')
        ->and($error->message)->toBe('QuickBooks could not be reached, or took too long to answer. Ledger will try again by itself.');
});

test('an error that already knows its class keeps it', function () {
    $known = AccountingSyncException::fixMapping('Choose a sales account', 'unmapped_sales_account');

    expect((new QuickBooksErrorClassifier())->classify($known))->toBe($known->error);
});

test('anything unexpected is retried with whatever it said', function () {
    $classifier = new QuickBooksErrorClassifier();

    expect($classifier->classify(new RuntimeException('QuickBooks answered without the invoice it saved.')))
        ->class->toBe(SyncError::RETRY)
        ->code->toBe('unexpected')
        ->message->toBe('QuickBooks answered without the invoice it saved.')
        ->and($classifier->classify(new LogicException())->message)->toBe('LogicException');
});
