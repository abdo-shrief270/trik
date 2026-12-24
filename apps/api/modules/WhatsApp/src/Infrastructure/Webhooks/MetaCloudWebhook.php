<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Infrastructure\Webhooks;

use Modules\WhatsApp\Application\Contracts\WebhookAdapter;
use Modules\WhatsApp\Domain\Provider;

/**
 * Meta signs a delivery with the secret of the app it comes from (X-Hub-Signature-256). A null secret means Trik's own app
 * and its shared address; a seller's own app always gives its secret, and an empty one never matches (it doesn't fall back
 * to Trik's).
 */
final class MetaCloudWebhook implements WebhookAdapter
{
    public function __construct(private readonly CloudApiPayloadParser $parser) {}

    public function provider(): Provider
    {
        return Provider::MetaCloud;
    }

    public function verify(array $headers, string $rawBody, ?string $numberSecret): bool
    {
        $secret = $numberSecret ?? (string) config('whatsapp.providers.meta_cloud.app_secret', '');
        $signature = $headers['x-hub-signature-256'] ?? '';

        return $secret !== '' && $signature !== '' && hash_equals('sha256='.hash_hmac('sha256', $rawBody, $secret), $signature);
    }

    public function parse(array $payload): array
    {
        return $this->parser->parse($payload);
    }
}
