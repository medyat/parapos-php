
------
This package provides php client for Parapos API.

> **Requires [PHP 8.3+](https://php.net/releases/)**

> Upgrading a major version? See [UPGRADE.md](UPGRADE.md).

## What 5.0 is

5.0 speaks the Parapos v2 merchant API. 4.x speaks v1 and stays for applications on v1: see
[UPGRADE.md](UPGRADE.md#upgrading-from-40-to-50).

- **The card never passes through your server.** The customer's browser sends it to the Parapos vault and your
  server only sees a token.
- **Every 3D payment is 3D Secure**: the bank only checks the cardholder and nothing is charged until `provision`,
  which the bundled return route calls for you.
- **Money is a decimal string** (`'1899.00'`), never a float.

## Configuration

```php
// config/parapos.php
'apiUrl' => env('PARAPOS_API_URL'),        // without the version; test and live share it, the key decides
'apiKey' => env('PARAPOS_API_KEY'),
'secretKey' => env('PARAPOS_SECRET_KEY'),
'webhookSecret' => env('PARAPOS_WEBHOOK_SECRET'), // whsec_…, from the panel
```

The package registers two routes. Exclude both from CSRF protection, and set the second as your webhook address
in the panel:

| Route | Who posts to it |
|---|---|
| `POST parapos/response/{hash}/{tenant?}` | the customer's browser, coming back from 3D Secure |
| `POST parapos/webhook/{tenant?}` | Parapos, on every change of a payment |

One webhook address receives the events of test and live keys alike; each says its `environment`. The webhook route
drops an event of the other environment than its own key's (`pp_test_…` or `pp_live_…`), so a test payment never
touches a live order. An app that handles webhooks itself must do the same.

Parapos does not keep test data: a payment made with a test key is deleted 30 days after it was made (a later call
about it answers `not_found`), and a card saved with a test key stops working 30 days after it was saved
(`card_token_invalid`). Live payments and cards are not affected.

## A payment, step by step

```php
use MedyaT\Parapos\Exceptions\ParaposException;
use MedyaT\Parapos\Parapos;

$parapos = app(Parapos::class);

// 0. The customer typed the card's first 8 digits: ask what the card may pay with.
//    Nothing is saved and no payment starts at Parapos, so ask it as often as the card changes.
$offer = $parapos->payment()->installments(bin: '45438800', amount: '1899.00');
// $offer['installments'] => [['installment' => 3, 'monthly_amount' => '650.00', 'total_amount' => '1950.00', 'ratio' => '2.69'], …]

// 1. The customer pressed "pay": start the payment. This saves a row in `payments` and answers a ticket that lives
//    15 minutes, and the installments again: if the chosen one's total changed since step 0, show the new one first.
$service = $parapos->payment()->addPayment(client_ip: $request->ip(), amount: '1899.00', request_code: 'ORDER-99');
$init = $service->init(bin: '45438800');
$payment = $service->payment;
// $init['installments'] => as in step 0
// $init['ticket']       => for step 2
// $init['vault_url']    => where the browser sends the card in step 2; nothing to configure
```

```js
// 2. In the browser: send the card to the vault with the ticket. Your server never sees it.
const response = await fetch(vault_url + '/v1/tokens', { // vault_url and ticket from init's answer
  method: 'POST',
  headers: { 'Content-Type': 'application/json', Authorization: 'Bearer ' + ticket },
  body: JSON.stringify({ card: { number, exp_month, exp_year, cvv, holder_name } }),
})
const { token, last4 } = await response.json() // token is temp_…: post it and last4 to your server
```

```php
// 3. Pay with the token and the chosen installment's total_amount; send the browser to the bank.
$result = $parapos->payment()->forPayment($payment)->pay(card_token: $token, last4: $last4, installment: 3, amount: '1950.00');

return redirect()->away($result['next_action']['url']);

// 4. The customer comes back to parapos/response/{hash}. The package checks the hash of the post, calls
//    provision, saves the status and renders the result page (config('parapos.view')), which posts
//    { type: 'paymentResponse', id, hash, result_code: 'OK' | 'FAIL', result_message, status, response_code } to the parent window
//    (an iframe) and to window.ReactNativeWebView (a mobile app). When the bank's page took the whole tab,
//    neither is there: the page goes to config('parapos.return_url'), e.g.
//    'https://shop.test/payments/{id}/{hash}?result={result}' (null: it stays on the page).
```

Later, on a payment row of yours:

```php
$service = $parapos->payment()->forPayment($payment);

$service->postAuth();                       // capture a pre-authorisation (addPayment(is_pre_auth: true))
$service->postAuth(amount: '80.00');        // or less than was reserved
$service->cancel();                         // void, inside the provider's day the payment was paid in (ends at midnight Istanbul time, at Moka 22:00); or give back a pre-authorisation not captured yet, on any day
$service->refund(amount: '25.50');          // once that day has ended; IN_PROGRESS until the provider confirms (webhook)
$service->reverse();                        // undo without choosing: void while possible, else refund everything left; refund_status tells which
$service->approvePool($sellerIds);          // marketplace: release a held payment to sellers
$service->undoApprovePool($sellerIds);
$service->checkStatus();                    // ask Parapos where the payment stands, and save it

$sellerId = $parapos->seller()->create([...]);   // marketplace sellers; pay(sellers: [...]) names them
$parapos->seller()->update($sellerId, ['email' => '…']);

// set the webhook from your own system instead of the Parapos panel; store the secret, it is answered once.
// A 409 ParaposException named webhook_address_taken means another address is set: replace: true takes it over
$secret = $parapos->webhook()->set(route('parapos.webhook'))['secret'];
```

## Statuses

`payments.status` is an integer with the numbers Parapos itself uses (`MedyaT\Parapos\Contracts\PaymentStatus`):

| | | |
|---|---|---|
| 1 | `PAYMENT_PENDING` | started, the customer is at the bank's page or has not paid yet |
| 2 | `PAYMENT_FAILURE` | 3D Secure failed or the bank refused |
| 3 | `PAYMENT_SUCCESS` | charged |
| 4 | `PAYMENT_PROVISION_PENDING` | 3D Secure passed, not charged yet |
| 5 | `PAYMENT_POST_AUTH_PENDING` | a pre-authorisation holds the amount; `postAuth()` captures it |
| 6 | `PAYMENT_EXPIRED` | the customer never came back, and nothing was charged. Where the provider had already charged at 3D Secure, the webhook sets `PAYMENT_SUCCESS` (or `PAYMENT_POST_AUTH_PENDING`) instead |
| 7 | `PAYMENT_TIMEOUT` | nobody answered a charge: the outcome is unknown |
| 8 | `PAYMENT_CANCELED` | a pre-authorisation given back by `cancel()` before any capture: nothing was charged |

**Never charge a `PAYMENT_TIMEOUT` payment again.** Parapos asks the bank and settles it; the webhook then saves
the result, and `checkStatus()` asks on demand. A webhook that settles a payment as paid runs your
`response_middlewares`, as the return route does; only one of the two runs them for a payment.

## Errors

An error answer is thrown as a `ParaposException`. Branch on `name`, never on the message:

```php
try {
    $service->refund(amount: '25.50');
} catch (ParaposException $e) {
    $e->name;     // 'not_suitable_for_refund'; '' when the status says it all (404, a 422 validation error, 500)
    $e->status;   // the HTTP status; 0 when nobody answered
    $e->problem;  // the whole body: 'errors' (field => failed rules), 'payment_status', 'provider_error_code', …
    $e->getMessage(); // a sentence in config('parapos.language'), for a log
}
```

| Status | What to do |
|---|---|
| 402 | the bank refused: ask for another card |
| 409 | the payment's own state forbids the call |
| 422 | fix the request |
| 502 | the provider answered something unusable; the call may be sent again |
| 504, 0 | the outcome is unknown: do not charge again |

## Using your own payment model

Point `config('parapos.model')` at your own Eloquent model (e.g. a uuid-keyed, tenant-aware one). It must `use MedyaT\Parapos\Concerns\InteractsWithParaposPayment` and `implement MedyaT\Parapos\Contracts\PaymentStatus`:

```php
// config/parapos.php
'model' => \App\Models\Payment::class,

// Set to false when your app owns the payments schema
// (e.g. uuid primary key) and ships its own migration.
'load_migrations' => false,
```

The bundled (bigint) migration can be published as a starting point:

```bash
php artisan vendor:publish --tag=parapos-migrations
```

## Running two profiles in one application

Global config assumes one profile per process. When an application collects on more than one — say
a tenant context and an admin context sharing the same workers — pass the profile to `Parapos`
instead, and nothing has to be written to global config (writes that would otherwise leak from one
request into the next under Octane or a queue worker):

```php
$parapos = new Parapos([
    'apiKey' => '...',
    'secretKey' => '...',
    'model' => \App\Models\Landlord\LandlordCardPayment::class,
    'response_url' => 'landlord/parapos/response/{hash}',
    'appUrl' => 'https://admin.example.com',
]);
```

`model`, `response_url`, `tenant` and `appUrl` each fall back to `config('parapos.*')` (and
`config('app.url')`) when omitted, so an application with a single profile needs no changes.

The return from 3D Secure needs a matching route. Extend `HandleResponseAction`, override what differs
(`parapos()` for the profile whose keys check the hash and call provision), and register it wherever you like:

```php
class LandlordParaposResponseController extends \MedyaT\Parapos\Http\HandleResponseAction
{
    protected function model(): string
    {
        return \App\Models\Landlord\LandlordCardPayment::class;
    }

    protected function parapos(): \MedyaT\Parapos\Parapos
    {
        return app('parapos.landlord'); // however your application builds that profile
    }
}

Route::post('landlord/parapos/response/{hash}', LandlordParaposResponseController::class);
```

Set `'register_routes' => false` if you would rather register every route yourself. A second profile's webhook is
`HandleWebhookAction`, extended the same way.

## Trying it against a sandbox

`workbench/` holds a one-page demo shop that walks the whole flow with this package: init, the card to the vault,
pay, 3D Secure, the return route and provision. It is loaded only by `vendor/bin/testbench`, never by an application
that installs the package. With a Parapos to talk to (the vault's address comes in init's answer):

```bash
export PARAPOS_API_URL=… PARAPOS_API_KEY=… PARAPOS_SECRET_KEY=…
export APP_URL=http://127.0.0.1:8000 DB_CONNECTION=sqlite
vendor/bin/testbench package:create-sqlite-db && vendor/bin/testbench migrate
vendor/bin/testbench serve --host=127.0.0.1 --port=8000   # then open http://127.0.0.1:8000/demo
```

For the rest of a payment's life, open `/demo/payment/{id}?do=check|provision|cancel|refund|reverse|post-auth|approve-pool|undo-approve-pool`
(`&amount=` for a refund). The page's "Marketplace" box splits the amount between the two seller ids in
`DEMO_SELLERS` (comma-separated); `PARAPOS_WEBHOOK_SECRET` lets the shop take Parapos's webhook. "Without 3D Secure" pays with
`three_d_secure: false`, "Keep the card" with `save_card`, and a kept card's `card_…` token pays without the vault step.

A card is saved only through a pre-authorisation with 3D Secure: tick "Pre-authorisation" and "Keep the card" for 1.00
(not "Without 3D Secure"). Such a payment only saves the card: Parapos gives the reservation back itself, so it ends
`PAYMENT_CANCELED` with the token on it, and the result page says `OK`. If it ends `PAYMENT_POST_AUTH_PENDING` the
release failed: `cancel()` gives it back; the token stays either way. A `save_card` sale, or one without
3D Secure, answers `card_save_needs_pre_auth`. A card a provider
account keeps pays only with `three_d_secure: false`, at the account that saved it.

The saved card's token is on the payment row once the customer is back from 3D Secure: `$payment->card_token`
(`card_…`), kept from `payment/provision`'s answer, `checkStatus()` or the webhook, whichever comes first. Read it in a
response middleware and store it with your customer (with the card's first 8 digits and last 4, which `pay()` needs). An application that owns its `payments` table adds the nullable `card_token` column itself.

A saved card starts valid. Refused payments make it invalid (one refusal that says the card is gone, or five
others in a row); a payment with it then answers `saved_card_invalid`, for good: the customer saves the card again and you get a new token. `payment/pay` says the
card's status after each charge with it as `card_status`, in its answer and in a refusal's error body.

With a live key both need Parapos's approval for the merchant: `save_card` answers `card_save_not_allowed` until card
saving is allowed, and `three_d_secure: false` answers `non_secure_not_allowed` without a limit for the payment's
currency or above it (per payment, and per day and month where set). A test key has no such limits.

🧹 Keep a modern codebase with **Pint**:
```bash
composer lint
```

✅ Run refactors using **Rector**
```bash
composer refacto
```

⚗️ Run static analysis using **PHPStan**:
```bash
composer test:types
```

✅ Run unit tests using **PEST**
```bash
composer test:unit
```

🚀 Run the entire test suite:
```bash
composer test
```
