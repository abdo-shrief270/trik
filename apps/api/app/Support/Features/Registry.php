<?php

declare(strict_types=1);

namespace App\Support\Features;

use App\Support\Cache\Generational;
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
    }

    /** @return Raw (one query: the rules, the active changes in order, and the release pause) */
    public static function load(): array
    {
        $row = Catalog::selectOne(<<<'SQL'
            select
                (select coalesce(json_agg(json_build_object('feature', r.feature, 'stage', r.stage, 'seller_view', r.seller_view,
                    'expected_at', r.expected_at, 'paused_at', r.paused_at, 'emergency_at', r.emergency_at)), '[]'::json)
                 from platform_feature_rules r) as rules,
                (select coalesce(json_agg(json_build_object('id', c.id, 'feature', c.feature, 'at', c.at, 'scheduled', c.scheduled,
                    'state', c.state, 'plans', c.plans, 'percent', c.percent) order by c.at, c.created_at, c.id), '[]'::json)
                 from platform_feature_changes c where c.status = 'active') as changes,
                (select releases_paused_at from platform_feature_controls where id = 1) as releases_paused_at
            SQL);
        /** @var list<array<string, mixed>> $ruleRows */
        $ruleRows = json_decode((string) ($row->rules ?? '[]'), true) ?: [];
        /** @var list<array<string, mixed>> $changeRows */
        $changeRows = json_decode((string) ($row->changes ?? '[]'), true) ?: [];

        $rules = [];
        foreach ($ruleRows as $r) {
            $rules[(string) $r['feature']] = [
                'stage' => isset($r['stage']) ? (string) $r['stage'] : null,
                'seller_view' => (string) $r['seller_view'],
                'expected_at' => self::ts($r['expected_at'] ?? null),
                'paused_at' => self::ts($r['paused_at'] ?? null),
                'emergency_at' => self::ts($r['emergency_at'] ?? null),
            ];
        }
        $changes = [];
        foreach ($changeRows as $c) {
            $plans = $c['plans'] ?? null;
            $changes[(string) $c['feature']][] = [
                'id' => (string) $c['id'],
                'at' => (int) self::ts($c['at']),
                'scheduled' => (bool) $c['scheduled'],
                'state' => isset($c['state']) ? (string) $c['state'] : null,
                'plans' => is_array($plans) ? array_values(array_map('strval', $plans)) : null,
                'percent' => isset($c['percent']) ? (int) $c['percent'] : null,
            ];
        }

        return ['rules' => $rules, 'changes' => $changes, 'releases_paused_at' => self::ts($row->releases_paused_at ?? null)];
    }

    public static function ts(mixed $value): ?int
    {
        return $value === null ? null : CarbonImmutable::parse((string) $value)->getTimestamp();
    }
}
