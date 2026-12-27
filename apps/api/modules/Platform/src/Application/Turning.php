<?php

declare(strict_types=1);

namespace Modules\Platform\Application;

use App\Support\Sharding\Catalog;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Modules\Platform\Application\Jobs\TellWhatTurned;

/**
 * What begins or ends by the clock alone: a planned announcement, a planned release of a feature, the end of a workspace's own
 * setting for one. Dates count when they are read, so nothing has to happen for them to be true; but a screen that is open
 * doesn't read. Every minute this looks a little more than a minute ahead and queues, for that very second, the job that tells
 * the screens (once: a change of plan in between makes one message too many, never one too few).
 */
final class Turning
{
    private const int AHEAD_SECONDS = 75;

    public function __construct(private readonly Announcements $announcements) {}

    /** @return int how many were queued */
    public function plan(): int
    {
        [$from, $to] = [now(), now()->addSeconds(self::AHEAD_SECONDS)];
        $queued = 0;
        foreach ($this->announcements->turning($from, $to) as $t) {
            $queued += $this->tellAt('notices', $t['key'], $t['at'], $t['workspaces']);
        }
        foreach (Catalog::table('platform_feature_changes')->where('status', 'active')->where('at', '>', $from)->where('at', '<=', $to)->distinct()->limit(500)->pluck('at') as $at) {
            $at = Carbon::parse((string) $at);
            $queued += $this->tellAt('features', 'release:'.$at->getTimestamp(), $at, null);
        }
        foreach (Catalog::table('workspace_features')->where('ends_at', '>', $from)->where('ends_at', '<=', $to)->limit(500)->get(['workspace_id', 'ends_at']) as $row) {
            $at = Carbon::parse((string) $row->ends_at);
            $queued += $this->tellAt('features', $row->workspace_id.':'.$at->getTimestamp(), $at, [(string) $row->workspace_id]);
        }

        return $queued;
    }

    /** @param list<string>|null $workspaceIds */
    private function tellAt(string $area, string $key, Carbon $at, ?array $workspaceIds): int
    {
        if (! Cache::add("turning:{$area}:{$key}", 1, 300)) {
            return 0; // queued a minute ago
        }
        TellWhatTurned::dispatch($area, $workspaceIds)->delay($at->ceilSecond());

        return 1;
    }
}
