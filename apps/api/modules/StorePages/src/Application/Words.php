<?php

declare(strict_types=1);

namespace Modules\StorePages\Application;

use Carbon\CarbonImmutable;
use IntlDateFormatter;
use Modules\Addresses\Domain\Currency;
use Modules\Channels\Domain\FirstName;

/**
 * What the store pages say about orders, in both languages, in one place: WordPress and Shopify show the same words. No
 * form of address follows a customer's gender (Trik doesn't know it).
 *
 * @phpstan-type Both array{ar: string, en: string}
 */
final class Words
{
    /** @var array<string, Both> why an order needs a call, short (a chip in a list) */
    private const array REASONS = [
        'no_reply' => ['ar' => 'مردش', 'en' => 'No reply'],
        'not_on_whatsapp' => ['ar' => 'مش على WhatsApp', 'en' => 'Not on WhatsApp'],
        'change_requested' => ['ar' => 'عايز يغيّر', 'en' => 'Wants a change'],
        'change_no_reply' => ['ar' => 'عايز يغيّر', 'en' => 'Wants a change'],
        'customer_replied' => ['ar' => 'العميل كتب', 'en' => 'Customer wrote'],
        'send_failed' => ['ar' => 'الرسالة متبعتتش', 'en' => 'Message failed'],
        'no_number' => ['ar' => 'رقمك مش مربوط', 'en' => 'Your number is off'],
        'address-needs-fix' => ['ar' => 'العنوان محتاج يتصلّح', 'en' => 'Address needs fixing'],
        'address_unclear' => ['ar' => 'العنوان مش واضح', 'en' => 'Address unclear'],
        'address_no_reply' => ['ar' => 'مبعتش العنوان', 'en' => 'No address sent'],
        'address_fixed' => ['ar' => 'العنوان اتصلّح', 'en' => 'Address fixed'],
        'risk_hold' => ['ar' => 'متوقف: خطورة عالية', 'en' => 'Held: high risk'],
        'risk_call' => ['ar' => 'خطورة عالية', 'en' => 'High risk'],
        'order-on-hold' => ['ar' => 'متوقف', 'en' => 'On hold'],
        'invalid_number' => ['ar' => 'رقم غلط', 'en' => 'Invalid number'],
        'duplicate' => ['ar' => 'غالبًا طلب مكرر', 'en' => 'Possible duplicate'],
        'deposit_expired' => ['ar' => 'العربون ماتدفعش', 'en' => 'Deposit unpaid'],
        'out_of_stock' => ['ar' => 'منتج ممكن يكون خلص', 'en' => 'An item may be sold out'],
        'team_request' => ['ar' => 'فريقك طلب', 'en' => 'Your team asked'],
    ];

    /** @var array<string, array{tone: string, ar: string, en: string}> */
    private const array STATES = [
        'confirmed' => ['tone' => 'confirmed', 'ar' => 'Trik\'d ✓', 'en' => 'Trik\'d ✓'],
        'waiting' => ['tone' => 'info', 'ar' => 'مستني الرد', 'en' => 'Waiting for a reply'],
        'waiting_deposit' => ['tone' => 'info', 'ar' => 'مستني العربون', 'en' => 'Waiting for the deposit'],
        'waiting_number' => ['tone' => 'warning', 'ar' => 'مستني', 'en' => 'Waiting'],
        'not_asked' => ['tone' => 'neutral', 'ar' => 'لسه متسألش', 'en' => 'Not asked yet'],
        'needs_call' => ['tone' => 'warning', 'ar' => 'محتاجة مكالمة', 'en' => 'Needs a call'],
        'on_hold' => ['tone' => 'warning', 'ar' => 'متوقف', 'en' => 'On hold'],
        'cancelled_by_customer' => ['tone' => 'danger', 'ar' => 'العميل لغاه', 'en' => 'Cancelled by customer'],
        'cancelled' => ['tone' => 'danger', 'ar' => 'ملغي', 'en' => 'Cancelled'],
        'paid_online' => ['tone' => 'neutral', 'ar' => 'مدفوع أونلاين', 'en' => 'Paid online'],
    ];

    /** @return array{code: string, label: Both} */
    public static function reason(?string $code): array
    {
        return ['code' => $code ?? 'other', 'label' => self::REASONS[$code ?? ''] ?? ['ar' => 'محتاجة مكالمة', 'en' => 'Needs a call']];
    }

    /** @return array{state: string, tone: string, label: Both} */
    public static function state(string $state): array
    {
        $s = self::STATES[$state];

        return ['state' => $state, 'tone' => $s['tone'], 'label' => ['ar' => $s['ar'], 'en' => $s['en']]];
    }

    /**
     * "Mona confirmed on WhatsApp, 12:32": who and when, in the shop's own day.
     *
     * @return Both
     */
    public static function confirmedBy(?string $channel, ?string $customer, ?string $at, string $timezone): array
    {
        $name = $customer === null ? null : FirstName::of($customer);

        return self::at(match (true) {
            $channel === 'whatsapp' && $name !== null => ['ar' => "التأكيد من {$name} على WhatsApp", 'en' => "{$name} confirmed on WhatsApp"],
            $channel === 'whatsapp' => ['ar' => 'العميل أكد على WhatsApp', 'en' => 'The customer confirmed on WhatsApp'],
            $channel === 'call' => ['ar' => 'اتأكد في مكالمة', 'en' => 'Confirmed on a call'],
            $channel === 'store' => ['ar' => 'اتأكد من المتجر', 'en' => 'Confirmed in the store'],
            default => ['ar' => 'فريقك أكده', 'en' => 'Your team confirmed it'],
        }, $at, $timezone);
    }

    /** @return Both */
    public static function cancelledBy(bool $byCustomer, ?string $channel, ?string $at, string $timezone): array
    {
        return self::at(match (true) {
            $byCustomer => ['ar' => 'العميل لغاه', 'en' => 'The customer cancelled'],
            $channel === 'store' => ['ar' => 'اتلغى من المتجر', 'en' => 'Cancelled in the store'],
            default => ['ar' => 'فريقك لغاه', 'en' => 'Your team cancelled it'],
        }, $at, $timezone);
    }

    /** @return Both */
    public static function asked(string $at, string $timezone): array
    {
        return self::at(['ar' => 'اتبعتله على WhatsApp', 'en' => 'Asked on WhatsApp'], $at, $timezone);
    }

    /** @return Both */
    public static function band(string $band): array
    {
        return match ($band) {
            'high' => ['ar' => 'عالي', 'en' => 'High'], 'medium' => ['ar' => 'متوسط', 'en' => 'Medium'], default => ['ar' => 'قليل', 'en' => 'Low'],
        };
    }

    /** @return Both */
    public static function history(int $accepted, int $finished): array
    {
        $n = match (true) {
            $finished === 1 => 'آخر طلب', $finished === 2 => 'آخر طلبين', $finished <= 10 => "آخر {$finished} طلبات", default => "آخر {$finished} طلب",
        };

        return match (true) {
            $finished === 0 => ['ar' => 'مفيش طلبات قبل كده وصلت الباب', 'en' => 'No earlier orders reached the door'],
            $accepted === 0 => ['ar' => $finished === 1 ? 'رفض آخر طلب' : "رفض {$n} كلهم", 'en' => $finished === 1 ? 'Refused the last order' : "Refused all of the last {$finished} orders"],
            $accepted === $finished => ['ar' => "استلم {$n}".($finished > 2 ? ' كلهم' : ''), 'en' => $finished === 1 ? 'Accepted the last order' : "Accepted {$accepted} of the last {$finished} orders"],
            default => ['ar' => "استلم {$accepted} من {$n}", 'en' => "Accepted {$accepted} of the last {$finished} orders"],
        };
    }

    /** @return Both */
    public static function address(string $state): array
    {
        return $state === 'clear' ? ['ar' => 'واضح', 'en' => 'Clear'] : ['ar' => 'محتاج يتصلّح', 'en' => 'Needs fixing'];
    }

    /**
     * Minor units with the words to show: "EGP 1,420" / "1,420 ج.م", as Trik's own screens write them.
     *
     * @return array{amount: int, currency: string, text: Both}
     */
    public static function money(int $minor, string $currency): array
    {
        $digits = Currency::minorDigits($currency);
        $major = $minor / 10 ** $digits;
        $n = number_format($major, fmod($major, 1.0) === 0.0 ? 0 : $digits, '.', ',');
        $ar = ['EGP' => 'ج.م', 'SAR' => 'ر.س', 'AED' => 'د.إ'][$currency] ?? null;

        return ['amount' => $minor, 'currency' => $currency, 'text' => ['ar' => $ar === null ? "{$currency} {$n}" : "{$n} {$ar}", 'en' => "{$currency} {$n}"]];
    }

    /**
     * A template's name for a person: "Order confirmation, Arabic".
     *
     * @return Both
     */
    public static function template(string $name, string $language): array
    {
        $words = ucfirst(str_replace('_', ' ', (string) preg_replace('/_(ar|en)$/', '', $name)));
        $known = str_contains($name, 'order_confirmation') ? 'تأكيد الطلب' : $words;
        $lang = match (substr($language, 0, 2)) {
            'ar' => ['ar' => 'عربي', 'en' => 'Arabic'], 'en' => ['ar' => 'إنجليزي', 'en' => 'English'], default => ['ar' => $language, 'en' => $language],
        };

        return ['ar' => "{$known}، {$lang['ar']}", 'en' => "{$words}, {$lang['en']}"];
    }

    /**
     * @param  Both  $words
     * @return Both the words and the time: today's as the time, another day's with its date
     */
    private static function at(array $words, ?string $at, string $timezone): array
    {
        if ($at === null) {
            return $words;
        }
        $when = CarbonImmutable::parse($at)->setTimezone($timezone);
        $day = $when->isSameDay(CarbonImmutable::now($timezone)) ? null : $when;
        $time = $when->format('H:i');

        return [
            'ar' => $words['ar'].'، '.($day === null ? '' : self::day($day, 'ar-EG-u-nu-latn').' ').$time,
            'en' => $words['en'].', '.($day === null ? '' : self::day($day, 'en-GB').', ').$time,
        ];
    }

    /** "23 December" / "23 ديسمبر", Western digits. */
    private static function day(CarbonImmutable $day, string $locale): string
    {
        return (string) (new IntlDateFormatter($locale, IntlDateFormatter::NONE, IntlDateFormatter::NONE, $day->getTimezone(), null, 'd MMMM'))->format($day);
    }
}
