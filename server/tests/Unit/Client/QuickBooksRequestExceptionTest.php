<?php

use Fleetbase\QuickBooks\Client\QuickBooksRequestException;

function quickbooksRefused(array|string $body, int $status = 400, array $headers = []): QuickBooksRequestException
{
    return new QuickBooksRequestException('POST', QUICKBOOKS_TEST_API . '/v3/company/' . QUICKBOOKS_TEST_REALM . '/invoice', $status, is_array($body) ? (string) json_encode($body) : $body, $headers, 'tid-1');
}

test('it says which call was refused and with what status', function () {
    $e = quickbooksRefused(quickbooksFault('6000', 'A business validation error has occurred'));

    expect($e->getMessage())->toBe('QuickBooks answered POST ' . QUICKBOOKS_TEST_API . '/v3/company/' . QUICKBOOKS_TEST_REALM . '/invoice with HTTP 400.')
        ->and($e->getCode())->toBe(400)
        ->and($e->method)->toBe('POST')
        ->and($e->status)->toBe(400)
        ->and($e->transactionId)->toBe('tid-1');
});

test('the errors of a fault are read with their code, message, detail and field', function () {
    $e = quickbooksRefused(['Fault' => ['type' => 'ValidationFault', 'Error' => [
        ['Message' => ' Duplicate Document Number Error ', 'Detail' => 'Duplicate Document Number Error : You must specify a different number. ', 'code' => '6140', 'element' => 'DocNumber'],
        ['Message' => 'Stale Object Error', 'code' => 5010],
        'not an error',
    ]]]);

    expect($e->faults())->toBe([
        ['code' => '6140', 'message' => 'Duplicate Document Number Error', 'detail' => 'Duplicate Document Number Error : You must specify a different number.', 'element' => 'DocNumber'],
        // A code sent as a number is still found as text.
        ['code' => '5010', 'message' => 'Stale Object Error', 'detail' => '', 'element' => ''],
    ])
        ->and($e->hasFaultCode('6140'))->toBeTrue()
        ->and($e->hasFaultCode('2500', '5010'))->toBeTrue()
        ->and($e->hasFaultCode('610'))->toBeFalse()
        ->and($e->hasFaultCode())->toBeFalse()
        ->and($e->faultType())->toBe('ValidationFault')
        ->and($e->oauthError())->toBeNull();
});

test('a fault written in lower case, as authentication errors are, is read the same', function () {
    $e = quickbooksRefused(['fault' => ['error' => [['message' => 'message=AuthenticationFailed; errorCode=003200; statusCode=401', 'detail' => 'Token expired: AB01...', 'code' => '3200']], 'type' => 'AUTHENTICATION'], 'time' => '2026-12-11T02:00:00.000-08:00'], 401);

    expect($e->faults())->toBe([['code' => '3200', 'message' => 'message=AuthenticationFailed; errorCode=003200; statusCode=401', 'detail' => 'Token expired: AB01...', 'element' => '']])
        ->and($e->hasFaultCode('3200'))->toBeTrue()
        ->and($e->faultType())->toBe('AUTHENTICATION');
});

test('a body that is not a fault has no faults', function (string|array $body) {
    $e = quickbooksRefused($body, 503);

    expect($e->faults())->toBe([])
        ->and($e->hasFaultCode('6000'))->toBeFalse()
        ->and($e->faultType())->toBeNull();
})->with([
    'plain text'             => ['Service Unavailable'],
    'XML'                    => ['<IntuitResponse><Fault type="SERVICE"/></IntuitResponse>'],
    'empty'                  => [''],
    'a JSON string'          => ['"oops"'],
    'a fault that is text'   => [['Fault' => 'broken']],
    'a fault with no errors' => [['Fault' => ['type' => ['odd']]]],
]);

test('the error of a token endpoint answer is read, and only when it is text', function () {
    expect(quickbooksRefused(['error' => 'invalid_grant', 'error_description' => 'Incorrect Token type or clientID'])->oauthError())->toBe('invalid_grant')
        ->and(quickbooksRefused(['error' => ['code' => 1]])->oauthError())->toBeNull()
        ->and(quickbooksRefused('invalid_grant')->oauthError())->toBeNull()
        ->and(quickbooksRefused(['error' => 'invalid_client'], 401)->faults())->toBe([]);
});

test('headers are found whatever their case, as lists or as plain text', function () {
    $e = quickbooksRefused('', 429, ['Retry-After' => ['30', '60'], 'intuit_tid' => '1-abc', 'X-Empty' => []]);

    expect($e->header('retry-after'))->toBe('30')
        ->and($e->header('INTUIT_TID'))->toBe('1-abc')
        ->and($e->header('X-Empty'))->toBeNull()
        ->and($e->header('X-Missing'))->toBeNull()
        ->and($e->json())->toBe([]);
});
