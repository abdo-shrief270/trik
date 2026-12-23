<?php

declare(strict_types=1);

namespace Modules\Workspaces\Application;

use App\Support\Mail\MailText;
use Modules\Addresses\Domain\Currency;

/** Amounts in emails, in the email's language: "EGP 1,367.09", "1,367.09 ج.م". Minor units in. */
final class MailMoney
{
    public static function of(int $minor, string $currency): string
    {
        return MailText::rtl() ? WorkspaceLocale::money($minor, $currency) : "{$currency} ".Currency::major($minor, $currency);
    }

    /** What Meta bills, in US dollars, from millionths: "$6.20". */
    public static function usd(int $micros): string
    {
        return MailText::ltr('$'.number_format($micros / 1_000_000, 2));
    }
}
