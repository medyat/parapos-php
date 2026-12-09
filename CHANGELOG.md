# Changelog
All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](http://keepachangelog.com/)
and this project adheres to [Semantic Versioning](http://semver.org/).

## [5.5.0] - 2026-12-10
### Changed
- Parapos now gives a card-saving payment's reservation back itself (a `save_card` pre-authorisation ends
  `PAYMENT_CANCELED` with its `card_token`), so the application no longer calls `cancel()` after saving a card. The
  result page of the return route says `OK` for such a payment; a cancelled payment without a token stays `FAIL`.
  A payment that still ends `PAYMENT_POST_AUTH_PENDING` is one whose release failed: `cancel()` it as before.

### Fixed
- A `payments` table of the application's own without the `card_token` column no longer fails the save of an answer
  that carries a token (5.4.0 lost the payment's status with it): the token is then not kept, the status is.

## [5.4.0] - 2026-12-10
### Added
- The payment row keeps a saved card's token: `card_token` (`card_…`), filled from `payment/provision`'s answer, from
  `checkStatus()` or from the webhook, whichever comes first. The bundled return route calls `provision()` itself and
  drops its answer, so until now an application had no way to read the token of a card it saved with `save_card`.
  Read it in a response middleware or after the webhook: `$payment->card_token`.

### Upgrade
- A new migration adds the nullable column `payments.card_token`: run `php artisan migrate`. An application that owns
  its table (`load_migrations: false`, or a published migration) adds the column itself (`string`, nullable, 31
  characters or more) before it saves or pays with a saved card: without it, saving such a payment's answer fails.

## [5.3.0] - 2026-12-06
### Added
- `Parapos::webhook()->set($url, replace: false)` asks Parapos's new `webhook/set`: it sets where `payment.updated`
  goes, turns the webhook on and answers the new signing secret once, so nobody copies an address and a secret from
  the Parapos panel. Another address already set is a 409 `ParaposException` named `webhook_address_taken` with that
  address in `problem['webhook_url']`; `replace: true` takes it over.

## [5.2.0] - 2026-12-05
### Added
- `PaymentService::installments()` asks Parapos's new `payment/installments`: the card's kind and the installments on
  offer for its first 8 digits and an amount, without starting a payment or saving a row. Ask it while the customer
  types the card and call `init()` only when they pay: every `init()` is a payment in the Parapos panel, and its
  vault ticket lives 15 minutes.

## [5.1.0] - 2026-12-05
### Added
- A webhook that settles a payment as paid (a timeout that went through, a customer who never came back) runs the
  host's `response_middlewares`, as the return route does. Of the return route and the webhook, exactly one runs them
  for a payment.
- The webhook route takes the tenant, like the return route: `parapos/webhook/{tenant?}`.
- The result page's message carries `status`, the `PaymentStatus` number: `FAIL` with 7 (timeout) means the outcome is
  not known yet, so the host page can tell the customer to wait instead of paying again.
- A failed payment's `response_code` says who failed it and with which code (`PROVIDER:51`, `PARAPOS:timeout_error`),
  from the webhook, `checkStatus()` and the return route, which now asks Parapos why a 3D Secure failed (one GET). The
  result page's message carries it, so the host can tell "the bank refused" from "the bank was never reached".

### Changed
- A return for a payment that is no longer pending (the webhook came first, the post is repeated) shows where the
  payment stands instead of answering 404; nothing is charged. `HandleResponseAction::resolvePayment()` therefore
  finds the payment in any status: see [UPGRADE.md](UPGRADE.md#upgrading-from-50-to-51).
- The webhook leaves `PROVISION_PENDING` to the return route and does not save it.

## [5.0.3] - 2026-12-04
### Added
- The 3D return page works when the bank's page took the whole tab: with no iframe and no app WebView to tell, it goes
  to `parapos.return_url` (`{id}`, `{hash}`, `{result}` filled in; `HandleResponseAction::returnUrl()` to build it per
  payment). Null keeps the old page.

### Fixed
- The return page writes its values as escaped JSON: a bank message with a quote or `</script>` no longer breaks the
  page or runs in it. The message (`type: paymentResponse`, `id`, `hash`, `result_code`, `result_message`) is unchanged.

## [5.0.2] - 2026-12-04
### Added
- One webhook address for test and live: the webhook route drops an event whose `environment` is not its own key's
  (`pp_test_…` / `pp_live_…`, `Config::environment()`). `init()` answers the vault's address (`vault_url`): an app
  needs no vault setting.

## [5.0.1] - 2026-12-02
The first release for Parapos v2 (a 5.0.0 tag made by mistake on the 4.0.0 commit was removed); 4.x stays for v1. See [UPGRADE.md](UPGRADE.md#upgrading-from-40-to-50).

### Changed
- Requires PHP 8.3 and Laravel 11, 12 or 13 (4.x: PHP 8.2, Laravel 10 to 13).
- Speaks the v2 merchant API: `/v1` paths, requests signed with HMAC-SHA256 over the body as sent, money as
  decimal strings, errors thrown as `ParaposException` (the problem's name, HTTP status and body).
- The card no longer passes through the package: `init()` answers the vault ticket and `pay()` takes the card token.
- Every 3D payment is 3D Secure. The return route checks the hash of Parapos's post and calls `provision()` itself.
- `payments.parapos_code` is `parapos_id`; statuses take Parapos's numbers and names (`PaymentStatus::NAMES`).

### Added
- `postAuth()` with a smaller amount, `cancel()`, `refund()`, `approvePool()`, `undoApprovePool()`, `seller()->create()` / `update()`.
- `forPayment()` to work on an existing payment row.
- `POST parapos/webhook` (`HandleWebhookAction`): verifies the Standard Webhooks signature and saves the status.
- `new Parapos($config, $http)`: a client of your own for every service of the instance.

### Removed
- `addCard()`, `CardDataObject`, `CardRule`, `Enums\Card`, `card()`, `pos()`, `addDealerAmount()`, `auto_complete`,
  `isTest`, `isMarketplace`, the three pre-auth cancel statuses, `PaymentBinMiddleware`, `PaymentPay3dMiddleware`.

## [4.0.0] - 2026-08-16
See [UPGRADE.md](UPGRADE.md#upgrading-from-30-to-40) for step-by-step migration instructions.

### Added (per-instance configuration — no global writes)
- `Config` now carries `model`, `tenant`, `appUrl` and an overridable `response_url`. Each falls
  back to `config('parapos.*')` when null, so single-profile applications are unaffected. This lets
  one process drive two independent profiles without `config()->set`, whose writes leak between
  requests in a long-lived worker (Octane, queue workers).
- `FindOrNewPaymentAction` accepts the model class as an optional constructor argument;
  `PaymentService` and `CardService` pass `$this->config->model`. `new FindOrNewPaymentAction`
  still resolves the global config.
- `MedyaT\Parapos\Http\HandleResponseAction` — the 3D callback handler, extracted from the bundled
  route closure. Extend it and override `model()`, `responseMiddlewares()` or `view()` to register
  additional callback routes.
- `config('parapos.register_routes')` (default `true`) toggles the bundled route.
- Passing `'tenant' => null` explicitly means "this profile has no tenant segment" and now wins over
  a globally configured tenant — an admin profile can opt out of one. Omitting the key still defers
  to `config('parapos.tenant')`. The distinction only applies to `tenant`; for `response_url`,
  `model` and `appUrl`, null continues to read as "not specified".

### Changed (BREAKING)
- `Config::$response_url` narrowed from `public string` (default `'parapos/response/{hash}'`) to
  `public ?string` (default `null`, resolved through `config('parapos.response_url')` whose default
  is the `{tenant?}` variant). Code reading the property directly now sees `null` where it used to
  see a string; call `getResponseUrl()` instead.
- `Config` previously ignored a `response_url` passed to the constructor and always read global
  config. It is now honoured — a host that passed one and unknowingly relied on it being dropped
  will see its own value take effect.
- The container-bound `Parapos` singleton is built from `config('parapos')` at resolution time, so
  `response_url` and `model` are snapshotted. A `config()->set('parapos.response_url', …)` issued
  *after* the instance is resolved no longer takes effect; set it before resolving, or construct
  `Parapos` with the value. `tenant` is deliberately exempt — the provider drops that key so
  multi-tenant hosts that set it per request keep working.

### Fixed
- The bundled callback route hardcoded `MedyaT\Parapos\Models\Payment` instead of honouring
  `config('parapos.model')`, which 3.0 introduced. A host model in a different table was never
  found; a host model sharing the `payments` table was loaded through the package class, bypassing
  any global scope (tenant isolation) the host model defines.

## [3.0.0] - 2026-07-11
See [UPGRADE.md](UPGRADE.md#upgrading-from-2x-to-30) for step-by-step migration instructions.

### Changed (PK-agnostic / host-configurable payment model)
- The payment model is now resolved from `config('parapos.model')` (default
  `MedyaT\Parapos\Models\Payment`). Host apps can supply their own Eloquent
  model — including a uuid-keyed / tenant-aware one — as long as it
  `use`s `MedyaT\Parapos\Concerns\InteractsWithParaposPayment` and
  `implements MedyaT\Parapos\Contracts\PaymentStatus`.
- Payment status constants moved to `Contracts\PaymentStatus`; the `response_hash`
  boot hook + `generate_random_string()` moved to the `InteractsWithParaposPayment`
  trait. `Payment::PAYMENT_*` still resolves (the default model implements the interface).
- `config('parapos.load_migrations')` (default `true`) toggles the bundled bigint
  migration; set `false` when the host owns the schema. The migration is also
  publishable via the `parapos-migrations` tag.
- **BREAKING:** id-typed params and hints widened so uuid keys work —
  `VerifyResponseMiddlewareInterface::__invoke()`, `Http`/`HttpRequest`/`HttpResponse`
  and `PaymentService::$payment` now type-hint the base `Illuminate\...\Model`
  instead of the concrete `Payment`; `FindOrNewPaymentAction`/`PaymentService::addPayment`
  id args accept `int|string`. Custom `VerifyResponseMiddlewareInterface`
  implementations must change their `Payment $payment` param to `Model $payment`.

## Earlier

### Added
- Adds first version
