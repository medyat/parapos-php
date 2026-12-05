<?php

use Illuminate\Database\Eloquent\Model;
use MedyaT\Parapos\Config\Config;
use MedyaT\Parapos\Config\HttpResponse;
use MedyaT\Parapos\Contracts\PaymentStatus;
use MedyaT\Parapos\Models\Payment;
use MedyaT\Parapos\Parapos;
use Tests\TestCase;

uses(TestCase::class)->in(__DIR__);

/**
 * A Parapos bound in the container whose HTTP client answers from a list, in order, and records what was sent.
 * An answer is [http status, body]; a Throwable is thrown instead (nobody answered); a Closure runs when the call is
 * made and gives the answer (something else happens while Parapos is asked).
 *
 * @param  array<int, array{0: int, 1: array<string, mixed>}|Throwable|Closure>  $answers
 * @param  array<string, mixed>  $config
 */
function fakeParapos(array $answers = [], array $config = []): Parapos
{
    $config = new Config(['apiUrl' => 'https://parapos.test', 'apiKey' => 'key-1', 'secretKey' => 'secret-1', ...$config]);
    $http = Mockery::mock('\MedyaT\Parapos\Config\Http[call]', [$config]);
    $http->sent = [];
    $http->shouldReceive('call')->andReturnUsing(function ($payment, $uri, $method, $headers, $params = []) use ($http, &$answers) {
        $http->sent[] = ['uri' => $uri, 'method' => $method, 'params' => $params];
        $answer = array_shift($answers) ?? [200, []];

        if ($answer instanceof Closure) {
            $answer = $answer();
        }

        if ($answer instanceof Throwable) {
            throw $answer;
        }

        return new HttpResponse($payment, (string) json_encode($answer[1]), ['http_code' => $answer[0]]);
    });

    $parapos = new Parapos($config, $http);
    app()->instance(Parapos::class, $parapos);

    return $parapos;
}

/** What the fake client was asked, in order */
function sent(Parapos $parapos): array
{
    return $parapos->payment()->http->sent;
}

/**
 * The post that brings the customer back from 3D Secure, signed as Parapos signs it: the recipe is written out here
 * on purpose, so a change to it in the package fails the tests
 *
 * @return array<string, string>
 */
function returnPost(Model $payment, string $status, string $secret = 'secret-1'): array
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
function pendingPayment(array $attributes = [], string $model = Payment::class): Model
{
    $payment = new $model;
    $payment->forceFill(['status' => PaymentStatus::PAYMENT_PENDING, 'parapos_id' => '01a1d69e-2ae9-72dc-bf73-be1e53ceb3d5', 'ip' => '203.0.113.10', ...$attributes]);
    $payment->save();

    return $payment;
}
