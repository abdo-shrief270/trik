<?php

declare(strict_types=1);

namespace App\Support\Features;

use App\Support\Cache\Generational;
use App\Support\Realtime\Live;
use App\Support\Sharding\Catalog;
use Carbon\CarbonImmutable;

/**
 * Every feature's rule and changes, and "pause all releases" (FLAGS.md): the app-wide half of the resolver. Raw rows
 * are cached (Generational, one entry for the whole app, bumped by every change in Trik HQ), and dates are evaluated
 * when read, so the cache never needs to expire at the next release. Cache down: read from the catalog. Registry
 * tables (no row-level security): platform configuration, written only by staff.
 *
 * @phpstan-type RuleRow array{stage: string|null, seller_view: string, expected_at: int|null, paused_at: int|null, emergency_at: int|null}
 * @phpstan-type ChangeRow array{id: string, at: int, scheduled: bool, state: string|null, plans: list<string>|null, percent: int|null}
 * @phpstan-type Raw array{rules: array<string, RuleRow>, changes: array<string, list<ChangeRow>>, releases_paused_at: int|null}
 */
final class Registry
{
    public const string NAME = 'features-registry';

    public const string ID = 'all';

    private const int TTL = 300;

    /** @return Raw */
    public static function raw(): array
    {
        $memo = Memo::get(self::NAME);
        if ($memo !== null) {
            /** @var Raw $memo */
            return $memo;
        }
        $epoch = Memo::epoch();
        /** @var Raw $raw */
        $raw = Generational::remember(self::NAME, self::ID, self::TTL, static fn (): array => self::load());
        Memo::put(self::NAME, $raw, $epoch);

        return $raw;
    }

    /** The feature's rule now, or null when it has none (it follows today's rules: overrides, the lab, config). */
    public static function rule(string $feature, ?int $now = null): ?Rule
    {
        $raw = self::raw();
        $row = $raw['rules'][$feature] ?? null;
        if ($row === null) {
            return null;
        }

        return Rule::fold($feature, $row, $raw['changes'][$feature] ?? [], $raw['releases_paused_at'], $now ?? self::now());
    }

    /** @return array<string, Rule> every feature that has a rule */
    public static function rules(?int $now = null): array
    {
        return self::rulesFrom(self::raw(), $now ?? self::now());
    }

    /**
     * The rules from raw rows (the cached ones, or a change HQ is previewing).
     *
     * @param  Raw  $raw
     * @return array<string, Rule>
     */
    public static function rulesFrom(array $raw, int $now): array
    {
        $rules = [];
        foreach ($raw['rules'] as $feature => $row) {
            $rules[$feature] = Rule::fold($feature, $row, $raw['changes'][$feature] ?? [], $raw['releases_paused_at'], $now);
        }

        return $rules;
    }

    /** Whether any feature is (or is scheduled to be) sold by plan: only then is a workspace's plan read. */
    public static function soldByPlan(): bool
    {
        foreach (self::raw()['changes'] as $changes) {
            foreach ($changes as $change) {
                if ($change['state'] === Rule::STATE_PLANS) {
                    return true;
                }
            }
        }

        return false;
    }

    public static function now(): int
    {
        return CarbonImmutable::now()->getTimestamp();
    }

    /** Call in the catalog transaction of any change to rules, changes, picks' rules or the release pause. */
    public static function invalidate(): void
    {
        Memo::forgetAround(self::NAME);
        Generational::invalidate(self::NAME, self::ID);
        Live::everyone('features');
    }

    /** @return Raw */
    public static function load(): array
    {
        // one statement: see Features::load()
        $row = Catalog::selectOne(<<<'SQL'
            select (select json_agg(json_build_object('feature', r.feature, 'stage', r.stage, 'seller_view', r.seller_view,
                    'expected_at', floor(extract(epoch from r.expected_at))::bigint, 'paused_at', floor(extract(epoch from r.paused_at))::bigint,
                    'emergency_at', floor(extract(epoch from r.emergency_at))::bigint)) from platform_feature_rules r) as rules,
                (select json_agg(json_build_object('id', c.id, 'feature', c.feature, 'at', floor(extract(epoch from c.at))::bigint,
                    'scheduled', c.scheduled, 'state', c.state, 'plans', c.plans, 'percent', c.percent) order by c.at, c.created_at, c.id)
                    from platform_feature_changes c where c.status = 'active') as changes,
                (select floor(extract(epoch from p.releases_paused_at))::bigint from platform_feature_controls p where p.id = 1) as releases_paused_at
            SQL);
        $rules = [];
        foreach (self::rows($row->rules ?? null) as $r) {
            $rules[(string) $r['feature']] = [
                'stage' => $r['stage'] !== null ? (string) $r['stage'] : null,
                'seller_view' => (string) $r['seller_view'],
                'expected_at' => self::int($r['expected_at']),
                'paused_at' => self::int($r['paused_at']),
                'emergency_at' => self::int($r['emergency_at']),
            ];
        }
        $changes = [];
        foreach (self::rows($row->changes ?? null) as $c) {
            $changes[(string) $c['feature']][] = [
                'id' => (string) $c['id'],
                'at' => (int) $c['at'],
                'scheduled' => (bool) $c['scheduled'],
                'state' => $c['state'] !== null ? (string) $c['state'] : null,
                'plans' => is_array($c['plans']) ? array_values(array_map('strval', $c['plans'])) : null,
                'percent' => self::int($c['percent']),
            ];
        }
        $paused = self::int($row->releases_paused_at ?? null);
        $now = self::now();
        foreach ($rules as $feature => $row) {
            if (isset($changes[$feature])) {
                $changes[$feature] = self::compact($feature, $row, $changes[$feature], $paused, $now);
            }
        }

        return ['rules' => $rules, 'changes' => $changes, 'releases_paused_at' => $paused];
    }

    /**
     * The changes that have applied become one (they can't be moved or held any more), so what every request reads and
     * folds stays small however long a feature's history is. The ones still to come are kept as they are.
     *
     * @param  RuleRow  $row
     * @param  list<ChangeRow>  $changes
     * @return list<ChangeRow>
     */
    private static function compact(string $feature, array $row, array $changes, ?int $releasesPausedAt, int $now): array
    {
        $rule = Rule::fold($feature, $row, $changes, $releasesPausedAt, $now);
        if ($rule->changedAt === null) {
            return $changes;
        }
        $holds = array_filter([$row['paused_at'], $releasesPausedAt], static fn (?int $t): bool => $t !== null);
        $hold = $holds === [] ? null : min($holds);
        $waiting = array_values(array_filter($changes, static fn (array $c): bool => $c['at'] > $now || ($c['scheduled'] && $hold !== null && $c['at'] > $hold)));

        return [['id' => '', 'at' => $rule->changedAt, 'scheduled' => false, 'state' => $rule->state, 'plans' => $rule->plans, 'percent' => $rule->percent], ...$waiting];
    }

    /** @return list<array<string, mixed>> the rows of a json_agg() column (null when there are none) */
    public static function rows(mixed $json): array
    {
        $rows = is_string($json) ? json_decode($json, true, 32, JSON_THROW_ON_ERROR) : null;

        return is_array($rows) ? array_values(array_filter($rows, is_array(...))) : [];
    }

    public static function int(mixed $value): ?int
    {
        return $value === null ? null : (int) $value;
    }

    public static function ts(mixed $value): ?int
    {
        return $value === null ? null : CarbonImmutable::parse((string) $value)->getTimestamp();
    }
}
