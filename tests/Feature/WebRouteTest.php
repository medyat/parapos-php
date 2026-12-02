<?php

use Tests\TestLaravelMiddleware;

it('can test web middleware', function () {

    config()->set('parapos.route_middlewares', []);

    app()->make('router')->middlewareGroup('parapos-middleware', config('parapos.route_middlewares'));

    $this->post('/parapos/response/fail', [
        'result_code' => 'OK',
        'result_message' => 'OK',
    ])
        ->assertStatus(404);

});

it('can test web two variables route', function () {

    config()->set('parapos.route_middlewares', [
        TestLaravelMiddleware::class,
    ]);

    app()->make('router')->middlewareGroup('parapos-middleware', config('parapos.route_middlewares'));

    $this->post('/parapos/response/fail/sad', [
        'result_code' => 'OK',
        'result_message' => 'OK',
    ])
        ->assertStatus(444);

    $this->post('/parapos/response/fail', [
        'result_code' => 'OK',
        'result_message' => 'OK',
    ])
        ->assertStatus(444);

    $this->post('/parapos/response/hash/tenant-fail', [
        'result_code' => 'OK',
        'result_message' => 'OK',
    ])
        ->assertStatus(445);

});

it('has the bundled return route under its configured address', function () {

    expect(config('parapos.response_url', 'parapos/response/{hash}'))->toBe('parapos/response/{hash}/{tenant?}');

});
