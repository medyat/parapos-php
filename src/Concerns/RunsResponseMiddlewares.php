<?php

declare(strict_types=1);

namespace MedyaT\Parapos\Concerns;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use MedyaT\Parapos\Exceptions\VerifyResponseMiddlewareShouldBeImplemented;
use MedyaT\Parapos\Middlewares\VerifyResponseMiddlewareInterface;

/**
 * The host's steps after a payment (`parapos.response_middlewares`), shared by the return route and the webhook:
 * whichever of the two settles a payment runs them.
 */
trait RunsResponseMiddlewares
{
    /**
     * @return array<int, class-string>
     */
    protected function responseMiddlewares(): array
    {
        /** @var array<int, class-string> $middlewares */
        $middlewares = config('parapos.response_middlewares', []);

        return $middlewares;
    }

    protected function runResponseMiddlewares(Request $request, Model $payment): void
    {
        foreach ($this->responseMiddlewares() as $middlewareClass) {
            $middleware = new $middlewareClass;

            if (! $middleware instanceof VerifyResponseMiddlewareInterface) {
                throw new VerifyResponseMiddlewareShouldBeImplemented;
            }

            $middleware($request, $payment);
        }
    }
}
