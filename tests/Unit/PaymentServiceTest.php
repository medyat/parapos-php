<?php

use Illuminate\Support\Facades\Schema;
use MedyaT\Parapos\Contracts\PaymentStatus;
use MedyaT\Parapos\Exceptions\NoPaymentDefined;
use MedyaT\Parapos\Exceptions\ParaposException;
use MedyaT\Parapos\Models\Payment;

const PARAPOS_ID = '01a1d69e-2ae9-72dc-bf73-be1e53ceb3d5';

it('starts a payment for a bin and keeps what Parapos answered', function () {

    config()->set('app.url', 'https://shop.test');
    $parapos = fakeParapos([[200, ['payment_id' => PARAPOS_ID, 'card_code' => 'bonus', 'is_foreign_card' => false, 'installments' => [['installment' => 1, 'total_amount' => '1899.00']], 'ticket' => 't-1']]]);

    $service = $parapos->payment()->addPayment(client_ip: '203.0.113.10', amount: '1899.00', request_code: 'ORDER-99', is_pre_auth: true);
    $result = $service->init(bin: '45438800');

    $payment = Payment::sole();

    expect(sent($parapos))->toBe([['uri' => 'payment/init', 'method' => 'POST', 'params' => [
        'bin' => '45438800',
        'amount' => '1899.00',
        'currency' => 'TRY',
        'tracking_id' => 'ORDER-99',
        'return_url' => 'https://shop.test/parapos/response/'.$payment->response_hash,
        'pre_auth' => true,
    ]]])
        ->and($result['ticket'])->toBe('t-1')
        ->and($payment->parapos_id)->toBe(PARAPOS_ID)
        ->and($payment->bin)->toBe('45438800')
        ->and($payment->card_code)->toBe('bonus')
        ->and((int) $payment->status)->toBe(PaymentStatus::PAYMENT_PENDING);

});

it('asks what a card may pay with without saving a payment', function () {

    $parapos = fakeParapos([[200, ['bin' => '45438800', 'card_code' => 'bonus', 'installments' => [['installment' => 1, 'total_amount' => '1899.00']]]]]);

    $result = $parapos->payment()->installments(bin: '45438800', amount: '1899.00');

    expect(sent($parapos))->toBe([['uri' => 'payment/installments', 'method' => 'POST', 'params' => [
        'bin' => '45438800',
        'amount' => '1899.00',
        'currency' => 'TRY',
    ]]])
        ->and($result['installments'][0]['total_amount'])->toBe('1899.00')
        ->and(Payment::count())->toBe(0);

});

it('sends a marketplace\'s shares and the currency with the installment question', function () {

    $parapos = fakeParapos([[200, ['installments' => []]]]);

    $parapos->payment()->installments(bin: '45438800', amount: '100.00', currency: 'USD', sub_amounts: ['60.00', '40.00']);

    expect(sent($parapos)[0]['params'])->toBe(['bin' => '45438800', 'amount' => '100.00', 'currency' => 'USD', 'sub_amounts' => ['60.00', '40.00']]);

});

it('uses its own reference as the tracking id when the host gives none, and sends a marketplace\'s shares', function () {

    $parapos = fakeParapos([[200, ['payment_id' => PARAPOS_ID]]]);

    $parapos->payment()->addPayment(client_ip: '203.0.113.10', amount: '100.00')->init(bin: '45438800', sub_amounts: ['60.00', '40.00']);

    expect(sent($parapos)[0]['params']['tracking_id'])->toBe(Payment::sole()->response_hash)
        ->and(sent($parapos)[0]['params']['sub_amounts'])->toBe(['60.00', '40.00']);

});

it('pays with the card token and answers where the browser goes', function () {

    $parapos = fakeParapos([[200, ['payment_id' => PARAPOS_ID, 'payment_status' => 'PENDING', 'next_action' => ['type' => 'REDIRECT', 'url' => 'https://parapos.test/1/payment/process/x']]]]);
    $payment = pendingPayment();

    $result = $parapos->payment()->forPayment($payment)->pay(card_token: 'temp_k7m3abcdefghijklmnopqrstuv', last4: '4242', installment: 3, amount: '1950.00');

    expect(sent($parapos)[0])->toBe(['uri' => 'payment/pay', 'method' => 'POST', 'params' => [
        'payment_id' => PARAPOS_ID,
        'customer_ip' => '203.0.113.10',
        'card_token' => 'temp_k7m3abcdefghijklmnopqrstuv',
        'last4' => '4242',
        'installment' => 3,
        'amount' => '1950.00',
        'authentication' => '3D_SECURE',
    ]])
        ->and($result['next_action']['url'])->toBe('https://parapos.test/1/payment/process/x')
        ->and($payment->fresh()->only(['installment', 'last_four', 'amount', 'status']))
        ->toEqual(['installment' => 3, 'last_four' => '4242', 'amount' => '1950.00', 'status' => PaymentStatus::PAYMENT_PENDING]);

});

it('sends sellers, the pool choice and the saved-card consent only when they are given', function () {

    $parapos = fakeParapos([[200, ['payment_status' => 'SUCCESS']]]);
    $sellers = [['seller_id' => 's-1', 'amount' => '100.00', 'commission_amount' => '5.00']];

    $parapos->payment()->forPayment($payment = pendingPayment())->pay(
        card_token: 'card_k7m3abcdefghijklmnopqrstuv', last4: '4242', installment: 1, amount: '100.00',
        sellers: $sellers, is_pool_payment: false, save_card: true, consent_version: '2026-10', three_d_secure: false,
    );

    expect(sent($parapos)[0]['params'])->toMatchArray([
        'authentication' => 'NONE', 'sellers' => $sellers, 'is_pool_payment' => false, 'save_card' => true, 'consent_version' => '2026-10',
    ])
        // without 3D Secure the card is charged at once
        ->and((int) $payment->fresh()->status)->toBe(PaymentStatus::PAYMENT_SUCCESS);

});

it('saves the result of provision, and of a pre-authorisation that now waits for its capture', function (string $answered, int $status) {

    $parapos = fakeParapos([[200, ['payment_id' => PARAPOS_ID, 'payment_status' => $answered]]]);
    $payment = pendingPayment(['status' => PaymentStatus::PAYMENT_PROVISION_PENDING]);

    $parapos->payment()->forPayment($payment)->provision();

    expect(sent($parapos)[0])->toBe(['uri' => 'payment/provision', 'method' => 'POST', 'params' => ['payment_id' => PARAPOS_ID, 'customer_ip' => '203.0.113.10']])
        ->and((int) $payment->fresh()->status)->toBe($status);

})->with([['SUCCESS', PaymentStatus::PAYMENT_SUCCESS], ['POST_AUTH_PENDING', PaymentStatus::PAYMENT_POST_AUTH_PENDING]]);

it('throws a refusal with its name and saves where the payment now stands', function () {

    $parapos = fakeParapos([[402, [
        'type' => 'urn:parapos:problem:card_declined', 'title' => 'The card was declined.', 'status' => 402, 'detail' => 'Kart reddedildi.',
        'payment_id' => PARAPOS_ID, 'payment_status' => 'FAILURE', 'provider_error_code' => '51', 'provider_error_message' => 'Yetersiz bakiye',
    ]]]);
    $payment = pendingPayment(['status' => PaymentStatus::PAYMENT_PROVISION_PENDING]);

    try {
        $parapos->payment()->forPayment($payment)->provision();
        $this->fail('a refusal must be thrown');
    } catch (ParaposException $e) {
        expect($e->name)->toBe('card_declined')
            ->and($e->status)->toBe(402)
            ->and($e->getMessage())->toBe('Kart reddedildi.')
            ->and($e->problem['provider_error_code'])->toBe('51');
    }

    expect((int) $payment->fresh()->status)->toBe(PaymentStatus::PAYMENT_FAILURE)
        ->and($payment->fresh()->result_message)->toBe('Yetersiz bakiye');

});

it('marks a charge nobody answered as a timeout, never as a failure', function (array|Throwable $answer, string $call) {

    $parapos = fakeParapos([$answer]);
    $payment = pendingPayment(['status' => PaymentStatus::PAYMENT_PROVISION_PENDING]);

    expect(fn () => $parapos->payment()->forPayment($payment)->{$call}())->toThrow(ParaposException::class);
    expect((int) $payment->fresh()->status)->toBe(PaymentStatus::PAYMENT_TIMEOUT);

})->with([
    'Parapos got no answer from the bank' => [[504, ['type' => 'urn:parapos:problem:timeout_error', 'title' => 'The request timed out.', 'status' => 504]], 'provision'],
    'we got no answer from Parapos' => [new ParaposException(['type' => 'urn:parapos:problem:connection_error', 'title' => 'timed out'], 0), 'provision'],
    'a capture' => [new ParaposException(['type' => 'urn:parapos:problem:connection_error', 'title' => 'timed out'], 0), 'postAuth'],
]);

it('leaves the status alone when a call that charges nothing gets no answer', function () {

    $parapos = fakeParapos([new ParaposException(['type' => 'urn:parapos:problem:connection_error', 'title' => 'timed out'], 0)]);
    $payment = pendingPayment();

    // with 3D Secure, pay only asks for the bank's page
    expect(fn () => $parapos->payment()->forPayment($payment)->pay(card_token: 'temp_k7m3abcdefghijklmnopqrstuv', last4: '4242', installment: 1, amount: '10.00'))
        ->toThrow(ParaposException::class);
    expect((int) $payment->fresh()->status)->toBe(PaymentStatus::PAYMENT_PENDING);

});

it('gives a validation error its failed rules, without a name', function () {

    $parapos = fakeParapos([[422, ['type' => 'about:blank', 'title' => 'Unprocessable Content', 'status' => 422, 'errors' => ['amount' => ['money']]]]]);

    try {
        $parapos->payment()->forPayment(pendingPayment())->refund(amount: '5');
        $this->fail('an error must be thrown');
    } catch (ParaposException $e) {
        expect($e->name)->toBe('')
            ->and($e->status)->toBe(422)
            ->and($e->problem['errors'])->toBe(['amount' => ['money']]);
    }

});

it('sends each later call with the payment\'s id and the customer\'s ip', function (string $method, array $arguments, string $uri, array $params) {

    $parapos = fakeParapos([[200, ['payment_id' => PARAPOS_ID, 'refund_status' => 'FULLY_REFUNDED', 'sellers' => []]]]);
    $payment = pendingPayment(['status' => PaymentStatus::PAYMENT_SUCCESS]);

    $parapos->payment()->forPayment($payment)->{$method}(...$arguments);

    expect(sent($parapos)[0])->toBe(['uri' => $uri, 'method' => 'POST', 'params' => ['payment_id' => PARAPOS_ID, ...$params]])
        // an answer without payment_status changes nothing
        ->and((int) $payment->fresh()->status)->toBe(PaymentStatus::PAYMENT_SUCCESS);

})->with([
    'capture in full' => ['postAuth', [], 'payment/post-auth', ['customer_ip' => '203.0.113.10']],
    'capture less, with a new split' => ['postAuth', ['amount' => '80.00', 'sellers' => [['seller_id' => 's-1', 'amount' => '80.00']]], 'payment/post-auth', ['customer_ip' => '203.0.113.10', 'amount' => '80.00', 'sellers' => [['seller_id' => 's-1', 'amount' => '80.00']]]],
    'cancel' => ['cancel', [], 'payment/cancel', ['customer_ip' => '203.0.113.10']],
    'refund' => ['refund', ['amount' => '25.50', 'tracking_id' => 'RF-1'], 'payment/refund', ['customer_ip' => '203.0.113.10', 'amount' => '25.50', 'tracking_id' => 'RF-1']],
    'reverse' => ['reverse', [], 'payment/reverse', ['customer_ip' => '203.0.113.10']],
    'reverse, naming the refund' => ['reverse', ['tracking_id' => 'RV-1'], 'payment/reverse', ['customer_ip' => '203.0.113.10', 'tracking_id' => 'RV-1']],
    'approve a pool payment' => ['approvePool', [['s-1', 's-2']], 'payment/approve-pool', ['seller_ids' => ['s-1', 's-2']]],
    'undo an approval' => ['undoApprovePool', [['s-1']], 'payment/undo-approve-pool', ['seller_ids' => ['s-1']]],
]);

it('saves a pre-authorisation as canceled when cancel gives it back', function () {

    $parapos = fakeParapos([[200, ['payment_id' => PARAPOS_ID, 'payment_status' => 'CANCELED', 'refund_status' => 'FULLY_CANCELED', 'transaction_id' => null]]]);
    $payment = pendingPayment(['status' => PaymentStatus::PAYMENT_POST_AUTH_PENDING]);

    $parapos->payment()->forPayment($payment)->cancel();

    expect((int) $payment->fresh()->status)->toBe(PaymentStatus::PAYMENT_CANCELED);

});

it('asks where a payment stands and saves it', function () {

    $parapos = fakeParapos([[200, ['payment_id' => PARAPOS_ID, 'payment_status' => 'SUCCESS', 'refund_status' => 'NOT_REFUNDED', 'amount' => '100.00']]]);
    $payment = pendingPayment(['status' => PaymentStatus::PAYMENT_TIMEOUT]);

    $result = $parapos->payment()->forPayment($payment)->checkStatus();

    expect(sent($parapos)[0])->toBe(['uri' => 'payment/'.PARAPOS_ID, 'method' => 'GET', 'params' => []])
        ->and($result['refund_status'])->toBe('NOT_REFUNDED')
        ->and((int) $payment->fresh()->status)->toBe(PaymentStatus::PAYMENT_SUCCESS);

});

it('refuses a call before a payment is named', function () {

    expect(fn () => fakeParapos()->payment()->provision())->toThrow(NoPaymentDefined::class);

});

it('creates and updates a seller and answers its id', function () {

    $parapos = fakeParapos([[200, ['seller_id' => 's-1']], [200, ['seller_id' => 's-1']]]);

    expect($parapos->seller()->create(['type' => 'COMPANY', 'name' => 'Acme']))->toBe('s-1')
        ->and($parapos->seller()->update('s-1', ['email' => 'a@acme.test']))->toBe('s-1')
        ->and(sent($parapos))->toBe([
            ['uri' => 'seller/create', 'method' => 'POST', 'params' => ['type' => 'COMPANY', 'name' => 'Acme']],
            ['uri' => 'seller/update', 'method' => 'POST', 'params' => ['seller_id' => 's-1', 'email' => 'a@acme.test']],
        ]);

});

it('has the numbers Parapos uses for a status', function () {

    expect(PaymentStatus::NAMES)->toBe([1 => 'PENDING', 2 => 'FAILURE', 3 => 'SUCCESS', 4 => 'PROVISION_PENDING', 5 => 'POST_AUTH_PENDING', 6 => 'EXPIRED', 7 => 'TIMEOUT', 8 => 'CANCELED']);

});

it('sets the webhook address and answers the secret Parapos made', function () {

    $parapos = fakeParapos([[200, ['url' => 'https://shop.test/parapos/webhook', 'enabled' => true, 'secret' => 'whsec_new']]]);

    $result = $parapos->webhook()->set('https://shop.test/parapos/webhook');

    expect(sent($parapos))->toBe([['uri' => 'webhook/set', 'method' => 'POST', 'params' => ['url' => 'https://shop.test/parapos/webhook']]])
        ->and($result['secret'])->toBe('whsec_new');

});

it('says which address is in the way, and replaces it only when asked', function () {

    $parapos = fakeParapos([
        [409, ['type' => 'urn:parapos:problem:webhook_address_taken', 'webhook_url' => 'https://other.test/hook']],
        [200, ['secret' => 'whsec_new']],
    ]);

    try {
        $parapos->webhook()->set('https://shop.test/parapos/webhook');
        $this->fail('no exception');
    } catch (ParaposException $exception) {
        expect($exception->name)->toBe('webhook_address_taken')
            ->and($exception->problem['webhook_url'])->toBe('https://other.test/hook');
    }

    $parapos->webhook()->set('https://shop.test/parapos/webhook', replace: true);

    expect(sent($parapos)[1]['params'])->toBe(['url' => 'https://shop.test/parapos/webhook', 'replace' => true]);

});

it('keeps a saved card\'s token on the payment, and a later answer without one leaves it', function () {

    $token = 'card_'.str_repeat('a', 26);
    $payment = pendingPayment();
    $parapos = fakeParapos([
        [200, ['payment_id' => PARAPOS_ID, 'payment_status' => 'POST_AUTH_PENDING', 'card_token' => $token]],
        [200, ['payment_id' => PARAPOS_ID, 'payment_status' => 'CANCELED', 'refund_status' => 'FULLY_CANCELED']],
    ]);

    // the bundled return route calls provision() and drops its answer: the row is where the application finds the token
    $parapos->payment()->forPayment($payment)->provision();

    expect($payment->fresh()->card_token)->toBe($token);

    $parapos->payment()->forPayment($payment)->cancel();

    expect($payment->fresh()->card_token)->toBe($token);

});

it('keeps no token for a payment that saved no card', function () {

    $payment = pendingPayment();
    $parapos = fakeParapos([[200, ['payment_id' => PARAPOS_ID, 'payment_status' => 'SUCCESS', 'card_token' => null]]]);

    $parapos->payment()->forPayment($payment)->provision();

    expect($payment->fresh()->card_token)->toBeNull();

});

it('still saves the status when the application\'s own payments table has no card_token column', function () {

    Schema::dropColumns('payments', ['card_token']);
    $payment = pendingPayment();
    $parapos = fakeParapos([[200, ['payment_id' => PARAPOS_ID, 'payment_status' => 'CANCELED', 'card_token' => 'card_'.str_repeat('a', 26)]]]);

    // seen on 2026-12-10: the save failed on the missing column and took the payment's status with it
    $parapos->payment()->forPayment($payment)->provision();

    expect((int) $payment->fresh()->status)->toBe(PaymentStatus::PAYMENT_CANCELED);

});
