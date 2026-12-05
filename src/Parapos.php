<?php

declare(strict_types=1);

namespace MedyaT\Parapos;

use MedyaT\Parapos\Config\Config;
use MedyaT\Parapos\Config\Http;
use MedyaT\Parapos\Services\PaymentService;
use MedyaT\Parapos\Services\SellerService;
use MedyaT\Parapos\Services\WebhookService;

final class Parapos
{
    public Config $config;

    /**
     * @param  string[]|Config  $config
     * @param  Http|null  $http  a client of your own for every service of this instance; a test passes a fake here
     */
    public function __construct(array|Config $config = [], private readonly ?Http $http = null)
    {
        $this->config = $config instanceof Config
            ? $config
            : new Config($config);
    }

    public function payment(): PaymentService
    {
        return new PaymentService($this->config, $this->http);
    }

    public function seller(): SellerService
    {
        return new SellerService($this->config, $this->http);
    }

    public function webhook(): WebhookService
    {
        return new WebhookService($this->config, $this->http);
    }
}
