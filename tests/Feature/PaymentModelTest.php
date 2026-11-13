<?php

use MedyaT\Parapos\Models\Payment;

test('confirm environment is set to testing', function () {
    expect(config('app.env'))->toBe('workbench');
});

it('can create payment', function () {

    $payment = new Payment;

    $payment->parapos_id = 'ok';

    expect($payment->response_hash)->toBeNull();

    $payment->save();

    expect($payment->exists())->toBeTrue();

    expect($payment->response_hash)
        ->toBeString()
        ->toHaveLength(20);

});
