<?php

declare(strict_types=1);

namespace MedyaT\Parapos\Config;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use MedyaT\Parapos\Exceptions\ParaposException;

final class Http
{
    /**
     * @param  string[]|Closure[]  $middlewares
     */
    final public function __construct(public Config $config, public array $middlewares = []) {}

    /**
     * @param  string[]  $headers
     */
    public function get(Model $payment, string $uri, array $headers = []): HttpResponse
    {

        return $this->callWithMiddlewares(payment: $payment, uri: $uri, method: 'GET', headers: $headers);
    }

    /**
     * @param  string[]  $headers
     * @param  mixed[]  $params
     */
    public function post(Model $payment, string $uri, array $params = [], array $headers = []): HttpResponse
    {
        return $this->callWithMiddlewares(payment: $payment, uri: $uri, method: 'POST', headers: $headers, params: $params);
    }

    /**
     * @param  string[]  $headers
     * @param  mixed[]  $params
     */
    public function put(Model $payment, string $uri, array $params = [], array $headers = []): HttpResponse
    {
        return $this->callWithMiddlewares(payment: $payment, uri: $uri, method: 'PUT', headers: $headers, params: $params);
    }

    /**
     * @param  string[]  $headers
     */
    public function delete(Model $payment, string $uri, array $headers = []): HttpResponse
    {
        return $this->callWithMiddlewares(payment: $payment, uri: $uri, method: 'DELETE', headers: $headers);
    }

    /**
     * @param  string[]  $headers
     * @param  mixed[]  $params
     */
    public function callWithMiddlewares(Model $payment, string $uri, string $method, array $headers, array $params = []): HttpResponse
    {

        $action = fn (HttpRequest $request): HttpResponse => $this->call(
            payment: $request->payment,
            uri: $request->uri,
            method: $request->method,
            headers: $request->headers,
            params: $request->params
        );

        foreach ($this->middlewares as $middleware) {

            if (is_string($middleware)) {
                $middleware = new $middleware;

            }

            if (! is_callable($middleware)) {
                throw new \Exception('Middleware is not callable');
            }

            $action = fn (HttpRequest $request): HttpResponse => $middleware($request, $action);
        }

        return $action(new HttpRequest(
            payment: $payment,
            uri: $uri,
            method: $method,
            headers: $headers,
            params: $params
        ));

    }

    public function addMiddleware(string|Closure $middleware): void
    {
        if (! in_array($middleware, $this->middlewares)) {
            $this->middlewares[] = $middleware;
        }
    }

    /**
     * @param  string[]  $headers
     * @param  mixed[]  $params
     */
    public function call(Model $payment, string $uri, string $method, array $headers, array $params = []): HttpResponse
    {
        if ($method === '') {
            throw new \InvalidArgumentException('An HTTP method is required.');
        }

        $url = $this->config->getApiUrl($uri);
        // signed and sent as the same string: Parapos checks the signature over the bytes it receives
        $body = in_array($method, ['POST', 'PUT']) ? json_encode($params, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : '';
        $randomKey = (string) Str::uuid();

        $options = [
            CURLOPT_URL => $url,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_CONNECTTIMEOUT => 20,
            CURLOPT_TIMEOUT => 120,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => [
                'accept: application/json',
                'content-type: application/json',
                'accept-language: '.$this->config->language,
                'x-client-version: parapos-php:5.0',
                'x-api-key: '.$this->config->apiKey,
                'x-random-key: '.$randomKey,
                'authorization: Parapos '.$this->config->signature($url, $randomKey, $body),
                ...$headers,
            ],
        ];

        if ($body !== '') {
            $options[CURLOPT_POSTFIELDS] = $body;
        }

        $request = curl_init();

        if ($request === false) {
            throw new \Exception('Failed to initialize curl');
        }

        curl_setopt_array($request, $options);

        $response = curl_exec($request);
        $error = curl_error($request);
        $info = curl_getinfo($request);

        curl_close($request);

        if (! is_string($response)) {
            // nothing came back: for a call that charges, the outcome is unknown
            throw new ParaposException(['type' => ParaposException::URN.'connection_error', 'title' => $error, 'detail' => $error], 0);
        }

        return new HttpResponse(payment: $payment, response: $response, headers: $info);
    }
}
