<?php

declare(strict_types=1);

namespace Modules\Risk\Application;

use App\Support\Risk\RiskThreshold;
use Modules\Risk\Infrastructure\Models\RiskSettings;

/** The active workspace's refusal-risk limit (Settings › Refusal risk). */
final class SellerRiskThreshold implements RiskThreshold
{
    public function high(): int
    {
        return max(1, RiskSettings::current()->threshold);
    }
}
