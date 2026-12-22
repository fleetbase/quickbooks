<?php

use Fleetbase\QuickBooks\Support\IntuitWebhook;

function intuitSignature(string $body, string $token = 'verifier-token'): string
{
    return base64_encode(hash_hmac('sha256', $body, $token, true));
}

test('a body signed with the verifier token is accepted', function () {
    $body = '[{"type":"qbo.payment.created.v1","intuitaccountid":"9341"}]';

    expect(IntuitWebhook::verifies($body, intuitSignature($body), 'verifier-token'))->toBeTrue();
});

test('a wrong, missing or unsigned signature is refused', function (string $body, ?string $signature, ?string $token) {
    expect(IntuitWebhook::verifies($body, $signature, $token))->toBeFalse();
})->with([
    'another token'     => ['{}', base64_encode(hash_hmac('sha256', '{}', 'other', true)), 'verifier-token'],
    'a changed body'    => ['{"a":1}', base64_encode(hash_hmac('sha256', '{}', 'verifier-token', true)), 'verifier-token'],
    'no signature'      => ['{}', null, 'verifier-token'],
    'empty signature'   => ['{}', '', 'verifier-token'],
    'no token'          => ['{}', base64_encode(hash_hmac('sha256', '{}', '', true)), null],
    'blank token'       => ['{}', base64_encode(hash_hmac('sha256', '{}', '', true)), '  '],
]);

test('the companies with a payment change are read from a CloudEvents body', function () {
    $body = json_encode([
        ['type' => 'qbo.payment.created.v1', 'intuitaccountid' => '9341', 'intuitentityid' => '300'],
        ['type' => 'qbo.Payment.deleted.v1', 'intuitaccountid' => 9342, 'intuitentityid' => '301'],
        ['type' => 'qbo.invoice.updated.v1', 'intuitaccountid' => '9343', 'intuitentityid' => '145'],
        ['type' => 'qbo.payment.updated.v1', 'intuitaccountid' => '9341', 'intuitentityid' => '302'],
        ['type' => 'other.payment.created.v1', 'intuitaccountid' => '9344'],
        ['type' => 'qbo.payment', 'intuitaccountid' => '9345'],
        ['type' => 'qbo.payment.created.v1', 'intuitaccountid' => ['9346']],
        ['intuitaccountid' => '9347'],
        'not an event',
    ]);

    expect(IntuitWebhook::paymentRealms($body))->toBe(['9341', '9342']);
});

test('the companies with a payment change are read from the older eventNotifications body', function () {
    $body = json_encode(['eventNotifications' => [
        ['realmId' => '9341', 'dataChangeEvent' => ['entities' => [['name' => 'Invoice', 'id' => '145', 'operation' => 'Update'], ['name' => 'Payment', 'id' => '300', 'operation' => 'Create']]]],
        ['realmId' => '9342', 'dataChangeEvent' => ['entities' => [['name' => 'Customer', 'id' => '58', 'operation' => 'Update']]]],
        ['realmId' => '9343', 'dataChangeEvent' => ['entities' => 'none']],
        ['realmId' => '9344'],
        ['realmId' => '9345', 'dataChangeEvent' => ['entities' => ['not an entity', ['name' => 'payment', 'operation' => 'Delete']]]],
        'not a notification',
    ]]);

    expect(IntuitWebhook::paymentRealms($body))->toBe(['9341', '9345']);
});

test('a body that is not one of Intuit\'s names no company', function (string $body) {
    expect(IntuitWebhook::paymentRealms($body))->toBe([]);
})->with([
    'not JSON'                  => ['nonsense'],
    'a scalar'                  => ['"text"'],
    'an object without events'  => ['{"type":"qbo.payment.created.v1","intuitaccountid":"1"}'],
    'notifications not a list'  => ['{"eventNotifications":"x"}'],
]);
