<?php

namespace MedyaT\Parapos\Http;

use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\View as ViewFactory;
use MedyaT\Parapos\Concerns\RunsResponseMiddlewares;
use MedyaT\Parapos\Contracts\PaymentStatus;
use MedyaT\Parapos\Exceptions\ParaposException;
use MedyaT\Parapos\Models\Payment;
use MedyaT\Parapos\Parapos;

/**
 * Where the customer's browser lands after 3D Secure. Parapos posts `payment_id`, `tracking_id`, `payment_status`
 * and `hash`; the post travels through the browser, so nothing in it is believed before the hash is checked, and
 * the money moves only on the provision call made here.
 *
 * Extracted from the bundled route so a host app can register a second return route — its own URI, its own route
 * middleware, its own payment model and Parapos profile — by extending this class and overriding the accessors below.
 */
class HandleResponseAction
{
    use RunsResponseMiddlewares;

    public function __invoke(Request $request, string $hash, ?string $tenant = null): View
    {
        /*
         * Typed as the default model for static analysis only: a host model may be
         * any class, but the trait and contract oblige it to carry the same shape.
         */
        /** @var Payment $payment */
        $payment = $this->resolvePayment($hash);
        $parapos = $this->parapos();

        $paymentId = (string) $request->input('payment_id');
        $paymentStatus = (string) $request->input('payment_status');
        $expected = $parapos->config->returnHash($paymentId, $paymentStatus, (string) $request->input('tracking_id'));

        // a forged or foreign post changes nothing: the real one may still come
        abort_unless($paymentId === $payment->parapos_id && hash_equals($expected, (string) $request->input('hash')), 403);

        $resultMessage = null;

        // a return for a payment already settled (the webhook came first, or the post is repeated) only shows where it stands
        if ($payment->status === PaymentStatus::PAYMENT_PENDING) {
            $service = $parapos->payment()->forPayment($payment);

            if ($paymentStatus === PaymentStatus::NAMES[PaymentStatus::PAYMENT_PROVISION_PENDING]) {
                try {
                    $service->provision();
                } catch (ParaposException $e) {
                    // the refusal or the timeout is already saved on the payment
                    $resultMessage = $e->getMessage();
                }
            } elseif ($paymentStatus === PaymentStatus::NAMES[PaymentStatus::PAYMENT_FAILURE]) {
                try {
                    // the post says only "failed": Parapos is asked why (`response_code`, the bank's text)
                    $service->checkStatus();
                } catch (ParaposException) {
                    // the reason stays unknown; the signed post is enough to fail the payment
                }

                if ($payment->getAttribute('status') === PaymentStatus::PAYMENT_PENDING) {
                    $payment->status = PaymentStatus::PAYMENT_FAILURE;
                }
            }
            // any other status: Parapos could not read the bank's answer; the payment stays as it is and the webhook settles it

            // paid, but not by this call: the webhook settled it while provision was answered, and ran the steps
            if ($payment->getAttribute('status') !== PaymentStatus::PAYMENT_SUCCESS || $service->paidNow) {
                $this->runResponseMiddlewares($request, $payment);
            }

            $payment->save();
        }

        $finalResultCode = match (true) {
            in_array($payment->status, [PaymentStatus::PAYMENT_SUCCESS, PaymentStatus::PAYMENT_POST_AUTH_PENDING], true) => 'OK',
            // a payment that only saved a card: Parapos gave its reservation back, and the card is what was asked for
            $payment->status === PaymentStatus::PAYMENT_CANCELED && filled($payment->card_token) => 'OK',
            default => 'FAIL',
        };

        return ViewFactory::make($this->view(), [
            'id' => $payment->id,
            'hash' => $payment->response_hash,
            'result_code' => $finalResultCode,
            'status' => (int) $payment->getAttribute('status'),
            'result_message' => $payment->result_message ?? $resultMessage,
            'response_code' => $payment->response_code,
            'return_url' => $this->returnUrl($payment, $finalResultCode),
        ]);
    }

    protected function resolvePayment(string $hash): Model
    {
        $model = $this->model();

        /** @var Model $payment */
        $payment = $model::query()
            ->where('response_hash', $hash)
            ->firstOrFail();

        return $payment;
    }

    /**
     * The profile whose secret key checks the hash and whose API key calls provision
     */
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

    /**
     * Where the browser goes when the 3D page took the whole tab (no iframe, no WebView). `parapos.return_url` is a
     * template: `{id}`, `{hash}` (the payment's `response_hash`) and `{result}` (`OK` / `FAIL`) are filled in. Null
     * keeps the browser on this page. A host app overrides this to build the address per payment.
     */
    protected function returnUrl(Model $payment, string $resultCode): ?string
    {
        $template = config('parapos.return_url');

        if (! is_string($template) || $template === '') {
            return null;
        }

        return strtr($template, [
            '{id}' => rawurlencode((string) $payment->getKey()),
            '{hash}' => rawurlencode((string) $payment->getAttribute('response_hash')),
            '{result}' => $resultCode,
        ]);
    }

    protected function view(): string
    {
        /** @var string $view */
        $view = config('parapos.view', 'parapos::response');

        return $view;
    }
}
