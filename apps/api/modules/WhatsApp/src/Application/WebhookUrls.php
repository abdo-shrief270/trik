<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Application;

use Modules\WhatsApp\Domain\Provider;

final class WebhookUrls
{
    public static function forNumber(string $numberId, Provider $provider): string
    {
        $base = self::base();

        return $provider === Provider::MetaCloud
            ? "{$base}/webhooks/whatsapp/meta_cloud"
            : "{$base}/webhooks/whatsapp/{$provider->value}/{$numberId}";
    }

    /** The address of one seller's own Meta app (MetaApp): for all of the workspace's numbers on that app. */
    public static function forMetaApp(string $id): string
    {
        return self::base().'/webhooks/whatsapp/meta_app/'.$id;
    }

    public static function base(): string
    {
        return rtrim((string) (config('whatsapp.webhook_base_url') ?: config('app.url')), '/');
    }
}
