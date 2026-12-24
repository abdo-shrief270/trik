<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Application;

use Illuminate\Support\Str;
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

    /** The MetaApp id in an address of ours; null for any other address. */
    public static function metaAppIn(string $url): ?string
    {
        $prefix = self::forMetaApp('');
        $id = str_starts_with($url, $prefix) ? substr($url, strlen($prefix)) : '';

        return Str::isUuid($id) ? $id : null;
    }

    public static function base(): string
    {
        return rtrim((string) (config('whatsapp.webhook_base_url') ?: config('app.url')), '/');
    }
}
