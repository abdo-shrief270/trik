<?php

declare(strict_types=1);

namespace Modules\Contacts\Domain;

/**
 * Who may receive what (defaults chosen for Campaigns v1, Abdo may change them):
 *  - marketing: only contacts whose marketing consent is granted (seller-attested opt-in);
 *  - utility: existing customers without an opt-in, except those who opted out: an explicit utility choice wins,
 *    otherwise a marketing opt-out (a stop word) keeps them out too.
 * ContactConsents' audience queries follow the same rule in SQL (a test keeps both in step).
 */
final class ConsentRules
{
    public static function mayReceive(ConsentPurpose $purpose, ConsentStatus $marketing, ConsentStatus $utility): bool
    {
        return match ($purpose) {
            ConsentPurpose::Marketing => $marketing === ConsentStatus::Granted,
            ConsentPurpose::Utility => $utility === ConsentStatus::Granted
                || ($utility === ConsentStatus::None && $marketing !== ConsentStatus::Revoked),
        };
    }
}
