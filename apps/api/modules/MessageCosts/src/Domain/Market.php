<?php

declare(strict_types=1);

namespace Modules\MessageCosts\Domain;

/**
 * Meta's pricing market of a recipient, from the country code of their number (international digits, as stored).
 * Markets not listed here are rated as `other` (Meta's "Other" row). To add one: a case, its country codes, and its
 * rates in the catalog (`php artisan message-costs:rate`).
 */
enum Market: string
{
    case Egypt = 'egypt';
    case SaudiArabia = 'saudi_arabia';
    case Uae = 'uae';
    case RestOfMiddleEast = 'rest_of_middle_east';
    case Other = 'other';

    /** Country calling codes per market (Meta's rate card, "Rest of Middle East": Bahrain, Jordan, Kuwait, Lebanon, Oman, Qatar, Yemen). */
    public const array PREFIXES = [
        '20' => self::Egypt,
        '966' => self::SaudiArabia,
        '971' => self::Uae,
        '973' => self::RestOfMiddleEast,
        '962' => self::RestOfMiddleEast,
        '965' => self::RestOfMiddleEast,
        '961' => self::RestOfMiddleEast,
        '968' => self::RestOfMiddleEast,
        '974' => self::RestOfMiddleEast,
        '967' => self::RestOfMiddleEast,
    ];

    public static function fromPhone(string $phone): self
    {
        $digits = ltrim((string) preg_replace('/\D/', '', $phone), '0');
        foreach ([3, 2, 1] as $length) {
            $market = self::PREFIXES[substr($digits, 0, $length)] ?? null;
            if ($market !== null) {
                return $market;
            }
        }

        return self::Other;
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $m): string => $m->value, self::cases());
    }
}
