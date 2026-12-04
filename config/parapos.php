<?php

use MedyaT\Parapos\Middlewares\VerifyResponseMiddleware;
use MedyaT\Parapos\Models\Payment;

return [
    /*
     * The Eloquent model backing the `payments` table. Point this at your own
     * model (e.g. a uuid-keyed, tenant-aware one) as long as it
     * `use`s MedyaT\Parapos\Concerns\InteractsWithParaposPayment and
     * `implements` MedyaT\Parapos\Contracts\PaymentStatus.
     */
    'model' => Payment::class,

    /*
     * Register the package's default (bigint) payments migration. Set to false
     * when the host app owns the schema — e.g. a uuid primary key with a
     * tenant_id column — and provides its own migration instead.
     */
    'load_migrations' => true,

    /*
     * Register the bundled 3D callback route. Set to false when the host app
     * registers its own — e.g. more than one, against different models — using
     * MedyaT\Parapos\Http\HandleResponseAction.
     */
    'register_routes' => true,

    /*
     * Where Parapos answers, without the version: the package adds /v1. Test and live
     * payments share it; the API key decides which they are.
     */
    'apiUrl' => '',
    'apiKey' => '',
    'secretKey' => '',

    /*
     * The `whsec_…` secret the panel shows for the webhook. Parapos posts every
     * change of a payment to `parapos/webhook`; without the secret each one is refused.
     */
    'webhookSecret' => '',
    'language' => 'tr',
    'response_middlewares' => [
        VerifyResponseMiddleware::class,
    ],
    'route_middlewares' => [],
    'response_url' => 'parapos/response/{hash}/{tenant?}',
    /*
     * Where the browser goes after 3D Secure when the bank's page took the whole tab instead of staying in your iframe
     * or the app's WebView: `{id}`, `{hash}` and `{result}` (OK / FAIL) are filled in. Null leaves it on the response
     * page. Example: 'https://shop.test/payments/{id}/{hash}'.
     */
    'return_url' => null,
    'view' => 'parapos::response',
    'tenant' => null,
];
