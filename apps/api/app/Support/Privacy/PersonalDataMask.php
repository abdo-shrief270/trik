<?php

declare(strict_types=1);

namespace App\Support\Privacy;

use App\Support\Developer\ApiCaller;
use App\Support\Http\Problem;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;

/**
 * Data masking (#85): customers' phone numbers and emails as people without `contacts.pii.view` see them in API
 * responses: `+2010••••5678`, `m•••@example.com`. Every presenter that returns a customer's phone or email goes through
 * here, so the rule is the same everywhere (inbox, orders, contacts, consent, order drafts, the message log).
 *
 * Masking is for people: code running without a signed-in user (jobs, the scheduler, webhooks) gets the value as is.
 * A public API key (#284) is masked like a member unless it has the `contacts.pii` scope.
 * The decision is made per call from the request's user (Octane-safe: nothing is kept between requests); the
 * permission gate memoizes the member's grants for the request.
 */
final class PersonalDataMask
{
    public const string PERMISSION = 'contacts.pii.view';

    private const string DOT = '•';

    /** May the current user see customers' personal data in clear? */
    public static function reveals(): bool
    {
        // a public API request (#284) has no user: its key's `contacts.pii` scope decides, never "no user, reveal"
        $caller = ApiCaller::of();
        if ($caller !== null) {
            return $caller->revealsPersonalData();
        }
        $user = Auth::user();

        return $user === null || Gate::forUser($user)->allows(self::PERMISSION);
    }

    /**
     * Searching by phone number needs the permission too: the search matches the start of the stored digits, so
     * someone who sees `+2010••••5678` could walk the hidden digits one request at a time (`20101`, `20102`, …) and
     * unmask the number, or check which numbers are customers. 403 `pii-required` for people without it.
     */
    public static function guardPhoneSearch(): void
    {
        if (! self::reveals()) {
            throw Problem::forbidden('pii-required', 'Searching by phone number needs permission to see customers\' phone numbers.');
        }
    }

    public static function phone(?string $phone, ?bool $reveal = null): ?string
    {
        if ($phone === null || $phone === '' || ($reveal ?? self::reveals())) {
            return $phone;
        }
        $digits = (string) preg_replace('/\D/', '', $phone);
        $len = strlen($digits);
        if ($len < 6) {
            return str_repeat(self::DOT, 4);
        }
        $keep = $len >= 10 ? 4 : 2;

        return '+'.substr($digits, 0, $keep).str_repeat(self::DOT, $len - 2 * $keep).substr($digits, -$keep);
    }

    public static function email(?string $email, ?bool $reveal = null): ?string
    {
        if ($email === null || $email === '' || ($reveal ?? self::reveals())) {
            return $email;
        }
        $at = strrpos($email, '@');
        if ($at === false || $at === 0) {
            return str_repeat(self::DOT, 4);
        }

        return mb_substr($email, 0, 1).str_repeat(self::DOT, 3).substr($email, $at);
    }
}
