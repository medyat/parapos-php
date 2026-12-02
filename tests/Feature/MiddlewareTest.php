<?php

use MedyaT\Parapos\Config\HttpRequest;
use MedyaT\Parapos\Models\Payment;

it('runs a host middleware around a call', function () {

    $parapos = fakeParapos([[200, ['payment_id' => 'p-1', 'installments' => []]]]);
    $seen = [];

    $parapos->payment()
        ->middleware(function (HttpRequest $request, Closure $next) use (&$seen) {
            $seen[] = $request->uri;

            return $next($request);
        })
        ->addPayment(client_ip: '127.0.0.1', amount: '123.45')
        ->init(bin: '45438800');

    expect($seen)->toBe(['payment/init'])
        ->and(Payment::count())->toBe(1);

});
