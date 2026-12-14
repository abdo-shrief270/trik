<?php

declare(strict_types=1);

namespace Modules\Billing\Domain;

/**
 * - trialing: the trial on sign-up (#150);
 * - active: paid up;
 * - past_due: an invoice is unpaid after a failed or missing charge (dunning, #149);
 * - cancelled: cancelled and the paid term is over;
 * - expired: the trial ended without a plan being chosen.
 */
enum SubscriptionStatus: string
{
    case Trialing = 'trialing';
    case Active = 'active';
    case PastDue = 'past_due';
    case Cancelled = 'cancelled';
    case Expired = 'expired';

    /** A paid term or a trial is running: the plan can be changed, cancelled at its end, resumed. */
    public function isRunning(): bool
    {
        return in_array($this, [self::Trialing, self::Active, self::PastDue], true);
    }
}
