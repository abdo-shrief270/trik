<?php

declare(strict_types=1);

namespace App\Support\Risk;

/**
 * The seller's own refusal-risk limit, for modules that sort orders into bands (the board, the inbox). Read inside the
 * active workspace. Implemented by the Risk module from its settings.
 */
interface RiskThreshold
{
    /** Orders scoring this or more are high risk (1–100). */
    public function high(): int;
}
