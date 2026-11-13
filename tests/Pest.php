<?php

use Tests\TestCase;

uses(TestCase::class)->in(__DIR__);

/**
 * A Parapos bound in the container whose HTTP client answers from a list, in order, and records what was sent.
 * An answer is [http status, body]; a Throwable is thrown instead (nobody answered).
 *
 * @param  array<int, array{0: int, 1: array<string, mixed>}|\Throwable>  $answers
 * @param  array<string, mixed>  $config
 */
function fakeParapos(array $answers = [], array $config = []): \MedyaT\Parapos\Parapos
{
    $config = new \MedyaT\Parapos\Config\Config(['apiUrl' => 'https://parapos.test', 'apiKey' => 'key-1', 'secretKey' => 'secret-1', ...$config]);
    $http = Mockery::mock('\MedyaT\Parapos\Config\Http[call]', [$config]);
    $http->sent = [];
    $http->shouldReceive('call')->andReturnUsing(function ($payment, $uri, $method, $headers, $params = []) use ($http, &$answers) {
        $http->sent[] = ['uri' => $uri, 'method' => $method, 'params' => $params];
        $answer = array_shift($answers) ?? [200, []];

        if ($answer instanceof \Throwable) {
            throw $answer;
        }

        return new \MedyaT\Parapos\Config\HttpResponse($payment, (string) json_encode($answer[1]), ['http_code' => $answer[0]]);
    });

    $parapos = new \MedyaT\Parapos\Parapos($config, $http);
    app()->instance(\MedyaT\Parapos\Parapos::class, $parapos);

    return $parapos;
}

/** What the fake client was asked, in order */
function sent(\MedyaT\Parapos\Parapos $parapos): array
{
    return $parapos->payment()->http->sent;
}

/**
 * The post that brings the customer back from 3D Secure, signed as Parapos signs it: the recipe is written out here
 * on purpose, so a change to it in the package fails the tests
 *
 * @return array<string, string>
 */
function returnPost(\Illuminate\Database\Eloquent\Model $payment, string $status, string $secret = 'secret-1'): array
{
    $trackingId = (string) ($payment->request_code ?? $payment->response_hash);

    return [
        'payment_id' => (string) $payment->parapos_id,
        'tracking_id' => $trackingId,
        'payment_status' => $status,
        'hash' => base64_encode(hash_hmac('sha256', "{$payment->parapos_id}.{$status}.{$trackingId}", $secret, true)),
    ];
}

/** A pending payment that Parapos already knows */
function pendingPayment(array $attributes = [], string $model = \MedyaT\Parapos\Models\Payment::class): \Illuminate\Database\Eloquent\Model
{
    $payment = new $model;
    $payment->forceFill(['status' => \MedyaT\Parapos\Contracts\PaymentStatus::PAYMENT_PENDING, 'parapos_id' => '01a1d69e-2ae9-72dc-bf73-be1e53ceb3d5', 'ip' => '203.0.113.10', ...$attributes]);
    $payment->save();

    return $payment;
}
