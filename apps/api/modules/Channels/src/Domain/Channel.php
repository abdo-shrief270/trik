<?php

declare(strict_types=1);

namespace Modules\Channels\Domain;

/**
 * Where a conversation happens (WP26). WhatsApp keeps its own module and log; the others are accounts of this module
 * (a Facebook Page, an Instagram professional account, a website chat widget).
 */
enum Channel: string
{
    case WhatsApp = 'whatsapp';
    case Messenger = 'messenger';
    case Instagram = 'instagram';
    case Webchat = 'webchat';

    /** The feature flag that turns the channel on for a workspace (`trik.features.*`). */
    public function feature(): string
    {
        return match ($this) {
            self::WhatsApp => 'inbox',
            self::Messenger => 'messenger',
            self::Instagram => 'instagram',
            self::Webchat => 'webchat',
        };
    }

    /** Messenger and Instagram go through Meta (24-hour window, human agent tag); the website chat doesn't. */
    public function isMeta(): bool
    {
        return $this === self::Messenger || $this === self::Instagram;
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $c): string => $c->value, self::cases());
    }

    /** @return list<string> the channels of this module's accounts */
    public static function accountKinds(): array
    {
        return [self::Messenger->value, self::Instagram->value, self::Webchat->value];
    }
}
