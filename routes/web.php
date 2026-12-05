<?php

use Illuminate\Support\Facades\Route;
use MedyaT\Parapos\Http\HandleResponseAction;
use MedyaT\Parapos\Http\HandleWebhookAction;

Route::post('parapos/response/{hash}/{tenant?}', HandleResponseAction::class)
    ->middleware('parapos-middleware')
    ->name('parapos.response');

Route::post('parapos/webhook/{tenant?}', HandleWebhookAction::class)
    ->middleware('parapos-middleware')
    ->name('parapos.webhook');
