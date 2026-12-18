<?php

declare(strict_types=1);

namespace Modules\Addresses\Domain;

/**
 * The countries Trik has local data for (#296): Egypt first, then the Gulf: Saudi Arabia, the UAE, Kuwait, Qatar,
 * Bahrain and Oman. Each has its calling code,
 * the national mobile pattern (after the code, the same rules as Confirmation's PhoneRules), its currency with the
 * number of minor-unit digits (amounts are always integers in minor units: piastres, halalas, fils), and the default
 * time zone.
 */
enum Country: string
{
    case Egypt = 'EG';
    case SaudiArabia = 'SA';
    case Uae = 'AE';
    case Kuwait = 'KW';
    case Qatar = 'QA';
    case Bahrain = 'BH';
    case Oman = 'OM';

    public function callingCode(): string
    {
        return match ($this) {
            self::Egypt => '20',
            self::SaudiArabia => '966',
            self::Uae => '971',
            self::Kuwait => '965',
            self::Qatar => '974',
            self::Bahrain => '973',
            self::Oman => '968',
        };
    }

    /** The national mobile number after the calling code. */
    public function mobilePattern(): string
    {
        return match ($this) {
            self::Egypt => '^1[0125]\d{8}$',
            self::SaudiArabia => '^5\d{8}$',
            self::Uae => '^5[0-8]\d{7}$',
            self::Kuwait => '^[4569]\d{7}$',
            self::Qatar => '^[3567]\d{7}$',
            self::Bahrain => '^(3\d|6[36])\d{6}$',
            self::Oman => '^[79]\d{7}$',
        };
    }

    /**
     * How a local mobile is written, and the same in international form.
     *
     * @return array{local: string, international: string}
     */
    public function example(): array
    {
        return match ($this) {
            self::Egypt => ['local' => '01012345678', 'international' => '+201012345678'],
            self::SaudiArabia => ['local' => '0512345678', 'international' => '+966512345678'],
            self::Uae => ['local' => '0501234567', 'international' => '+971501234567'],
            self::Kuwait => ['local' => '50012345', 'international' => '+96550012345'],
            self::Qatar => ['local' => '33123456', 'international' => '+97433123456'],
            self::Bahrain => ['local' => '36001234', 'international' => '+97336001234'],
            self::Oman => ['local' => '92123456', 'international' => '+96892123456'],
        };
    }

    public function currency(): string
    {
        return match ($this) {
            self::Egypt => 'EGP',
            self::SaudiArabia => 'SAR',
            self::Uae => 'AED',
            self::Kuwait => 'KWD',
            self::Qatar => 'QAR',
            self::Bahrain => 'BHD',
            self::Oman => 'OMR',
        };
    }

    public function timezone(): string
    {
        return match ($this) {
            self::Egypt => 'Africa/Cairo',
            self::SaudiArabia => 'Asia/Riyadh',
            self::Uae => 'Asia/Dubai',
            self::Kuwait => 'Asia/Kuwait',
            self::Qatar => 'Asia/Qatar',
            self::Bahrain => 'Asia/Bahrain',
            self::Oman => 'Asia/Muscat',
        };
    }

    public function nameAr(): string
    {
        return match ($this) {
            self::Egypt => 'مصر',
            self::SaudiArabia => 'السعودية',
            self::Uae => 'الإمارات',
            self::Kuwait => 'الكويت',
            self::Qatar => 'قطر',
            self::Bahrain => 'البحرين',
            self::Oman => 'عُمان',
        };
    }

    public function nameEn(): string
    {
        return match ($this) {
            self::Egypt => 'Egypt',
            self::SaudiArabia => 'Saudi Arabia',
            self::Uae => 'United Arab Emirates',
            self::Kuwait => 'Kuwait',
            self::Qatar => 'Qatar',
            self::Bahrain => 'Bahrain',
            self::Oman => 'Oman',
        };
    }

    /** Is these digits (with the calling code) a mobile number of this country? */
    public function isMobile(string $digits): bool
    {
        return str_starts_with($digits, $this->callingCode())
            && preg_match('/'.$this->mobilePattern().'/', substr($digits, strlen($this->callingCode()))) === 1;
    }

    /**
     * The country of a phone number (digits with the calling code, wa_id form) whose calling code is one Trik has
     * data for; null for any other country. A customer's phone picks the region list of their address (#296).
     */
    public static function ofPhone(?string $digits): ?self
    {
        $digits = ltrim((string) preg_replace('/\D+/', '', (string) $digits), '0');
        foreach (self::cases() as $country) {
            if ($digits !== '' && str_starts_with($digits, $country->callingCode())) {
                return $country;
            }
        }

        return null;
    }

    /** Local numbers are written with a trunk 0 (Egypt, Saudi Arabia, the UAE) or as the bare 8 digits (the others). */
    public function hasTrunkZero(): bool
    {
        return in_array($this, [self::Egypt, self::SaudiArabia, self::Uae], true);
    }

    /** The country a region code belongs to: an Egyptian governorate code (`C`, `GZ`) or a prefixed one (`SA-01`). */
    public static function ofRegion(string $code): ?self
    {
        if (Governorate::tryFrom($code) !== null) {
            return self::Egypt;
        }
        $prefix = strstr($code, '-', true);

        return $prefix === false || $prefix === 'EG' ? null : self::tryFrom($prefix);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'code' => $this->value,
            'name_ar' => $this->nameAr(),
            'name_en' => $this->nameEn(),
            'calling_code' => $this->callingCode(),
            'mobile_pattern' => $this->mobilePattern(),
            'example' => $this->example(),
            'currency' => $this->currency(),
            'currency_minor_digits' => Currency::minorDigits($this->currency()),
            'timezone' => $this->timezone(),
        ];
    }
}
