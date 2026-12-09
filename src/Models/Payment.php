<?php

declare(strict_types=1);

namespace MedyaT\Parapos\Models;

use Illuminate\Database\Eloquent\Model;
use MedyaT\Parapos\Concerns\InteractsWithParaposPayment;
use MedyaT\Parapos\Contracts\PaymentStatus;

/**
 * Default payment model (bigint primary key). Host apps may point
 * `config('parapos.model')` at their own Eloquent model instead — it only has
 * to `use InteractsWithParaposPayment` and `implements PaymentStatus`, so a
 * uuid-keyed / tenant-aware model works just as well.
 *
 * @property int|string $id
 * @property ?string $parapos_id the payment's id at Parapos (a UUID)
 * @property string $bin
 * @property string $amount
 * @property string $ip
 * @property string $response_hash
 * @property string $currency_code
 * @property string $last_four
 * @property ?string $card_code
 * @property ?string $card_token the saved card (`card_…`) this payment saved or paid with
 * @property int $is_foreign_card
 * @property int $installment
 * @property string $ratio
 * @property int $status
 * @property int $is_pre_auth
 * @property int|string|null $reference_id
 * @property int|string|null $foreign_id_1
 * @property int|string|null $foreign_id_2
 * @property int|string|null $foreign_id_3
 * @property int|string|null $user_id
 * @property ?string $request_code
 * @property ?string $response_code
 * @property ?string $description
 * @property ?string $result_message
 */
class Payment extends Model implements PaymentStatus
{
    use InteractsWithParaposPayment;

    protected $guarded = ['id'];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'amount' => 'decimal:2',
    ];

    protected $hidden = [
        'response_hash',
    ];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'status' => self::PAYMENT_PENDING,
    ];
}
