<?php

declare(strict_types=1);

namespace MedyaT\Parapos\Contracts;

/**
 * A payment's status, with the numbers Parapos itself uses. The API sends the name (`SUCCESS`); NAMES maps it.
 */
interface PaymentStatus
{
    public const PAYMENT_PENDING = 1;

    public const PAYMENT_FAILURE = 2;

    public const PAYMENT_SUCCESS = 3;

    /** 3D Secure passed, nothing is charged yet: provision() charges */
    public const PAYMENT_PROVISION_PENDING = 4;

    /** A pre-authorisation holds the amount: postAuth() captures it */
    public const PAYMENT_POST_AUTH_PENDING = 5;

    /** The customer never came back from the bank's page */
    public const PAYMENT_EXPIRED = 6;

    /** Nobody answered a call that charges: the outcome is unknown until the webhook or checkStatus() settles it */
    public const PAYMENT_TIMEOUT = 7;

    /** A pre-authorisation given back by cancel() before any capture: nothing was charged */
    public const PAYMENT_CANCELED = 8;

    /** @var array<int, string> */
    public const NAMES = [
        self::PAYMENT_PENDING => 'PENDING',
        self::PAYMENT_FAILURE => 'FAILURE',
        self::PAYMENT_SUCCESS => 'SUCCESS',
        self::PAYMENT_PROVISION_PENDING => 'PROVISION_PENDING',
        self::PAYMENT_POST_AUTH_PENDING => 'POST_AUTH_PENDING',
        self::PAYMENT_EXPIRED => 'EXPIRED',
        self::PAYMENT_TIMEOUT => 'TIMEOUT',
        self::PAYMENT_CANCELED => 'CANCELED',
    ];
}
