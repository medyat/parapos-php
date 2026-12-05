<?php

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use MedyaT\Parapos\Contracts\PaymentStatus;
use MedyaT\Parapos\Exceptions\ParaposException;
use MedyaT\Parapos\Middlewares\VerifyResponseMiddlewareInterface;
use MedyaT\Parapos\Models\Payment;

/**
 * The host's steps after a payment (its order, its voucher) run in `response_middlewares`. The return route and the
 * webhook may both learn that a payment is paid, at the same moment: the steps must run for exactly one of them.
 */
class CountingResponseMiddleware implements VerifyResponseMiddlewareInterface
{
    /** @var list<int> the status of the payment at each run */
    public static array $runs = [];

    public function __invoke(Request $request, Model $payment)
    {
        self::$runs[] = (int) $payment->status;
    }
}

const SETTLE_SECRET = 'whsec_c2VjcmV0LWJ5dGVzLW9mLXRoZS13ZWJob29r';

beforeEach(function () {
    CountingResponseMiddleware::$runs = [];
    config()->set('parapos.route_middlewares', []);
    config()->set('parapos.response_middlewares', [CountingResponseMiddleware::class]);
    app()->make('router')->middlewareGroup('parapos-middleware', []);
    fakeParapos([], ['webhookSecret' => SETTLE_SECRET]);
});

function webhook(Model $payment, string $status, string $path = '/parapos/webhook')
{
    $body = (string) json_encode(['type' => 'payment.updated', 'data' => ['payment_id' => $payment->parapos_id, 'payment_status' => $status]]);
    $timestamp = time();

    return test()->call('POST', $path, [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_WEBHOOK_ID' => 'msg_1',
        'HTTP_WEBHOOK_TIMESTAMP' => (string) $timestamp,
        'HTTP_WEBHOOK_SIGNATURE' => 'v1,'.base64_encode(hash_hmac('sha256', "msg_1.{$timestamp}.{$body}", base64_decode(substr(SETTLE_SECRET, 6)), true)),
    ], $body);
}

it('runs the host\'s steps when a webhook settles a payment as paid, and only the first time', function () {

    $payment = pendingPayment(['status' => PaymentStatus::PAYMENT_TIMEOUT]);

    webhook($payment, 'SUCCESS')->assertNoContent();
    webhook($payment, 'SUCCESS')->assertNoContent();

    expect(CountingResponseMiddleware::$runs)->toBe([PaymentStatus::PAYMENT_SUCCESS]);

});

it('does not run the host\'s steps for a webhook that is not a payment', function (string $status) {

    $payment = pendingPayment(['status' => PaymentStatus::PAYMENT_TIMEOUT]);

    webhook($payment, $status)->assertNoContent();

    expect(CountingResponseMiddleware::$runs)->toBe([]);

})->with(['FAILURE', 'EXPIRED', 'POST_AUTH_PENDING']);

it('leaves the 3D-passed step to the return route: that webhook changes nothing', function () {

    $parapos = fakeParapos([[200, ['payment_status' => 'SUCCESS']]], ['webhookSecret' => SETTLE_SECRET]);
    $payment = pendingPayment();

    webhook($payment, 'PROVISION_PENDING')->assertNoContent();

    expect((int) $payment->fresh()->status)->toBe(PaymentStatus::PAYMENT_PENDING);

    // the browser arrives after the webhook and can still charge
    $this->post('/parapos/response/'.$payment->response_hash, returnPost($payment, 'PROVISION_PENDING'))
        ->assertOk()
        ->assertSee('"result_code":"OK"', false);

    expect(sent($parapos))->toHaveCount(1)
        ->and(CountingResponseMiddleware::$runs)->toBe([PaymentStatus::PAYMENT_SUCCESS]);

});

it('runs the host\'s steps once when the webhook says paid while the return route is still charging', function () {

    $payment = pendingPayment();
    // Parapos charged and sent its webhook before our provision call got its answer
    fakeParapos([function () use ($payment) {
        webhook($payment, 'SUCCESS')->assertNoContent();

        return [200, ['payment_status' => 'SUCCESS']];
    }], ['webhookSecret' => SETTLE_SECRET]);

    $this->post('/parapos/response/'.$payment->response_hash, returnPost($payment, 'PROVISION_PENDING'))
        ->assertOk()
        ->assertSee('"result_code":"OK"', false);

    expect(CountingResponseMiddleware::$runs)->toBe([PaymentStatus::PAYMENT_SUCCESS])
        ->and((int) $payment->fresh()->status)->toBe(PaymentStatus::PAYMENT_SUCCESS);

});

it('runs the host\'s steps when a charge nobody answered is settled as paid later', function () {

    fakeParapos([new ParaposException(['type' => 'urn:parapos:problem:connection_error', 'title' => 'timed out'], 0)], ['webhookSecret' => SETTLE_SECRET]);
    $payment = pendingPayment();

    // the page is told the status too: a timeout is not a refusal, the customer must not pay again
    $this->post('/parapos/response/'.$payment->response_hash, returnPost($payment, 'PROVISION_PENDING'))
        ->assertOk()
        ->assertSee('"result_code":"FAIL","status":7', false);

    expect(CountingResponseMiddleware::$runs)->toBe([PaymentStatus::PAYMENT_TIMEOUT]);

    webhook($payment, 'SUCCESS')->assertNoContent();

    expect(CountingResponseMiddleware::$runs)->toBe([PaymentStatus::PAYMENT_TIMEOUT, PaymentStatus::PAYMENT_SUCCESS])
        ->and((int) Payment::query()->findOrFail($payment->id)->status)->toBe(PaymentStatus::PAYMENT_SUCCESS);

});

it('takes the tenant in the webhook address, as the return route does', function () {

    $payment = pendingPayment(['status' => PaymentStatus::PAYMENT_TIMEOUT]);

    webhook($payment, 'SUCCESS', '/parapos/webhook/tenant-7')->assertNoContent();

    expect((int) $payment->fresh()->status)->toBe(PaymentStatus::PAYMENT_SUCCESS);

});
