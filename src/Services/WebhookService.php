<?php

declare(strict_types=1);

namespace MedyaT\Parapos\Services;

use MedyaT\Parapos\Config\Service;

/**
 * Where Parapos sends `payment.updated`, set from the host instead of the Parapos panel.
 */
final class WebhookService extends Service
{
    /**
     * Sets the address, turns the webhook on and answers `secret`, the new signing secret: store it, Parapos does
     * not show it again. Another address already set is answered as a 409 ParaposException named
     * `webhook_address_taken`, with that address in `problem['webhook_url']`; `replace` takes it over.
     *
     * @return mixed[]
     */
    public function set(string $url, bool $replace = false): array
    {
        return $this->send('POST', 'webhook/set', ['url' => $url, ...($replace ? ['replace' => true] : [])]);
    }
}
