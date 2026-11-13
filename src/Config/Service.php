<?php

declare(strict_types=1);

namespace MedyaT\Parapos\Config;

use Illuminate\Database\Eloquent\Model;
use MedyaT\Parapos\Exceptions\ParaposException;
use MedyaT\Parapos\Models\Payment;

abstract class Service
{
    public Http $http;

    final public function __construct(public Config $config, ?Http $http = null)
    {
        $this->http = $http ?? new Http($this->config);
    }

    /**
     * One call to Parapos; an error answer is thrown as a ParaposException
     *
     * @param  mixed[]  $params
     * @return mixed[]
     */
    protected function send(string $method, string $uri, array $params = [], ?Model $payment = null): array
    {
        /** @var class-string<Model> $model */
        $model = $this->config->model ?? config('parapos.model', Payment::class);
        $payment ??= new $model;

        $response = $method === 'GET'
            ? $this->http->get(payment: $payment, uri: $uri)
            : $this->http->post(payment: $payment, uri: $uri, params: $params);
        $body = $response->toArray();
        $status = (int) ($response->headers['http_code'] ?? 200);

        if ($status >= 400) {
            throw new ParaposException($body, $status);
        }

        return $body;
    }

    /**
     * @param  string[]|string|\Closure  $middlewares
     */
    public function middleware(array|string|\Closure $middlewares = []): self
    {
        if (! is_array($middlewares)) {
            $middlewares = [$middlewares];
        }

        foreach ($middlewares as $middleware) {
            $this->http->addMiddleware($middleware);
        }

        return $this;
    }
}
