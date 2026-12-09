<?php

use MedyaT\Parapos\Contracts\PaymentStatus;
use MedyaT\Parapos\Exceptions\ParaposException;

beforeEach(function () {
    config()->set('parapos.route_middlewares', []);
    config()->set('parapos.response_middlewares', []);
    app()->make('router')->middlewareGroup('parapos-middleware', []);
});

it('charges a payment that passed 3D Secure and shows the result', function () {

    $parapos = fakeParapos([[200, ['payment_status' => 'SUCCESS']]]);
    $payment = pendingPayment();

    $this->post('/parapos/response/'.$payment->response_hash, returnPost($payment, 'PROVISION_PENDING'))
        ->assertOk()
        ->assertSee('paymentResponse')
        ->assertSee('"result_code":"OK"', false);

    expect(sent($parapos))->toBe([['uri' => 'payment/provision', 'method' => 'POST', 'params' => ['payment_id' => $payment->parapos_id, 'customer_ip' => '203.0.113.10']]])
        ->and((int) $payment->fresh()->status)->toBe(PaymentStatus::PAYMENT_SUCCESS);

});

it('shows a saved card as a good result although its reservation was given back', function (?string $token, string $result) {

    // a payment that only saves a card: Parapos reserves, saves and gives the reservation back, so it ends CANCELED
    fakeParapos([[200, ['payment_status' => 'CANCELED', 'card_token' => $token]]]);
    $payment = pendingPayment();

    $this->post('/parapos/response/'.$payment->response_hash, returnPost($payment, 'PROVISION_PENDING'))
        ->assertOk()
        ->assertSee('"result_code":"'.$result.'"', false);

    expect((int) $payment->fresh()->status)->toBe(PaymentStatus::PAYMENT_CANCELED)
        ->and($payment->fresh()->card_token)->toBe($token);

})->with([['card_'.str_repeat('a', 26), 'OK'], 'the card could not be saved' => [null, 'FAIL']]);

it('shows the bank\'s words when the charge is refused', function () {

    fakeParapos([[402, ['type' => 'urn:parapos:problem:card_declined', 'title' => 'The card was declined.', 'status' => 402, 'payment_status' => 'FAILURE', 'provider_error_message' => 'Yetersiz bakiye']]]);
    $payment = pendingPayment();

    $this->post('/parapos/response/'.$payment->response_hash, returnPost($payment, 'PROVISION_PENDING'))
        ->assertOk()
        ->assertSee('"result_code":"FAIL"', false)
        ->assertSee('Yetersiz bakiye');

    expect((int) $payment->fresh()->status)->toBe(PaymentStatus::PAYMENT_FAILURE);

});

it('keeps a charge nobody answered as a timeout and does not show success', function () {

    fakeParapos([new ParaposException(['type' => 'urn:parapos:problem:connection_error', 'title' => 'timed out'], 0)]);
    $payment = pendingPayment();

    $this->post('/parapos/response/'.$payment->response_hash, returnPost($payment, 'PROVISION_PENDING'))
        ->assertOk()
        ->assertSee('"result_code":"FAIL"', false);

    expect((int) $payment->fresh()->status)->toBe(PaymentStatus::PAYMENT_TIMEOUT);

});

it('fails a payment whose 3D Secure failed and asks Parapos why', function () {

    $parapos = fakeParapos([[200, ['payment_status' => 'FAILURE', 'error' => ['code' => 'timeout_error', 'source' => 'PARAPOS']]]]);
    $payment = pendingPayment();

    $this->post('/parapos/response/'.$payment->response_hash, returnPost($payment, 'FAILURE'))
        ->assertOk()
        ->assertSee('"result_code":"FAIL"', false)
        ->assertSee('"response_code":"PARAPOS:timeout_error"', false);

    expect(array_column(sent($parapos), 'method'))->toBe(['GET'])
        ->and((int) $payment->fresh()->status)->toBe(PaymentStatus::PAYMENT_FAILURE)
        ->and($payment->fresh()->response_code)->toBe('PARAPOS:timeout_error');

});

it('fails the payment on the signed post alone when Parapos cannot say why', function () {

    fakeParapos([[500, []]]);
    $payment = pendingPayment();

    $this->post('/parapos/response/'.$payment->response_hash, returnPost($payment, 'FAILURE'))
        ->assertOk()
        ->assertSee('"result_code":"FAIL"', false);

    expect((int) $payment->fresh()->status)->toBe(PaymentStatus::PAYMENT_FAILURE);

});

it('leaves a payment pending when Parapos could not read the bank\'s answer', function () {

    $parapos = fakeParapos();
    $payment = pendingPayment();

    $this->post('/parapos/response/'.$payment->response_hash, returnPost($payment, 'PENDING'))
        ->assertOk()
        ->assertSee('"result_code":"FAIL"', false);

    expect(sent($parapos))->toBe([])
        ->and((int) $payment->fresh()->status)->toBe(PaymentStatus::PAYMENT_PENDING);

});

it('refuses a post it cannot trust and changes nothing', function (Closure $forge) {

    $parapos = fakeParapos();
    $payment = pendingPayment();

    $this->post('/parapos/response/'.$payment->response_hash, $forge($payment))->assertForbidden();

    expect(sent($parapos))->toBe([])
        ->and((int) $payment->fresh()->status)->toBe(PaymentStatus::PAYMENT_PENDING);

})->with([
    'no hash' => [fn ($payment) => ['payment_id' => $payment->parapos_id, 'payment_status' => 'PROVISION_PENDING']],
    'signed with another secret' => [fn ($payment) => returnPost($payment, 'PROVISION_PENDING', 'not-the-secret')],
    'a status changed after signing' => [fn ($payment) => ['payment_status' => 'PROVISION_PENDING'] + returnPost($payment, 'FAILURE')],
    'a valid post of another payment' => [fn ($payment) => returnPost(pendingPayment(['parapos_id' => 'another-payment']), 'PROVISION_PENDING')],
]);

it('shows where a settled payment stands when the return comes late or again, without charging', function (int $status, string $result) {

    $parapos = fakeParapos();
    $payment = pendingPayment(['status' => $status]);

    $this->post('/parapos/response/'.$payment->response_hash, returnPost($payment, 'PROVISION_PENDING'))
        ->assertOk()
        ->assertSee('"result_code":"'.$result.'"', false);

    expect(sent($parapos))->toBe([])
        ->and((int) $payment->fresh()->status)->toBe($status);

})->with([
    'paid meanwhile (the webhook came first)' => [PaymentStatus::PAYMENT_SUCCESS, 'OK'],
    'failed meanwhile' => [PaymentStatus::PAYMENT_FAILURE, 'FAIL'],
    'still unknown' => [PaymentStatus::PAYMENT_TIMEOUT, 'FAIL'],
]);

it('gives the whole-tab case the configured return address with the payment filled in', function () {

    config()->set('parapos.return_url', 'https://shop.test/payments/{id}/{hash}?result={result}');
    fakeParapos([[200, ['payment_status' => 'SUCCESS']]]);
    $payment = pendingPayment();

    $this->post('/parapos/response/'.$payment->response_hash, returnPost($payment, 'PROVISION_PENDING'))
        ->assertOk()
        ->assertSee('var returnUrl = "https://shop.test/payments/'.$payment->id.'/'.$payment->response_hash.'?result=OK";', false)
        ->assertSee('window.location.replace(returnUrl)', false);

});

it('keeps the browser on the page when no return address is configured', function () {

    fakeParapos([[200, ['payment_status' => 'SUCCESS']]]);
    $payment = pendingPayment();

    $this->post('/parapos/response/'.$payment->response_hash, returnPost($payment, 'PROVISION_PENDING'))
        ->assertOk()
        ->assertSee('var returnUrl = null;', false);

});

it('cannot let a bank message break out of the script', function () {

    fakeParapos([new ParaposException(['type' => 'urn:parapos:problem:refused', 'title' => '</script><script>alert(1)</script>\'"'], 422)]);
    $payment = pendingPayment();

    $this->post('/parapos/response/'.$payment->response_hash, returnPost($payment, 'PROVISION_PENDING'))
        ->assertOk()
        ->assertDontSee('<script>alert(1)', false)
        ->assertSee('\\u003C/script\\u003E', false);

});
