<?php

use Illuminate\Support\Facades\Route;
use MedyaT\Parapos\Contracts\PaymentStatus;
use MedyaT\Parapos\Models\Payment;
use Tests\TestCustomPayment;
use Tests\TestCustomResponseController;

beforeEach(function (): void {
    TestCustomPayment::createTable();
    config()->set('parapos.route_middlewares', []);
    app()->make('router')->middlewareGroup('parapos-middleware', []);
    // every return here passed 3D Secure, and the provision call the route makes succeeds
    fakeParapos(array_fill(0, 3, [200, ['payment_status' => 'SUCCESS']]));
});

it('resolves the configured model in the bundled callback route', function () {

    config()->set('parapos.model', TestCustomPayment::class);

    $payment = new TestCustomPayment;
    $payment->parapos_id = 'p-payment';
    $payment->status = PaymentStatus::PAYMENT_PENDING;
    $payment->save();

    $this->post('/parapos/response/'.$payment->response_hash, returnPost($payment, 'PROVISION_PENDING'))->assertOk();

    expect($payment->fresh()->status)->toBe(PaymentStatus::PAYMENT_SUCCESS);

});

it('does not read the default model table when another model is configured', function () {

    config()->set('parapos.model', TestCustomPayment::class);

    $decoy = new Payment;
    $decoy->parapos_id = 'p-decoy';
    $decoy->response_hash = 'SHARED';
    $decoy->status = PaymentStatus::PAYMENT_PENDING;
    $decoy->save();

    $this->post('/parapos/response/SHARED', returnPost($decoy, 'PROVISION_PENDING'))->assertNotFound();

    expect($decoy->fresh()->status)->toBe(PaymentStatus::PAYMENT_PENDING);

});

it('lets a host register a second route against its own model', function () {

    config()->set('parapos.model', Payment::class);

    Route::post('custom/response/{hash}', TestCustomResponseController::class);

    $custom = new TestCustomPayment;
    $custom->parapos_id = 'p-custom';
    $custom->status = PaymentStatus::PAYMENT_PENDING;
    $custom->save();

    $default = new Payment;
    $default->parapos_id = 'p-default';
    $default->response_hash = $custom->response_hash;
    $default->status = PaymentStatus::PAYMENT_PENDING;
    $default->save();

    $this->post('/custom/response/'.$custom->response_hash, returnPost($custom, 'PROVISION_PENDING'))->assertOk();

    expect($custom->fresh()->status)->toBe(PaymentStatus::PAYMENT_SUCCESS)
        ->and($default->fresh()->status)->toBe(PaymentStatus::PAYMENT_PENDING);

});

it('leaves the global config untouched after a host route runs', function () {

    config()->set('parapos.model', Payment::class);

    Route::post('custom/response/{hash}', TestCustomResponseController::class);

    $custom = new TestCustomPayment;
    $custom->parapos_id = 'p-custom';
    $custom->status = PaymentStatus::PAYMENT_PENDING;
    $custom->save();

    $this->post('/custom/response/'.$custom->response_hash, returnPost($custom, 'PROVISION_PENDING'))->assertOk();

    expect(config('parapos.model'))->toBe(Payment::class);

});
