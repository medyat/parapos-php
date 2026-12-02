<?php

declare(strict_types=1);

namespace MedyaT\Parapos\Services;

use MedyaT\Parapos\Config\Service;

/**
 * A marketplace's sellers. Payments name a seller by the id create() answers: keep it.
 */
final class SellerService extends Service
{
    /**
     * @param  array<string, mixed>  $seller  the fields of SellerCreateRequest in openapi-merchant.yaml
     */
    public function create(array $seller): string
    {
        return (string) $this->send('POST', 'seller/create', $seller)['seller_id'];
    }

    /**
     * @param  array<string, mixed>  $changes  only the fields that change; the type cannot
     */
    public function update(string $seller_id, array $changes): string
    {
        return (string) $this->send('POST', 'seller/update', ['seller_id' => $seller_id, ...$changes])['seller_id'];
    }
}
