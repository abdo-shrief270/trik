<?php

declare(strict_types=1);

namespace Modules\Automations\Application;

use App\Support\Cache\Generational;
use Illuminate\Support\Facades\DB;
use Modules\Automations\Domain\TextNormalizer;
use Modules\Automations\Domain\TriggerType;

/**
 * The workspace's active automations and their triggers, as the hot paths read them: cached per workspace under a
 * generation (`Generational`), so a webhook batch reads nothing from the database on a hit and one statement on a miss;
 * every publish, pause, resume, archive and rollback bumps it (now, and again after the shard's transaction commits).
 * Keywords are folded once, here.
 */
final class AutomationIndex
{
    /** v2: keywords folded with the Persian yeh and kaf as Arabic (an index cached before the rule is never read). */
    private const string CACHE = 'automations-index-v2';

    /** The previous release's index, still read while a deploy rolls out: a change bumps both. */
    private const string PREVIOUS_CACHE = 'automations-index';

    /**
     * The published automations (active and paused), in priority order (lower first, then oldest).
     *
     * @return list<array{id: string, version_id: string, status: string, trigger: string, priority: int, exit_on_order: bool, params: array<string, mixed>, keywords: list<string>}>
     */
    public static function published(string $workspaceId): array
    {
        return Generational::remember(self::CACHE, $workspaceId, 3600, static fn (): array => self::load());
    }

    /** @return list<array{id: string, version_id: string, status: string, trigger: string, priority: int, exit_on_order: bool, params: array<string, mixed>, keywords: list<string>}> */
    public static function active(string $workspaceId): array
    {
        return array_values(array_filter(self::published($workspaceId), fn (array $a): bool => $a['status'] === 'active'));
    }

    /** Does a published automation end its runs when the customer orders (paused ones' runs go on, so they count)? */
    public static function exitsOnOrder(string $workspaceId): bool
    {
        foreach (self::published($workspaceId) as $a) {
            if ($a['exit_on_order']) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<TriggerType>  $triggers
     * @return list<array{id: string, version_id: string, status: string, trigger: string, priority: int, exit_on_order: bool, params: array<string, mixed>, keywords: list<string>}>
     */
    public static function forTriggers(string $workspaceId, array $triggers): array
    {
        $wanted = array_map(fn (TriggerType $t): string => $t->value, $triggers);

        return array_values(array_filter(self::active($workspaceId), fn (array $a): bool => in_array($a['trigger'], $wanted, true)));
    }

    public static function changed(string $workspaceId): void
    {
        foreach ([self::CACHE, self::PREVIOUS_CACHE] as $cache) {
            Generational::bump($cache, $workspaceId);
            DB::afterCommit(static fn () => rescue(static fn () => Generational::bump($cache, $workspaceId)));
        }
    }

    /** @return list<array{id: string, version_id: string, status: string, trigger: string, priority: int, exit_on_order: bool, params: array<string, mixed>, keywords: list<string>}> */
    private static function load(): array
    {
        $rows = DB::select(
            "select a.id, a.status, a.priority, v.id as version_id, v.trigger_type, v.definition -> 'trigger' as trigger,"
            ." coalesce((v.definition -> 'exit' ->> 'on_order')::boolean, false) as exit_on_order from automations_automations a"
            ." join automations_versions v on v.id = a.published_version_id where a.status in ('active', 'paused') order by a.priority, a.id",
        );
        $out = [];
        foreach ($rows as $r) {
            $params = json_decode((string) $r->trigger, true);
            $params = is_array($params) ? $params : [];
            $keywords = [];
            foreach (is_array($params['keywords'] ?? null) ? $params['keywords'] : [] as $k) {
                $folded = is_string($k) ? TextNormalizer::fold($k) : '';
                if ($folded !== '') {
                    $keywords[] = $folded;
                }
            }
            unset($params['keywords']);
            $out[] = ['id' => (string) $r->id, 'version_id' => (string) $r->version_id, 'status' => (string) $r->status, 'trigger' => (string) $r->trigger_type,
                'priority' => (int) $r->priority, 'exit_on_order' => (bool) $r->exit_on_order, 'params' => $params, 'keywords' => $keywords];
        }

        return $out;
    }
}
