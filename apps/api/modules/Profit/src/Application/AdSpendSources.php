<?php

declare(strict_types=1);

namespace Modules\Profit\Application;

use Modules\Profit\Application\Contracts\AdSpendSource;
use Modules\Profit\Infrastructure\Sources\FakeAdSpendSource;
use Modules\Profit\Infrastructure\Sources\GoogleAdSpendSource;
use Modules\Profit\Infrastructure\Sources\MetaAdSpendSource;
use Modules\Profit\Infrastructure\Sources\SnapchatAdSpendSource;
use Modules\Profit\Infrastructure\Sources\TikTokAdSpendSource;
use Modules\Workspaces\Application\SandboxWorkspaces;

/**
 * The source of an account's spend (#222): the live platform API with `PROFIT_AD_SPEND_DRIVER=live`, otherwise the Fake.
 * Lab (sandbox) workspaces always get the Fake: they never call an ad platform (ADR 0014).
 */
final class AdSpendSources
{
    public function __construct(private readonly SandboxWorkspaces $sandbox) {}

    public function for(string $workspaceId, string $platform): AdSpendSource
    {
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
