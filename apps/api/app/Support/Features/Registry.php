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

    /** @return Raw */
    public static function load(): array
    {
        $rules = [];
        foreach (Catalog::table('platform_feature_rules')->get(['feature', 'stage', 'seller_view', 'expected_at', 'paused_at', 'emergency_at']) as $row) {
            $rules[(string) $row->feature] = [
                'stage' => $row->stage !== null ? (string) $row->stage : null,
                'seller_view' => (string) $row->seller_view,
                'expected_at' => self::ts($row->expected_at),
                'paused_at' => self::ts($row->paused_at),
                'emergency_at' => self::ts($row->emergency_at),
            ];
        }
        $changes = [];
        $rows = Catalog::table('platform_feature_changes')->where('status', 'active')->orderBy('at')->orderBy('created_at')->orderBy('id')
            ->get(['id', 'feature', 'at', 'scheduled', 'state', 'plans', 'percent']);
        foreach ($rows as $row) {
            $plans = $row->plans !== null ? json_decode((string) $row->plans, true) : null;
            $changes[(string) $row->feature][] = [
                'id' => (string) $row->id,
                'at' => (int) self::ts($row->at),
                'scheduled' => (bool) $row->scheduled,
                'state' => $row->state !== null ? (string) $row->state : null,
                'plans' => is_array($plans) ? array_values(array_map('strval', $plans)) : null,
                'percent' => $row->percent !== null ? (int) $row->percent : null,
            ];
        }
        $paused = Catalog::table('platform_feature_controls')->where('id', 1)->value('releases_paused_at');

        return ['rules' => $rules, 'changes' => $changes, 'releases_paused_at' => self::ts($paused)];
    }

    public static function ts(mixed $value): ?int
    {
        return $value === null ? null : CarbonImmutable::parse((string) $value)->getTimestamp();
    }
}
