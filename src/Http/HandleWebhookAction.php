<?php

namespace MedyaT\Parapos\Http;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use MedyaT\Parapos\Concerns\RunsResponseMiddlewares;
use MedyaT\Parapos\Contracts\PaymentStatus;
use MedyaT\Parapos\Models\Payment;
use MedyaT\Parapos\Parapos;

/**
 * Parapos's `payment.updated` webhook: every change of a payment, including the ones nobody called for (a timeout
 * that settled, an expiry). Signed as Standard Webhooks (standardwebhooks.com).
 *
 * A delivery that settles a payment as paid runs the host's `response_middlewares`, as the return route does; only
 * one of the two runs them for a payment.
 *
 * A host app with a second profile extends this class and overrides parapos(), model() and responseMiddlewares(), as
 * with the return route.
 */
class HandleWebhookAction
{
    use RunsResponseMiddlewares;

    /** How old a delivery may be, in seconds: an older one may be a replay */
    private const int TOLERANCE = 300;

    public function __invoke(Request $request): Response
    {
        $parapos = $this->parapos();
        $id = $request->headers->get('webhook-id', '');
        $timestamp = $request->headers->get('webhook-timestamp', '');
        $secret = $parapos->config->webhookSecret;

        abort_if($secret === '' || abs(time() - (int) $timestamp) > self::TOLERANCE, 401);

        $expected = 'v1,'.base64_encode(hash_hmac('sha256', "{$id}.{$timestamp}.{$request->getContent()}", base64_decode(substr($secret, strlen('whsec_'))), true));
        // one signature per secret in use: two while a secret is being renewed
        $signed = collect(explode(' ', (string) $request->headers->get('webhook-signature', '')))
            ->contains(fn (string $signature): bool => hash_equals($expected, $signature));

        abort_unless($signed, 401);

        $data = (array) $request->input('data');

        // one webhook address receives test and live events: a test payment must never touch a live order
        $environment = $parapos->config->environment();
        if ($environment !== null && isset($data['environment']) && $data['environment'] !== $environment) {
            return new Response(status: 204);
        }

        $model = $this->model();
        $payment = $model::query()->where('parapos_id', (string) ($data['payment_id'] ?? ''))->first();

        // an unknown payment is still acknowledged, or Parapos would keep sending it
        // "3D Secure passed" is the return route's to act on: saved here, it would no longer find its pending payment
        if ($payment instanceof Model && ($data['payment_status'] ?? null) !== PaymentStatus::NAMES[PaymentStatus::PAYMENT_PROVISION_PENDING]) {
            $service = $parapos->payment()->forPayment($payment);
            $service->remember($data);

            // settled as paid by this delivery (a timeout that went through, a customer who never came back)
            if ($service->paidNow) {
                $this->runResponseMiddlewares($request, $payment);
                $payment->save();
            }
        }

        return new Response(status: 204);
    }

    protected function parapos(): Parapos
    {
        return app(Parapos::class);
    }

    /**
     * @return class-string<Model>
     */
    protected function model(): string
    {
        /** @var class-string<Model> $model */
        $model = config('parapos.model', Payment::class);

        return $model;
    }
}
