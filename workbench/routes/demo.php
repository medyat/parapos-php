<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use MedyaT\Parapos\Exceptions\ParaposException;
use MedyaT\Parapos\Models\Payment;
use MedyaT\Parapos\Parapos;

// a marketplace payment: the amount halved between the two sellers named in DEMO_SELLERS (ids from seller()->create()), the second taking the odd cent
$sellers = fn (): array => array_values(array_filter(explode(',', (string) env('DEMO_SELLERS', ''))));
$halves = fn (string $amount): array => [$half = bcdiv($amount, '2', 2), bcsub($amount, $half, 2)];

/** A Parapos error as JSON, so the page can show its name */
$problem = fn (ParaposException $e) => response()->json(['error' => $e->name ?: 'http_'.$e->status, 'status' => $e->status, 'message' => $e->getMessage(), 'problem' => $e->problem], 422);

Route::view('/demo', 'demo::shop', ['vault' => env('VAULT_INGEST_URL', 'http://127.0.0.1:8080')]);

Route::post('/demo/init', function (Request $request, Parapos $parapos) use ($problem, $halves) {
    try {
        $service = $parapos->payment()->addPayment(client_ip: (string) $request->ip(), amount: (string) $request->input('amount'), request_code: 'DEMO-'.now()->format('ymdHis'), is_pre_auth: $request->boolean('pre_auth'));
        $init = $service->init(bin: (string) $request->input('bin'), sub_amounts: $request->boolean('marketplace') ? $halves((string) $request->input('amount')) : []);
    } catch (ParaposException $e) {
        return $problem($e);
    }

    return ['id' => $service->payment->getKey(), 'ticket' => $init['ticket'], 'installments' => $init['installments']];
});

Route::post('/demo/pay', function (Request $request, Parapos $parapos) use ($problem, $sellers, $halves) {
    try {
        $result = $parapos->payment()->forPayment(Payment::query()->findOrFail($request->input('id')))->pay(
            card_token: (string) $request->input('token'),
            last4: (string) $request->input('last4'),
            installment: (int) $request->input('installment'),
            amount: (string) $request->input('amount'),
            sellers: $request->boolean('marketplace') ? array_map(fn (string $id, string $share) => ['seller_id' => $id, 'amount' => $share], $sellers(), $halves((string) $request->input('amount'))) : [],
            save_card: $request->boolean('save_card'),
            consent_version: $request->boolean('save_card') ? 'demo-1' : null,
            three_d_secure: ! $request->boolean('non_secure'),
        );
    } catch (ParaposException $e) {
        return $problem($e);
    }

    return ['url' => $result['next_action']['url'] ?? null, 'payment_status' => $result['payment_status'] ?? null, 'card_token' => $result['card_token'] ?? null];
});

// ?do=check | provision | cancel | refund | reverse | post-auth | approve-pool | undo-approve-pool (&sellers=id,id; default DEMO_SELLERS)
Route::get('/demo/payment/{id}', function (Request $request, Parapos $parapos, string $id) use ($problem, $sellers) {
    $payment = Payment::query()->findOrFail($id);
    $service = $parapos->payment()->forPayment($payment);

    try {
        $answer = match ($request->query('do')) {
            'check' => $service->checkStatus(),
            'provision' => $service->provision(),
            'cancel' => $service->cancel(),
            'refund' => $service->refund(amount: (string) $request->query('amount', (string) $payment->amount)),
            'reverse' => $service->reverse(),
            'post-auth' => $service->postAuth(),
            'approve-pool' => $service->approvePool($request->filled('sellers') ? explode(',', (string) $request->query('sellers')) : $sellers()),
            'undo-approve-pool' => $service->undoApprovePool($request->filled('sellers') ? explode(',', (string) $request->query('sellers')) : $sellers()),
            default => null,
        };
    } catch (ParaposException $e) {
        return $problem($e);
    }

    return ['payment' => $payment->fresh()->makeVisible('response_hash'), 'status_name' => Payment::NAMES[$payment->fresh()->status] ?? null, 'answer' => $answer];
});
