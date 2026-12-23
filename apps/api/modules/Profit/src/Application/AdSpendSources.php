<?php

declare(strict_types=1);

namespace Modules\Profit\Application;

use App\Support\Http\Problem;
use Modules\Profit\Application\Contracts\AdSpendSource;
use Modules\Profit\Infrastructure\Sources\FakeAdSpendSource;
use Modules\Profit\Infrastructure\Sources\GoogleAdSpendSource;
use Modules\Profit\Infrastructure\Sources\MetaAdSpendSource;
use Modules\Profit\Infrastructure\Sources\SnapchatAdSpendSource;
use Modules\Profit\Infrastructure\Sources\TikTokAdSpendSource;
use Modules\Workspaces\Application\SandboxWorkspaces;

/**
 * The source of an account's spend (#222): the live platform API with `PROFIT_AD_SPEND_DRIVER=live`; the Fake (`fake`)
 * outside production only, where invented spend would be a lie in a seller's profit; else none (`available()` is false).
 * Lab (sandbox) workspaces always get the Fake: they never call an ad platform (ADR 0014).
 */
final class AdSpendSources
{
    public function __construct(private readonly SandboxWorkspaces $sandbox) {}

    /** Can this workspace connect ad accounts here? Without it, spend comes from a CSV only. */
    public function available(string $workspaceId): bool
    {
        return match (config('profit.ad_spend_driver')) {
            'live' => true,
            'fake' => ! app()->isProduction() || $this->sandbox->is($workspaceId),
            default => $this->sandbox->is($workspaceId),
        };
    }

    /** @throws Problem 409 `ad-platforms-unavailable` when there is no source here */
    public function for(string $workspaceId, string $platform): AdSpendSource
    {
        if (! $this->available($workspaceId)) {
            throw Problem::conflict('ad-platforms-unavailable', 'Ad accounts can\'t be connected here yet. Import the spend from a CSV.');
        }
        if (config('profit.ad_spend_driver') !== 'live' || $this->sandbox->is($workspaceId)) {
            return new FakeAdSpendSource($platform);
        }

        return match ($platform) {
            'meta' => app(MetaAdSpendSource::class),
            'tiktok' => app(TikTokAdSpendSource::class),
            'google' => app(GoogleAdSpendSource::class),
            'snapchat' => app(SnapchatAdSpendSource::class),
            default => throw new \InvalidArgumentException('Unknown ad platform.'),
        };
    }
}
