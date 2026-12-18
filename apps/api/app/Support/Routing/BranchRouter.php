<?php

declare(strict_types=1);

namespace App\Support\Routing;

/**
 * Implemented by the Team module (#291): which branch of the active workspace serves an address, so Orders can route an
 * order without depending on Team. Null when the workspace has no branches, the `branches` feature is off for it, or
 * nothing covers the place and there is no fallback branch.
 */
interface BranchRouter
{
    /**
     * @param  string|null  $region  the governorate or region code (`C`, `GZ`…)
     * @param  string|null  $district  the district code the address normaliser matched (`C.nasr-city`)
     */
    public function forAddress(?string $region, ?string $district): ?string;
}
