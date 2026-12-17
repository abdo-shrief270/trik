<?php

declare(strict_types=1);

namespace Modules\Addresses\Domain;

/**
 * The countries Trik has local data for (#296): Egypt first, then Saudi Arabia and the UAE. Each has its calling code,
 * the national mobile pattern (after the code, the same rules as Confirmation's PhoneRules), its currency with the
 * number of minor-unit digits (amounts are always integers in minor units: piastres, halalas, fils), and the default
 * time zone.
 */
enum Country: string
{
    case Egypt = 'EG';
    case SaudiArabia = 'SA';
    case Uae = 'AE';

    public function callingCode(): string
    {
        return match ($this) {
            self::Egypt => '20',
            self::SaudiArabia => '966',
            self::Uae => '971',
        };
    }

    /** The national mobile number after the calling code. */
    public function mobilePattern(): string
    {
        return match ($this) {
            self::Egypt => '^1[0125]\d{8}$',
            self::SaudiArabia => '^5\d{8}$',
            self::Uae => '^5[0-8]\d{7}$',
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
        };
    }

    public function currency(): string
    {
        return match ($this) {
            self::Egypt => 'EGP',
            self::SaudiArabia => 'SAR',
            self::Uae => 'AED',
        };
    }

    public function timezone(): string
    {
        return match ($this) {
            self::Egypt => 'Africa/Cairo',
            self::SaudiArabia => 'Asia/Riyadh',
            self::Uae => 'Asia/Dubai',
        };
    }

    public function nameAr(): string
    {
        return match ($this) {
            self::Egypt => 'مصر',
            self::SaudiArabia => 'السعودية',
            self::Uae => 'الإمارات',
        };
    }

    public function nameEn(): string
    {
        return match ($this) {
            self::Egypt => 'Egypt',
            self::SaudiArabia => 'Saudi Arabia',
            self::Uae => 'United Arab Emirates',
        };
    }

    /** Is these digits (with the calling code) a mobile number of this country? */
    public function isMobile(string $digits): bool
    {
        return str_starts_with($digits, $this->callingCode())
            && preg_match('/'.$this->mobilePattern().'/', substr($digits, strlen($this->callingCode()))) === 1;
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
