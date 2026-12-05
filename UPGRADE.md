# Upgrade Guide

## Upgrading from 5.0 to 5.1

- `HandleResponseAction::resolvePayment()` no longer filters on `PAYMENT_PENDING`: a return for a settled payment is
  answered with the result page. A class that extends the action and acts on the payment before calling
  `parent::__invoke()` must check `$payment->status === PaymentStatus::PAYMENT_PENDING` itself.
- `response_middlewares` now also run from the webhook, when it settles a payment as paid. The request they receive is
  then Parapos's delivery, not the customer's return post. A second profile's webhook class overrides
  `responseMiddlewares()` as its return class does.
- Give each tenant its own webhook address where the return address has one: `parapos/webhook/{tenant}`.

## Upgrading from 4.0 to 5.0

5.0 is for applications moving to Parapos v2. An application that stays on v1 stays on 4.x: 5.0 cannot talk to v1.
It is a new integration more than an upgrade; the README walks through it. What changes in your code:

| 4.x | 5.0 |
|---|---|
| `addCard(...)`, card number on your server | The browser sends the card to the vault; you pass `card_token` and `last4` to `pay()` |
| `card()->bin()`, `card()->installment()` | `payment()->addPayment(...)->init(bin: ...)`: one call, 8 digits |
| `pay3dInit()` | `pay(...)`, which answers `next_action.url` |
| `pay3dComplete()` | `provision()`; the bundled return route calls it, so most applications delete their own call |
| `pay3dPostAuth()` | `postAuth()` |
| `checkStatus()` returning `status`, `result_code` | `checkStatus()` returning the payment as Parapos has it, and saving `status` |
| `pos()->getRatios()` | removed: the rates of a card come with `init()` |
| `addDealerAmount(dealer_id, ...)` | `pay(sellers: [['seller_id' => ..., 'amount' => ..., 'commission_amount' => ...]])` |
| `auto_complete` | removed: every 3D payment is 3D Secure and ends with `provision` |
| `float` amounts | decimal strings: `'1899.00'` |
| a generic `\Exception` on a failed call | `ParaposException` with `name`, `status`, `problem` |
| PHP 8.2, Laravel 10 | PHP 8.3 at least, Laravel 11 to 13 |
| `isTest`, `isMarketplace` config | removed: the API key decides test or live; `apiUrl` is required; `webhookSecret` is new |

### The payments table

- `parapos_code` is now `parapos_id` and holds the payment's id at Parapos (a UUID). `auto_complete` and `name` are gone.
- **Statuses are renumbered** to the numbers Parapos uses, and the constants renamed:

| 4.x | 5.0 |
|---|---|
| `PAYMENT_SUCCESS` 0 | `PAYMENT_SUCCESS` 3 |
| `PAYMENT_PENDING` 1 | `PAYMENT_PENDING` 1 |
| `PAYMENT_FAIL` 2 | `PAYMENT_FAILURE` 2 |
| `PAYMENT_PRE_AUTHORIZED` 3 | `PAYMENT_POST_AUTH_PENDING` 5 |
| `PAYMENT_COMPLETE_PENDING` 7 | `PAYMENT_PROVISION_PENDING` 4 |
| `PAYMENT_PRE_AUTH_CANCELLED` 4, `..._CANCEL_FAILED` 5, `..._CANCEL_ABANDONED` 6 | removed; a cancel answers `refund_status` |
| | new: `PAYMENT_EXPIRED` 6, `PAYMENT_TIMEOUT` 7 |

The package's migration creates the 5.0 table; it does **not** convert a 4.x table or its rows. An application
with 4.x payments renames the column and rewrites the status numbers itself, in this order so no number is
overwritten twice: 7 → 4, 3 → 5, 0 → 3. An application that owns its table (`load_migrations: false`) makes the
same changes in its own migration.

### Your own return page and middlewares

`config('parapos.view')`, `response_middlewares` and a class extending `HandleResponseAction` keep working. A
response middleware now runs after the payment was charged, and `$request` holds Parapos's post (`payment_id`,
`tracking_id`, `payment_status`, `hash`) instead of `result_code` and `result_message`.

## Upgrading from 3.0 to 4.0

Nothing to do for most apps. Answer these four questions.

### 1. Did you set `config('parapos.model')` in 3.0?

**Reconcile your payments before deploying.** The 3D callback hardcoded `MedyaT\Parapos\Models\Payment`, so it either never found your payment (left `PENDING` forever) or wrote the result to the package's `payments` table instead of yours. 4.0 resolves the configured model, but it cannot repair rows 3.0 already misfiled.

### 2. Do you read `$parapos->config->response_url` anywhere?

```diff
-$url = $parapos->config->response_url;
+$url = $parapos->config->getResponseUrl($hash);
```

The property is now `?string` and defaults to `null`.

### 3. Do you pass `response_url` into the constructor?

```php
new Parapos(['response_url' => '...']);
```

It was silently ignored in 3.0 and is now used, so this changes the callback URL you send to the bank. Remove the argument to keep reading global config, or confirm the value is the URL you actually serve.

### 4. Do you call `config()->set('parapos.model'|'parapos.response_url')` *after* `app(Parapos::class)`?

Move the `set()` before the first resolve, or construct `Parapos` with the values instead. The container-bound instance now reads those two keys once. `parapos.tenant` is unaffected — it is still read on every call.

## New in 4.0: two profiles in one application

Pass a profile to `Parapos` instead of writing to global config:

```php
$parapos = new Parapos([
    'apiKey' => '...',
    'secretKey' => '...',
    'model' => \App\Models\LandlordPayment::class,
    'response_url' => 'landlord/parapos/response/{hash}',
    'tenant' => null, // explicit null = no tenant segment, even if one is set globally
]);
```

Each profile needs its own callback route:

```php
class LandlordResponseController extends \MedyaT\Parapos\Http\HandleResponseAction
{
    protected function model(): string
    {
        return \App\Models\LandlordPayment::class;
    }
}

Route::post('landlord/parapos/response/{hash}', LandlordResponseController::class);
```

Set `config('parapos.register_routes')` to `false` to register every callback route yourself.

## Upgrading from 2.x to 3.0

Version 3.0 makes the payment model host-configurable (e.g. a uuid-keyed, tenant-aware model). Most apps need no changes — but check the two points below.

### Custom `VerifyResponseMiddlewareInterface` implementations must be updated

**Likelihood of impact: high** (if you registered your own response middleware)

The `$payment` parameter is now type-hinted with the base Eloquent `Model` instead of the concrete `Payment`. PHP requires the exact signature, so existing implementations will fatal until updated:

```diff
-use MedyaT\Parapos\Models\Payment;
+use Illuminate\Database\Eloquent\Model;

 class MyResponseMiddleware implements VerifyResponseMiddlewareInterface
 {
-    public function __invoke(Request $request, Payment $payment)
+    public function __invoke(Request $request, Model $payment)
     {
         // ...
     }
 }
```

### Status constants moved to a contract

**Likelihood of impact: none** (backwards compatible)

`Payment::PAYMENT_*` still resolves, but the canonical home is now `MedyaT\Parapos\Contracts\PaymentStatus::PAYMENT_*`.

### Widened type hints

**Likelihood of impact: low**

`Http`, `HttpRequest`, `HttpResponse`, and `PaymentService::$payment` now type-hint `Illuminate\Database\Eloquent\Model` instead of `Payment`, and id parameters (`PaymentService::addPayment()`, `FindOrNewPaymentAction`) accept `int|string`. This only affects you if your static analysis relied on the narrower types.

## New in 3.0: use your own payment model

Point `config('parapos.model')` at your own Eloquent model. It must `use MedyaT\Parapos\Concerns\InteractsWithParaposPayment` and `implement MedyaT\Parapos\Contracts\PaymentStatus`:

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
