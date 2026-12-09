<?php

declare(strict_types=1);

namespace MedyaT\Parapos\Services;

use Illuminate\Database\Eloquent\Model;
use MedyaT\Parapos\Actions\FindOrNewPaymentAction;
use MedyaT\Parapos\Config\Service;
use MedyaT\Parapos\Contracts\PaymentStatus;
use MedyaT\Parapos\Exceptions\NoPaymentDefined;
use MedyaT\Parapos\Exceptions\ParaposException;
use MedyaT\Parapos\Models\Payment;

/**
 * The payment calls of the Parapos merchant API. The card never passes through here: init() answers a ticket, the
 * customer's browser sends the card to the vault with it, and pay() takes the token the vault gave back.
 *
 * Every 3D payment is the 3D Secure model: the bank only checks the cardholder, and provision() charges. The bundled
 * return route calls provision() itself.
 *
 * Money is a decimal string ("1899.00"), never a float.
 */
final class PaymentService extends Service
{
    /** The calls that charge or capture: no answer from them leaves the outcome unknown */
    private const array CHARGING = ['payment/provision', 'payment/post-auth'];

    public Model $payment;

    /** Whether a call of this instance moved the payment to paid: the return route and the webhook may both learn it, one of them did it */
    public bool $paidNow = false;

    /**
     * Create the local payment row, or pick up a pending one by its id
     */
    public function addPayment(
        string $client_ip,
        string $amount,
        int|string|null $payment_id = null,
        int|string|null $user_id = null,
        int|string|null $reference_id = null,
        string $currency_code = 'TRY',
        int|string|null $foreign_id_1 = null,
        int|string|null $foreign_id_2 = null,
        int|string|null $foreign_id_3 = null,
        ?string $request_code = null,
        ?string $response_code = null,
        ?string $description = null,
        bool $is_pre_auth = false,
    ): self {
        $this->payment = (new FindOrNewPaymentAction($this->config->model))($payment_id);
        $payment = $this->payment();
        $payment->ip = $client_ip;
        $payment->amount = $amount;
        $payment->currency_code = $currency_code;
        $payment->user_id = $user_id;
        $payment->reference_id = $reference_id;
        $payment->foreign_id_1 = $foreign_id_1;
        $payment->foreign_id_2 = $foreign_id_2;
        $payment->foreign_id_3 = $foreign_id_3;
        $payment->request_code = $request_code;
        $payment->response_code = $response_code;
        $payment->description = $description;
        $payment->is_pre_auth = $is_pre_auth ? 1 : 0;
        $payment->save();

        return $this;
    }

    /**
     * Work on a payment row that already exists, whatever its status
     */
    public function forPayment(Model $payment): self
    {
        $this->payment = $payment;

        return $this;
    }

    /**
     * What a card may pay with, for its first 8 digits and an amount: the card's kind and the `installments` on offer.
     * Starts no payment and saves no row: ask it while the customer types the card, and call init() when they pay.
     *
     * @param  string[]  $sub_amounts  a marketplace payment's shares
     * @return mixed[]
     */
    public function installments(string $bin, string $amount, string $currency = 'TRY', array $sub_amounts = []): array
    {
        return $this->send('POST', 'payment/installments', [
            'bin' => $bin,
            'amount' => $amount,
            'currency' => $currency,
            ...($sub_amounts === [] ? [] : ['sub_amounts' => $sub_amounts]),
        ]);
    }

    /**
     * Start the payment at Parapos for a card's first 8 digits, when the customer pays: every call is a new payment at
     * Parapos, and the ticket lives 15 minutes. Answers the card's kind, the `installments` on offer
     * (each with the `total_amount` to pay), the `ticket` the browser needs to send the card to the vault and the
     * vault's address, `vault_url` (the browser posts to `{vault_url}/v1/tokens`).
     *
     * @param  string[]  $sub_amounts  a marketplace payment's shares
     * @return mixed[]
     */
    public function init(string $bin, array $sub_amounts = []): array
    {
        $payment = $this->payment();
        $payment->bin = $bin;

        $result = $this->send('POST', 'payment/init', [
            'bin' => $bin,
            'amount' => (string) $payment->amount,
            'currency' => $payment->currency_code,
            'tracking_id' => $this->trackingId(),
            'return_url' => $this->config->getResponseUrl($payment->response_hash),
            'pre_auth' => (bool) $payment->is_pre_auth,
            ...($sub_amounts === [] ? [] : ['sub_amounts' => $sub_amounts]),
        ], $payment);

        $payment->parapos_id = $result['payment_id'] ?? null;
        $payment->card_code = $result['card_code'] ?? null;
        $payment->is_foreign_card = empty($result['is_foreign_card']) ? 0 : 1;
        $payment->save();

        return $result;
    }

    /**
     * Pay with the vault's card token. With 3D Secure the answer's `next_action.url` is where the customer's browser
     * goes; without it (`three_d_secure` false, only where the account allows it) the card is charged at once.
     *
     * @param  string  $amount  the chosen installment's `total_amount` from init()
     * @param  array<int, array{seller_id: string, amount: string, commission_amount?: string, withholding_tax_amount?: string|null}>  $sellers
     * @return mixed[]
     */
    public function pay(
        string $card_token,
        string $last4,
        int $installment,
        string $amount,
        array $sellers = [],
        ?bool $is_pool_payment = null,
        bool $save_card = false,
        ?string $consent_version = null,
        bool $three_d_secure = true,
    ): array {
        $payment = $this->payment();
        $payment->installment = $installment;
        $payment->amount = $amount;
        $payment->last_four = $last4;

        return $this->call('payment/pay', [
            'card_token' => $card_token,
            'last4' => $last4,
            'installment' => $installment,
            'amount' => $amount,
            'authentication' => $three_d_secure ? '3D_SECURE' : 'NONE',
            ...($sellers === [] ? [] : ['sellers' => $sellers]),
            ...($is_pool_payment === null ? [] : ['is_pool_payment' => $is_pool_payment]),
            ...($save_card ? ['save_card' => true, 'consent_version' => $consent_version] : []),
        ], unknownWithoutAnswer: ! $three_d_secure);
    }

    /**
     * Charge a payment that came back from 3D Secure as PROVISION_PENDING. The bundled return route calls this.
     *
     * @return mixed[]
     */
    public function provision(): array
    {
        return $this->call('payment/provision');
    }

    /**
     * Capture a pre-authorisation: in full, or a smaller amount (with a new split when the payment has sellers)
     *
     * @param  array<int, array{seller_id: string, amount: string}>  $sellers
     * @return mixed[]
     */
    public function postAuth(?string $amount = null, array $sellers = []): array
    {
        return $this->call('payment/post-auth', [
            ...($amount === null ? [] : ['amount' => $amount]),
            ...($sellers === [] ? [] : ['sellers' => $sellers]),
        ]);
    }

    /**
     * Void a payment inside the provider's day it was paid in, or give back a pre-authorisation not captured yet (any day; the payment
     * becomes PAYMENT_CANCELED). Answers `payment_status` and `refund_status`.
     *
     * @return mixed[]
     */
    public function cancel(): array
    {
        return $this->call('payment/cancel');
    }

    /**
     * Return all or part of a payment, once the provider's day it was paid in has ended. Answers `payment_status` and `refund_status`.
     *
     * @param  array<int, array{seller_id: string, amount: string}>  $sellers  each seller's part, for a payment with sellers
     * @return mixed[]
     */
    public function refund(string $amount, array $sellers = [], ?string $tracking_id = null): array
    {
        return $this->call('payment/refund', [
            'amount' => $amount,
            ...($sellers === [] ? [] : ['sellers' => $sellers]),
            ...($tracking_id === null ? [] : ['tracking_id' => $tracking_id]),
        ]);
    }

    /**
     * Undo a payment without choosing how: a void while it can be voided (or a pre-authorisation given back), else a
     * refund of everything left; a payment with sellers needs no split. One try: a void the provider refuses is not
     * followed by a refund. Answers `payment_status` and `refund_status`, which tells what was done.
     *
     * @return mixed[]
     */
    public function reverse(?string $tracking_id = null): array
    {
        return $this->call('payment/reverse', $tracking_id === null ? [] : ['tracking_id' => $tracking_id]);
    }

    /**
     * Release a held pool payment's money to the named sellers
     *
     * @param  string[]  $seller_ids
     * @return mixed[]
     */
    public function approvePool(array $seller_ids): array
    {
        return $this->send('POST', 'payment/approve-pool', ['payment_id' => $this->payment()->parapos_id, 'seller_ids' => $seller_ids], $this->payment);
    }

    /**
     * Take an approval back, while the provider still allows it
     *
     * @param  string[]  $seller_ids
     * @return mixed[]
     */
    public function undoApprovePool(array $seller_ids): array
    {
        return $this->send('POST', 'payment/undo-approve-pool', ['payment_id' => $this->payment()->parapos_id, 'seller_ids' => $seller_ids], $this->payment);
    }

    /**
     * Ask Parapos where the payment stands and save it. For a missed webhook, or a machine that cannot receive one.
     *
     * @return mixed[] the payment as the webhook sends it: `payment_status`, `refund_status`, amounts, `refunds`
     */
    public function checkStatus(): array
    {
        $result = $this->send('GET', 'payment/'.$this->payment()->parapos_id, [], $this->payment);
        $this->remember($result);

        return $result;
    }

    /**
     * Save what an answer of Parapos, or its webhook, says about the payment
     *
     * @param  mixed[]  $body
     */
    public function remember(array $body): void
    {
        $status = array_search($body['payment_status'] ?? null, PaymentStatus::NAMES, true);

        if ($status === false) {
            return;
        }

        $payment = $this->payment();

        if ($status === PaymentStatus::PAYMENT_SUCCESS) {
            // written with a condition, so that of two requests saving "paid" at once exactly one sees it change
            $this->paidNow = $payment->newQuery()->whereKey($payment->getKey())->where('status', '!=', $status)->update(['status' => $status]) === 1;
            $payment->setAttribute('status', $status)->syncOriginalAttribute('status');
        } else {
            $payment->status = $status;
        }

        $error = is_array($body['error'] ?? null) ? $body['error'] : [];

        // who failed the payment and its code ("PROVIDER:51", "PARAPOS:timeout_error"): tells a bank's refusal from a bank never reached
        if (is_string($error['source'] ?? null)) {
            $payment->response_code = mb_substr($error['source'].':'.(is_scalar($error['code'] ?? null) ? $error['code'] : ''), 0, 255);
        }

        $message = $body['provider_error_message'] ?? $body['detail'] ?? $error['text'] ?? null;

        if (is_string($message)) {
            $payment->result_message = mb_substr($message, 0, 255);
        }

        // a saved card's token (`card_…`), from provision's answer, the read or the webhook, whichever comes first; an
        // answer without one (a cancel) leaves it
        // a table of the application's own may lack the column: then the token is not kept, and the status still is
        if (is_string($body['card_token'] ?? null) && str_starts_with($body['card_token'], 'card_')
            && $payment->getConnection()->getSchemaBuilder()->hasColumn($payment->getTable(), 'card_token')) {
            $payment->card_token = $body['card_token'];
        }

        $payment->save();
    }

    /**
     * A call on the payment itself: the answer's status is saved, on a refusal too
     *
     * @param  mixed[]  $params
     * @return mixed[]
     */
    private function call(string $uri, array $params = [], ?bool $unknownWithoutAnswer = null): array
    {
        $payment = $this->payment();

        try {
            $result = $this->send('POST', $uri, ['payment_id' => $payment->parapos_id, 'customer_ip' => $payment->ip, ...$params], $payment);
        } catch (ParaposException $e) {
            // nobody answered a call that charges: the money may have moved, so the payment is not failed
            if (($e->status === 0 || $e->name === 'timeout_error') && ($unknownWithoutAnswer ?? in_array($uri, self::CHARGING, true))) {
                $payment->status = PaymentStatus::PAYMENT_TIMEOUT;
                $payment->save();
            }

            $this->remember($e->problem);

            throw $e;
        }

        $this->remember($result);

        return $result;
    }

    /**
     * Typed as the default model for static analysis only: a host model may be any class, but the trait and
     * contract oblige it to carry the same shape. The native type stays Model, or a host model would be refused.
     *
     * @return Payment
     */
    private function payment(): Model
    {
        if (! isset($this->payment)) {
            throw new NoPaymentDefined;
        }

        /** @var Payment $payment */
        $payment = $this->payment;

        return $payment;
    }

    private function trackingId(): string
    {
        return $this->payment()->request_code ?? $this->payment()->response_hash;
    }
}
