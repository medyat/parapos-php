<?php

declare(strict_types=1);

namespace MedyaT\Parapos\Exceptions;

/**
 * An error answer of Parapos (an RFC 9457 problem), or no answer at all (`status` 0, `name` connection_error).
 *
 * Branch on `name`, never on the message. 402: the bank refused, ask for another card. 409: the payment's own state
 * forbids the call. 422: fix the request. 504 `timeout_error` and status 0: the outcome is unknown, never charge
 * again; the webhook or checkStatus() tells how it ended.
 */
final class ParaposException extends \RuntimeException
{
    public const string URN = 'urn:parapos:problem:';

    /** The error's name (`card_declined`); empty when the HTTP status says it all (404, 422 validation, 500) */
    public readonly string $name;

    /**
     * @param  array<string, mixed>  $problem  the whole body: `errors` on a validation error, `payment_status`,
     *                                         `provider_error_code` and `provider_error_message` on a refusal
     */
    public function __construct(public readonly array $problem, public readonly int $status)
    {
        $type = is_string($problem['type'] ?? null) ? $problem['type'] : '';
        $this->name = str_starts_with($type, self::URN) ? substr($type, strlen(self::URN)) : '';
        $detail = $problem['detail'] ?? $problem['title'] ?? null;

        parent::__construct(is_string($detail) && $detail !== '' ? $detail : 'Parapos answered '.$status, $status);
    }
}
