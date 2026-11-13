<?php

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use MedyaT\Parapos\Middlewares\VerifyResponseMiddlewareInterface;
use MedyaT\Parapos\Models\Payment;

/**
 * A host's own check after the return route has charged the payment: it may still mark the payment failed
 * (stock ran out, the order was cancelled meanwhile), and the page the customer sees must say what was saved.
 */
class DowngradeToFailMiddleware implements VerifyResponseMiddlewareInterface
{
    public function __invoke(Request $request, Model $payment)
    {
        $payment->status = Payment::PAYMENT_FAILURE;
    }
}

class DowngradeToFailWithMessageMiddleware implements VerifyResponseMiddlewareInterface
{
    public function __invoke(Request $request, Model $payment)
    {
        $payment->status = Payment::PAYMENT_FAILURE;
        $payment->result_message = 'Kart Sahibine Açık Olmayan İşlem';
    }
}

class NoopResponseMiddleware implements VerifyResponseMiddlewareInterface
{
    public function __invoke(Request $request, Model $payment) {}
}

beforeEach(function () {
    config()->set('parapos.route_middlewares', []);
    app()->make('router')->middlewareGroup('parapos-middleware', config('parapos.route_middlewares'));
});

/** The customer returns with 3D Secure passed, and the provision call the route makes answers $provision */
function returnAfterProvision(array $middlewares, array $provision, array $attributes = []): array
{
    config()->set('parapos.response_middlewares', $middlewares);
    fakeParapos([$provision]);
    $payment = pendingPayment($attributes);

    return [test()->post('/parapos/response/'.$payment->response_hash, returnPost($payment, 'PROVISION_PENDING'))->assertOk(), $payment->refresh()];
}

it('shows FAIL when a response middleware downgrades a charged payment', function (string $charged) {

    [$response, $payment] = returnAfterProvision([DowngradeToFailMiddleware::class], [200, ['payment_status' => $charged]]);

    expect($payment->status)->toBe(Payment::PAYMENT_FAILURE);

    // the page is what gets postMessage'd to the parent window: it must say what was saved
    $response->assertSee("'result_code': 'FAIL'", false);
    $response->assertDontSee("'result_code': 'OK'", false);

})->with(['SUCCESS', 'POST_AUTH_PENDING']);

it('shows OK when a response middleware leaves a charged payment as it is', function (string $charged, int $status) {

    [$response, $payment] = returnAfterProvision([NoopResponseMiddleware::class], [200, ['payment_status' => $charged]]);

    expect($payment->status)->toBe($status);
    $response->assertSee("'result_code': 'OK'", false);

})->with([['SUCCESS', Payment::PAYMENT_SUCCESS], ['POST_AUTH_PENDING', Payment::PAYMENT_POST_AUTH_PENDING]]);

it('shows the message a response middleware sets', function () {

    [$response, $payment] = returnAfterProvision([DowngradeToFailWithMessageMiddleware::class], [200, ['payment_status' => 'SUCCESS']]);

    expect($payment->status)->toBe(Payment::PAYMENT_FAILURE)
        ->and($payment->result_message)->toBe('Kart Sahibine Açık Olmayan İşlem');

    $response->assertSee("'result_code': 'FAIL'", false);
    $response->assertSee("'result_message': 'Kart Sahibine Açık Olmayan İşlem'", false);

});
