<?php

namespace MedyaT\Parapos\Middlewares;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

final class VerifyResponseMiddleware implements VerifyResponseMiddlewareInterface
{
    /**
     * @return mixed
     */
    public function __invoke(Request $request, Model $payment) {}
}
