<?php

declare(strict_types=1);

namespace Modules\Profit\Domain;

/** The ad platforms Trik reads spend from (#222). `other` is only for CSV rows from elsewhere. */
enum AdPlatform: string
{
    case Meta = 'meta';
    case TikTok = 'tiktok';
    case Google = 'google';
    case Snapchat = 'snapchat';
    case Other = 'other';

    /** @return list<string> the platforms an account can be connected to */
    public static function connectable(): array
    {
        return [self::Meta->value, self::TikTok->value, self::Google->value, self::Snapchat->value];
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $p): string => $p->value, self::cases());
    }

    /** A CSV's platform cell, in English or Arabic, or null when unknown. */
    public static function fromLabel(string $label): ?self
    {
        $l = mb_strtolower(trim($label));

        return match (true) {
            in_array($l, ['meta', 'facebook', 'fb', 'instagram', 'ig', 'ميتا', 'فيسبوك', 'فيس بوك', 'انستجرام', 'إنستجرام'], true) => self::Meta,
            in_array($l, ['tiktok', 'tik tok', 'تيك توك', 'تيكتوك'], true) => self::TikTok,
            in_array($l, ['google', 'google ads', 'adwords', 'youtube', 'جوجل', 'يوتيوب'], true) => self::Google,
            in_array($l, ['snapchat', 'snap', 'سناب', 'سناب شات'], true) => self::Snapchat,
            in_array($l, ['other', 'أخرى', 'اخرى'], true) => self::Other,
            default => null,
        };
    }
}
