<?php

use MedyaT\Parapos\Config\Config;
use Tests\TestCustomPayment;

it('can get api url with trailing slash uri', function () {

    $config = new Config([
        'apiUrl' => 'https://example.com/',
    ]);

    expect($config->getApiUrl('/bin/'))
        ->toBeString()
        ->toBe('https://example.com/v1/bin');

});

it('can get api url with no slash uri', function () {

    $config = new Config([
        'apiUrl' => 'https://example.com',
    ]);

    expect($config->getApiUrl('bin'))
        ->toBeString()
        ->toBe('https://example.com/v1/bin');

});

it('prefers the instance response_url over global config', function () {

    config()->set('parapos.response_url', 'global/response/{hash}/{tenant?}');
    config()->set('app.url', 'https://example.com');

    $config = new Config([
        'response_url' => 'instance/response/{hash}',
    ]);

    expect($config->getResponseUrl('abc'))
        ->toBe('https://example.com/instance/response/abc');

});

it('prefers the instance tenant over global config', function () {

    config()->set('parapos.tenant', 'global-tenant');
    config()->set('app.url', 'https://example.com');

    $config = new Config([
        'tenant' => 'instance-tenant',
    ]);

    expect($config->getResponseUrl('abc'))
        ->toBe('https://example.com/parapos/response/abc/instance-tenant');

});

it('prefers the instance appUrl over global config', function () {

    config()->set('app.url', 'https://global.example.com');

    $config = new Config([
        'appUrl' => 'https://instance.example.com/',
        'tenant' => null,
    ]);

    expect($config->getResponseUrl('abc'))
        ->toBe('https://instance.example.com/parapos/response/abc');

});

it('falls back to global config when no instance values are given', function () {

    config()->set('parapos.response_url', 'parapos/response/{hash}/{tenant?}');
    config()->set('parapos.tenant', 'global-tenant');
    config()->set('app.url', 'https://global.example.com');

    $config = new Config;

    expect($config->getResponseUrl('abc'))
        ->toBe('https://global.example.com/parapos/response/abc/global-tenant');

});

it('drops the tenant segment when neither instance nor config supplies one', function () {

    config()->set('parapos.tenant', null);
    config()->set('app.url', 'https://example.com');

    $config = new Config;

    expect($config->getResponseUrl('abc'))
        ->toBe('https://example.com/parapos/response/abc');

});

it('carries the payment model on the instance', function () {

    expect((new Config)->model)->toBeNull();

    expect((new Config(['model' => TestCustomPayment::class]))->model)
        ->toBe(TestCustomPayment::class);

});

it('lets an explicit null tenant opt out of a globally configured one', function () {

    config()->set('parapos.tenant', 'global-tenant');
    config()->set('app.url', 'https://example.com');

    /*
     * An admin profile running beside a tenant profile: no tenant segment at
     * all. A null property alone cannot be told apart from an absent one, so
     * this only works because the constructor records that the key was passed.
     */
    $config = new Config(['tenant' => null]);

    expect($config->getResponseUrl('abc'))
        ->toBe('https://example.com/parapos/response/abc');

});

it('still reads the global tenant when the key is absent entirely', function () {

    config()->set('parapos.tenant', 'global-tenant');
    config()->set('app.url', 'https://example.com');

    /* Same object, but the key is omitted rather than nulled — global wins. */
    $config = new Config(['appUrl' => 'https://example.com']);

    expect($config->getResponseUrl('abc'))
        ->toBe('https://example.com/parapos/response/abc/global-tenant');

});

it('signs a request with HMAC over the url, the api key, the random key and the body as sent', function () {

    $config = new Config(['apiKey' => 'key-1', 'secretKey' => 'secret-1']);
    $body = '{"amount":"1899.00","note":"ödeme/1"}';

    expect($config->signature('https://parapos.test/v1/payment/pay', 'random-1', $body))
        ->toBe(base64_encode(hash_hmac('sha256', 'https://parapos.test/v1/payment/pay'.'key-1'.'random-1'.$body, 'secret-1', true)));

});

it('computes the hash of the return post the way Parapos does', function () {

    $config = new Config(['secretKey' => 'secret-1']);

    expect($config->returnHash('pay-1', 'PROVISION_PENDING', 'ORDER-99'))
        ->toBe(base64_encode(hash_hmac('sha256', 'pay-1.PROVISION_PENDING.ORDER-99', 'secret-1', true)));

});

it('refuses to build an address while the api url is not set', function () {

    expect(fn () => (new Config)->getApiUrl('payment/init'))->toThrow(LogicException::class);

});

it('reads the environment the API key shows', function (string $key, ?string $environment) {

    expect((new Config(['apiKey' => $key]))->environment())->toBe($environment);

})->with([
    'test' => ['pp_test_'.str_repeat('a', 32), 'TEST'],
    'live' => ['pp_live_'.str_repeat('a', 32), 'PRODUCTION'],
    'another form' => ['01a23d13-1249-70f9-a8b7-4cb9bbd39e87', null],
]);
