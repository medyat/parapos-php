<?php

namespace MedyaT\Parapos\Config;

use Illuminate\Database\Eloquent\Model;

final class Config
{
    /** The version of the merchant API this package speaks; it is part of every path */
    public const string API_VERSION = 'v1';

    /** Test and live payments share one address: the API key decides which they are */
    public string $apiUrl;

    public string $apiKey = '';

    public string $secretKey = '';

    /** The `whsec_…` secret the panel shows for the webhook; empty refuses every webhook */
    public string $webhookSecret = '';

    public string $language = 'tr';

    /**
     * Instance-level overrides for values the package used to read straight off
     * global config. Left null, each falls back to `config('parapos.*')`, so a
     * host that configures the package globally sees no change. Setting them
     * lets one process drive two independent profiles — e.g. a tenant context
     * and an admin context in the same worker — without mutating global config,
     * which would leak from one request into the next.
     */
    public ?string $response_url = null;

    /** @var class-string<Model>|null */
    public ?string $model = null;

    public ?string $tenant = null;

    public ?string $appUrl = null;

    /**
     * Whether `tenant` was passed to the constructor at all. `tenant` is the one
     * override whose null is meaningful — "this profile has no tenant segment" —
     * and a null property alone cannot be told apart from an absent one, so an
     * admin profile could never opt out of a globally configured tenant. The
     * other three read null as "not specified" and need no such flag.
     */
    private bool $tenantWasGiven = false;

    /**
     * @param  string[]  $arguments
     */
    public function __construct(array $arguments = [])
    {

        if (isset($arguments['webhookSecret'])) {
            $this->webhookSecret = $arguments['webhookSecret'];
        }
        if (isset($arguments['apiKey'])) {
            $this->apiKey = $arguments['apiKey'];
        }
        if (isset($arguments['secretKey'])) {
            $this->secretKey = $arguments['secretKey'];
        }
        if (isset($arguments['language'])) {
            $this->language = $arguments['language'];
        }
        if (isset($arguments['response_url'])) {
            $this->response_url = $arguments['response_url'];
        }
        if (isset($arguments['model'])) {
            /** @var class-string<Model> $model */
            $model = $arguments['model'];
            $this->model = $model;
        }
        if (array_key_exists('tenant', $arguments)) {
            $this->tenant = $arguments['tenant'];
            $this->tenantWasGiven = true;
        }
        if (isset($arguments['appUrl'])) {
            $this->appUrl = $arguments['appUrl'];
        }

        $this->apiUrl = rtrim((string) ($arguments['apiUrl'] ?? ''), '/');

    }

    /**
     * A request's signature (openapi-merchant.yaml, "Signing a request"): the body is the exact string that is sent
     */
    public function signature(string $url, string $randomKey, string $body): string
    {
        return base64_encode(hash_hmac('sha256', $url.$this->apiKey.$randomKey.$body, $this->secretKey, true));
    }

    /**
     * The hash Parapos puts on the post that brings the customer back from 3D Secure
     */
    public function returnHash(string $paymentId, string $paymentStatus, string $trackingId): string
    {
        return base64_encode(hash_hmac('sha256', "{$paymentId}.{$paymentStatus}.{$trackingId}", $this->secretKey, true));
    }

    /**
     * @return non-empty-string
     */
    public function getApiUrl(string $uri): string
    {
        if ($this->apiUrl === '') {
            throw new \LogicException('Set parapos.apiUrl: the address of the Parapos API, without the version.');
        }

        return $this->apiUrl.'/'.self::API_VERSION.'/'.trim($uri, '/');
    }

    public function getResponseUrl(string $hash): string
    {

        $response_url = $this->response_url ?? config('parapos.response_url', 'parapos/response/{hash}/{tenant?}');

        $response_url = str_replace('{hash}', $hash, (string) $response_url);

        $tenant = $this->tenantWasGiven ? $this->tenant : config('parapos.tenant');

        if (! empty($tenant)) {
            $response_url = str_replace('{tenant?}', (string) $tenant, $response_url);
        } else {
            $response_url = str_replace('/{tenant?}', '', $response_url);
        }

        $app_url = $this->appUrl ?? config('app.url');

        $app_url = rtrim((string) $app_url, '/');

        return $app_url.'/'.$response_url;
    }

    /**
     * The environment the API key shows (`pp_test_…` → TEST, `pp_live_…` → PRODUCTION); null for a key of another
     * form. Parapos's stored environment decides; the prefix only shows it.
     */
    public function environment(): ?string
    {
        return match (true) {
            str_starts_with($this->apiKey, 'pp_test_') => 'TEST',
            str_starts_with($this->apiKey, 'pp_live_') => 'PRODUCTION',
            default => null,
        };
    }
}
