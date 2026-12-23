<?php

declare(strict_types=1);

namespace Modules\Platform\Application\Features;

use App\Support\Features\Features;
use App\Support\Features\Registry;
use App\Support\Sharding\Catalog;
use Carbon\CarbonImmutable;
use Modules\Platform\Application\PlatformAudit;
use Modules\Workspaces\Application\FeatureViews;

/**
 * The scheduler's part in feature flags v2 (every minute). Releases happen when read, not here: this only writes the
 * audit entry of each release whose time came (`features.release_ran`), removes overrides whose end passed (audited as
 * `flags.override_expired`; they had already stopped counting) and sends the "tell me when it's ready" notices. A
 * scheduler that is down delays the notices, never a release.
 */
final class FeatureTick
{
    public function __construct(private readonly PlatformAudit $audit, private readonly FeatureViews $views) {}

    /** @return array{releases: int, expired: int, notices: int} */
    public function run(): array
    {
        return ['releases' => $this->releases(), 'expired' => $this->expired(), 'notices' => $this->views->sendReadyNotices($this->url())];
    }

    private function releases(): int
    {
        $raw = Registry::load(); // the catalog itself: the audit entry must match what happened
        $now = CarbonImmutable::now();
        $due = Catalog::table('platform_feature_changes')->where('status', 'active')->whereNull('noted_at')->where('at', '<=', $now)
            ->orderBy('at')->limit(500)->get(['id', 'feature', 'at', 'scheduled', 'state', 'plans', 'percent']);
        $done = 0;
        foreach ($due as $change) {
            $feature = (string) $change->feature;
            $holds = array_filter([$raw['rules'][$feature]['paused_at'] ?? null, $raw['releases_paused_at']], static fn (?int $t): bool => $t !== null);
            if ((bool) $change->scheduled && $holds !== [] && (int) Registry::ts($change->at) > min($holds)) {
                continue; // waiting for a resume
            }
            Catalog::transaction(function () use ($change, $feature, &$done): void {
                if (Catalog::table('platform_feature_changes')->where('id', $change->id)->whereNull('noted_at')->update(['noted_at' => now()]) === 1) {
                    $plans = $change->plans !== null ? json_decode((string) $change->plans, true) : null;
                    $this->audit->record('features.release_ran', 'system', ['feature', $feature], null, null, null, [
                        'change' => (string) $change->id, 'at' => (string) $change->at, 'state' => $change->state,
                        'plans' => is_array($plans) ? $plans : null, 'percent' => $change->percent,
                    ]);
                    $done++;
                }
            });
        }

        return $done;
    }

    private function expired(): int
    {
        $rows = Catalog::table('workspace_features')->whereNotNull('ends_at')->where('ends_at', '<=', CarbonImmutable::now())->limit(500)
            ->get(['workspace_id', 'feature', 'enabled', 'ends_at']);
        $done = 0;
        foreach ($rows as $row) {
            Catalog::transaction(function () use ($row, &$done): void {
                $deleted = Catalog::table('workspace_features')->where('workspace_id', $row->workspace_id)->where('feature', $row->feature)
                    ->where('ends_at', $row->ends_at)->delete();
                if ($deleted === 1) {
                    Features::invalidate((string) $row->workspace_id);
                    $this->audit->record('flags.override_expired', 'system', ['workspace', (string) $row->workspace_id], (string) $row->workspace_id, null, null, [
                        'feature' => (string) $row->feature, 'override' => (bool) $row->enabled, 'ends_at' => (string) $row->ends_at,
                    ]);
                    $done++;
                }
            });
        }

        return $done;
    }

    private function url(): string
    {
        return rtrim((string) config('app.frontend_url', config('app.url')), '/');
    }
}
