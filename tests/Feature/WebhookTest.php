<?php

use MedyaT\Parapos\Contracts\PaymentStatus;

const WEBHOOK_SECRET = 'whsec_c2VjcmV0LWJ5dGVzLW9mLXRoZS13ZWJob29r';

beforeEach(function () {
    config()->set('parapos.route_middlewares', []);
    app()->make('router')->middlewareGroup('parapos-middleware', []);
    fakeParapos([], ['webhookSecret' => WEBHOOK_SECRET]);
});

/**
 * A delivery as Parapos signs it (Standard Webhooks): the recipe is written out here on purpose
 */
function deliver(array $data, ?string $secret = WEBHOOK_SECRET, ?int $timestamp = null, ?string $signature = null)
{
    $body = (string) json_encode(['type' => 'payment.updated', 'timestamp' => '2026-11-14T10:00:00+00:00', 'data' => $data]);
    $timestamp ??= time();
    $signature ??= 'v1,'.base64_encode(hash_hmac('sha256', "msg_1.{$timestamp}.{$body}", base64_decode(substr((string) $secret, 6)), true));

    return test()->call('POST', '/parapos/webhook', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_WEBHOOK_ID' => 'msg_1',
        'HTTP_WEBHOOK_TIMESTAMP' => (string) $timestamp,
        'HTTP_WEBHOOK_SIGNATURE' => $signature,
    ], $body);
}

it('saves the status a signed webhook carries', function () {

    $payment = pendingPayment(['status' => PaymentStatus::PAYMENT_TIMEOUT]);

    deliver(['payment_id' => $payment->parapos_id, 'payment_status' => 'SUCCESS'])->assertNoContent();

    expect((int) $payment->fresh()->status)->toBe(PaymentStatus::PAYMENT_SUCCESS);

});

it('accepts a delivery signed with the old and the new secret while one is renewed', function () {

    $payment = pendingPayment();
    $body = (string) json_encode(['type' => 'payment.updated', 'timestamp' => '2026-11-14T10:00:00+00:00', 'data' => ['payment_id' => $payment->parapos_id, 'payment_status' => 'EXPIRED']]);
    $ours = 'v1,'.base64_encode(hash_hmac('sha256', 'msg_1.'.time().'.'.$body, base64_decode(substr(WEBHOOK_SECRET, 6)), true));

    deliver(['payment_id' => $payment->parapos_id, 'payment_status' => 'EXPIRED'], signature: 'v1,c29tZW9uZS1lbHNl '.$ours)->assertNoContent();

    expect((int) $payment->fresh()->status)->toBe(PaymentStatus::PAYMENT_EXPIRED);

});

it('refuses a delivery it cannot trust and changes nothing', function (array $how) {

    $payment = pendingPayment();

    deliver(['payment_id' => $payment->parapos_id, 'payment_status' => 'SUCCESS'], ...$how)->assertUnauthorized();

    expect((int) $payment->fresh()->status)->toBe(PaymentStatus::PAYMENT_PENDING);

})->with([
    'another secret' => [['secret' => 'whsec_bm90LW91ci1zZWNyZXQ=']],
    'no signature' => [['signature' => '']],
    'an old delivery replayed' => [['timestamp' => 1_700_000_000]],
]);

it('refuses every delivery while no secret is configured', function () {

    fakeParapos();
    $payment = pendingPayment();

    deliver(['payment_id' => $payment->parapos_id, 'payment_status' => 'SUCCESS'], secret: 'whsec_')->assertUnauthorized();

    expect((int) $payment->fresh()->status)->toBe(PaymentStatus::PAYMENT_PENDING);

});

it('acknowledges a payment it does not know, so Parapos stops sending it', function () {

    deliver(['payment_id' => 'unknown', 'payment_status' => 'SUCCESS'])->assertNoContent();

});

it('ignores an event of the other environment, since one address receives both', function (string $key, string $environment, int $status) {

    fakeParapos([], ['webhookSecret' => WEBHOOK_SECRET, 'apiKey' => $key]);
    $payment = pendingPayment();

    deliver(['payment_id' => $payment->parapos_id, 'payment_status' => 'SUCCESS', 'environment' => $environment])->assertNoContent();

    expect((int) $payment->fresh()->status)->toBe($status);

})->with([
    'a test event at a live key' => ['pp_live_'.str_repeat('a', 32), 'TEST', PaymentStatus::PAYMENT_PENDING],
    'a live event at a test key' => ['pp_test_'.str_repeat('a', 32), 'PRODUCTION', PaymentStatus::PAYMENT_PENDING],
    'its own environment' => ['pp_test_'.str_repeat('a', 32), 'TEST', PaymentStatus::PAYMENT_SUCCESS],
]);

it('saves the saved card\'s token a webhook carries, for a provision answer that never arrived', function () {

    $payment = pendingPayment(['status' => PaymentStatus::PAYMENT_TIMEOUT]);
    $token = 'card_'.str_repeat('a', 26);

    deliver(['payment_id' => $payment->parapos_id, 'payment_status' => 'POST_AUTH_PENDING', 'card_token' => $token])->assertNoContent();

    expect($payment->fresh()->card_token)->toBe($token);

});
