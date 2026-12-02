<?php

declare(strict_types=1);

namespace MedyaT\Parapos\Middlewares;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

interface VerifyResponseMiddlewareInterface
{
    /**
     * @return mixed
     */
    public function __invoke(Request $request, Model $payment);
}
