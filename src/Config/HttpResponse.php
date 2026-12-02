<?php

declare(strict_types=1);

namespace MedyaT\Parapos\Config;

use Illuminate\Database\Eloquent\Model;

final class HttpResponse implements \Stringable
{
    /** @param  mixed[]  $headers */
    public function __construct(public Model $payment, public string $response, public array $headers = []) {}

    public function __toString(): string
    {
        return $this->response;
    }

    /**
     * @return mixed[]
     *
     * @throws \JsonException
     */
    public function toArray(): array
    {
        // a 204 has no body
        return $this->response === '' ? [] : (array) json_decode($this->response, true, 512, JSON_THROW_ON_ERROR);
    }
}
