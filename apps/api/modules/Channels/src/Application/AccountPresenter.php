<?php

declare(strict_types=1);

namespace Modules\Channels\Application;

use Modules\Channels\Domain\Channel;
use Modules\Channels\Infrastructure\Models\Account;

/** The API shape of channel accounts: never a token. */
final class AccountPresenter
{
    /** @return array<string, mixed> */
    public static function one(Account $a): array
    {
        $out = [
            'id' => $a->id,
            'kind' => $a->kind->value,
            'external_id' => $a->external_id,
            'page_id' => $a->page_id,
            'name' => $a->name,
            'username' => $a->username,
            'status' => $a->status,
            'connected_at' => $a->connected_at?->toIso8601String(),
            'disconnected_at' => $a->disconnected_at?->toIso8601String(),
            'webchat' => null,
        ];
        if ($a->kind === Channel::Webchat) {
            $s = $a->settings;
            $out['webchat'] = [
                'key' => $a->external_id,
                'enabled' => (bool) ($s['enabled'] ?? true),
                'allowed_origins' => $a->allowedOrigins(),
                'chat_link_id' => is_string($s['chat_link_id'] ?? null) ? $s['chat_link_id'] : null,
                'greeting' => ['ar' => $s['greeting']['ar'] ?? null, 'en' => $s['greeting']['en'] ?? null],
                'logo_url' => is_string($s['logo_url'] ?? null) ? $s['logo_url'] : null,
            ];
        }

        return $out;
    }
}
