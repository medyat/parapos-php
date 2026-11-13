<?php

namespace Workbench\App\Providers;

use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * A one-page demo shop for a sandbox run of the whole flow (README, "Trying it against a sandbox"). Never part of
 * the installed package: `workbench/` is only loaded by `vendor/bin/testbench`.
 */
class WorkbenchServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        config([
            'parapos.apiUrl' => env('PARAPOS_API_URL'),
            'parapos.apiKey' => env('PARAPOS_API_KEY'),
            'parapos.secretKey' => env('PARAPOS_SECRET_KEY'),
            'parapos.webhookSecret' => env('PARAPOS_WEBHOOK_SECRET', ''),
            'parapos.language' => 'en',
            'parapos.view' => 'demo::result',
        ]);
    }

    public function boot(): void
    {
        $this->loadViewsFrom(__DIR__.'/../../resources/views', 'demo');
        // no `web` group: the demo's own posts carry no CSRF token
        Route::group([], __DIR__.'/../../routes/demo.php');
    }
}
