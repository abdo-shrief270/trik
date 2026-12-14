<?php

declare(strict_types=1);

namespace Modules\Billing\Domain;

use Carbon\CarbonImmutable;

/**
 * What a subscription's state allows (#150, #149). The least harmful limit: a limited workspace keeps receiving and
 * confirming orders, sees a banner, and can't start new campaigns. Limited when:
 *  - the trial ended without a plan (`trial_ended`), or a trial past its end the cycle hasn't closed yet;
 *  - an invoice is unpaid past the grace period (`payment_overdue`);
 *  - the subscription was cancelled and its term is over (`cancelled`).
 */
final class Access
{
    public const string TRIAL_ENDED = 'trial_ended';

    public const string PAYMENT_OVERDUE = 'payment_overdue';

    public const string CANCELLED = 'cancelled';

    /** null: full access; else the reason the workspace is limited. */
    public static function restriction(SubscriptionStatus $status, ?CarbonImmutable $trialEndsAt, ?CarbonImmutable $pastDueSince, int $graceDays, CarbonImmutable $now): ?string
    {
        return match ($status) {
            SubscriptionStatus::Active => null,
            SubscriptionStatus::Trialing => $trialEndsAt !== null && $trialEndsAt->lessThanOrEqualTo($now) ? self::TRIAL_ENDED : null,
            SubscriptionStatus::PastDue => self::graceEndsAt($pastDueSince, $graceDays)?->lessThanOrEqualTo($now) === true ? self::PAYMENT_OVERDUE : null,
            SubscriptionStatus::Expired => self::TRIAL_ENDED,
            SubscriptionStatus::Cancelled => self::CANCELLED,
        };
    }

    public static function graceEndsAt(?CarbonImmutable $pastDueSince, int $graceDays): ?CarbonImmutable
    {
        return $pastDueSince?->addDays(max(0, $graceDays));
    }
}
