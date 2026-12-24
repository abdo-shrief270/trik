<?php

declare(strict_types=1);

namespace Modules\StorePages\Application;

/** Where the store pages send people in Trik's own app. No token: Trik still asks who they are. */
final class AppLinks
{
    public static function to(string $path = '/'): string
    {
        return rtrim((string) config('app.frontend_url'), '/').$path;
    }

    /** @return array{app: string, needs_call: string, waiting: string, whatsapp: string, confirmation: string, stores: string} */
    public static function all(): array
    {
        return [
            'app' => self::to(),
            'needs_call' => self::to('/confirmations?stage=needs_call'),
            'waiting' => self::to('/confirmations?stage=new'),
            'whatsapp' => self::to('/settings/whatsapp'),
            'confirmation' => self::to('/confirmations/settings'),
            'stores' => self::to('/settings/stores'),
        ];
    }

    public static function chat(string $orderId, ?string $conversationId): string
    {
        return self::to($conversationId === null ? '/orders/'.$orderId : '/inbox?c='.$conversationId);
    }
}
