<?php

declare(strict_types=1);

namespace Modules\Platform\Application\Lab;

use Modules\Commerce\Application\Shopify\ShopifyInstall;
use Modules\Platform\Infrastructure\Models\LabEnvironment;

/** Completes a delivery with its secrets at send time, like the real sender: never stored, never shown. */
final class LabSigner
{
    /** @return array{path: string, headers: array<string, string>} */
    public static function sign(LabDelivery $delivery, LabEnvironment $env): array
    {
        $secrets = $env->secrets;

        return match ($delivery->signing) {
            // 360dialog-style: the number's shared secret in a header (the lab provider verifies it like 360dialog)
            'whatsapp' => [
                'path' => str_replace('{number}', $secrets['number_id'], $delivery->path),
                'headers' => [...$delivery->headers, 'X-Trik-Webhook-Secret' => $secrets['number_secret']],
            ],
            // Shopify: base64 HMAC-SHA256 of the raw body, with the lab secret (valid for lab shops only)
            'shopify' => [
                'path' => $delivery->path,
                'headers' => [...$delivery->headers, 'X-Shopify-Hmac-Sha256' => base64_encode(hash_hmac('sha256', $delivery->body, ShopifyInstall::labSecret(), true))],
            ],
            // EasyOrders: the store's token in the URL
            default => [
                'path' => str_replace('{hook}', $secrets['easyorders_hook'], $delivery->path),
                'headers' => $delivery->headers,
            ],
        };
    }
}
