<?php

declare(strict_types=1);

namespace Modules\Platform\Application\Features;

use App\Support\Features\Decision;
use App\Support\Features\Dependencies;
use App\Support\Features\Features;
use App\Support\Features\Registry;
use App\Support\Features\Rule;
use App\Support\Features\WorkspacePlans;
use App\Support\Http\Problem;
use App\Support\Sharding\Catalog;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Modules\Platform\Application\PlatformAudit;
use Modules\Platform\Application\StaffContext;

/**
 * Trik HQ's changes to who gets a feature (feature flags v2, FLAGS.md). Every change has a reason, is audited
 * (`features.*` in the platform audit log, target `feature`) and invalidates the app-wide rules (Registry) in its
 * catalog transaction, so every worker sees it at once. Who gets a feature is a timeline of changes
 * (platform_feature_changes): a change now, at a date, or in percent steps; dates are evaluated when read.
 * Turning a feature off never deletes anything: each module keeps its data and its waiting work, as it does today.
 *
 * @phpstan-import-type Raw from Registry
 * @phpstan-import-type ChangeRow from Registry
 *
 * @phpstan-type Input array{state?: string|null, plans?: list<string>|null, percent?: int|null, at?: string|null, steps?: list<array{percent: int, at?: string|null}>|null, stage?: string|null, seller_view?: string|null, expected_at?: string|null, with_needs?: bool}
 */
final class FeatureRules
{
    public function __construct(
        private readonly PlatformAudit $audit,
        private readonly StaffContext $staff,
        private readonly FeaturePopulation $population,
        private readonly WorkspacePlans $plans,
    ) {}

    /**
     * What a change would do, without saving it: per feature, how many workspaces it turns on and off once it has fully
     * applied (its last step), and the features it needs that would keep it off.
     *
     * @param  Input  $input
     * @return array{at: string, changes: array<string, array{turns_on: int, turns_off: int}>, needs: list<array{feature: string, workspaces: int}>, widens: list<string>}
     */
    public function preview(string $feature, array $input): array
    {
        $plan = $this->plan($feature, $input);

        return ['at' => gmdate('Y-m-d\TH:i:s\Z', $plan['until']), 'changes' => $plan['diff'], 'needs' => $plan['needs'], 'widens' => self::touched($plan)];
    }

    /**
     * Saves a change. A change that a feature it needs would keep off is refused (409 `feature-needs`, with the needs)
     * unless `with_needs`: then each need is widened in the same change (never narrowed).
     *
     * @param  Input  $input
     * @return array{changes: array<string, array{turns_on: int, turns_off: int}>, widens: list<string>}
     */
    public function change(string $feature, array $input, string $reason): array
    {
        $plan = $this->plan($feature, $input);
        if ($plan['needs'] !== [] && ! ($input['with_needs'] ?? false)) {
            throw Problem::make(409, 'feature-needs', 'A feature this one needs is off for some of the workspaces it would reach. Turn both on in one change (with_needs), or widen the need first.', ['needs' => $plan['needs']]);
        }
        if ($plan['cut'] !== []) {
            throw Problem::unprocessable('choice-required', 'Some workspaces would lose a feature their plan includes. Take it out of a plan on the plan matrix, which asks what current customers keep.', ['losing' => [$feature => count($plan['cut'])]]);
        }
        $before = Registry::rule($feature);

        Catalog::transaction(function () use ($feature, $input, $reason, $plan, $before): void {
            $this->ensureRule($feature);
            $meta = $this->meta($input);
            if ($meta !== []) {
                Catalog::table('platform_feature_rules')->where('feature', $feature)->update([...$meta, 'updated_by' => $this->staff->userId(), 'updated_at' => now()]);
            }
            foreach ($plan['widened'] as $need => $entries) {
                $this->ensureRule($need);
                foreach ($entries as $entry) {
                    $this->insertChange($need, $entry, "Needed by {$feature}: {$reason}");
                }
            }
            foreach ($plan['picks'] as $need => $workspaces) {
                $this->ensureRule($need);
                foreach ($workspaces as $workspaceId) {
                    Catalog::table('platform_feature_picks')->insertOrIgnore(['feature' => $need, 'workspace_id' => $workspaceId,
                        'reason' => mb_substr("Needed by {$feature}: {$reason}", 0, 500), 'added_by' => $this->staff->userId(), 'added_at' => now()]);
                    Features::invalidate($workspaceId);
                }
            }
            foreach ($plan['entries'] as $entry) {
                $this->insertChange($feature, $entry, $reason);
            }
            Registry::invalidate();
            $this->record('features.changed', $feature, $reason, [
                'before' => $before !== null ? self::summary($before) : null,
                'change' => array_diff_key($input, ['with_needs' => true]),
                'needs_widened' => self::touched($plan),
                'needs_picked' => array_map(static fn (array $ws): int => count($ws), $plan['picks']),
                'preview' => $plan['diff'],
            ]);
        });

        return ['changes' => $plan['diff'], 'widens' => self::touched($plan)];
    }

    /**
     * @param  array{widened: array<string, list<ChangeRow>>, picks: array<string, list<string>>, ...}  $plan
     * @return list<string> the needs a change turns on with it
     */
    private static function touched(array $plan): array
    {
        return array_values(array_unique([...array_keys($plan['widened']), ...array_keys($plan['picks'])]));
    }

    /** Pick a customer: on for that workspace whatever its plan, outside the steps (an override still wins). */
    public function pick(string $feature, string $workspaceId, string $reason): void
    {
        Catalog::transaction(function () use ($feature, $workspaceId, $reason): void {
            $this->ensureRule($feature);
            Catalog::table('platform_feature_picks')->upsert(
                [['feature' => $feature, 'workspace_id' => $workspaceId, 'reason' => mb_substr($reason, 0, 500), 'added_by' => $this->staff->userId(), 'added_at' => now()]],
                ['feature', 'workspace_id'], ['reason', 'added_by'],
            );
            Registry::invalidate();
            Features::invalidate($workspaceId);
            $this->record('features.picked', $feature, $reason, [], $workspaceId);
        });
    }

    public function unpick(string $feature, string $workspaceId, string $reason): void
    {
        Catalog::transaction(function () use ($feature, $workspaceId, $reason): void {
            $deleted = Catalog::table('platform_feature_picks')->where('feature', $feature)->where('workspace_id', $workspaceId)->delete();
            if ($deleted === 0) {
                throw Problem::notFound('not-picked', 'This workspace is not a picked customer of this feature.');
            }
            Features::invalidate($workspaceId);
            $this->record('features.unpicked', $feature, $reason, [], $workspaceId);
        });
    }

    /** Pause: changes made ahead of their time wait (a change made now still applies). */
    public function pause(string $feature, string $reason): void
    {
        Catalog::transaction(function () use ($feature, $reason): void {
            $this->ensureRule($feature);
            $updated = Catalog::table('platform_feature_rules')->where('feature', $feature)->whereNull('paused_at')
                ->update(['paused_at' => now(), 'paused_reason' => mb_substr($reason, 0, 500), 'updated_by' => $this->staff->userId(), 'updated_at' => now()]);
            if ($updated === 0) {
                throw Problem::conflict('feature-paused', 'This feature is already paused.');
            }
            Registry::invalidate();
            $this->record('features.paused', $feature, $reason);
        });
    }

    /**
     * Resume: the waiting changes move later by the length of the pause, so the steps keep their spacing and a long
     * pause never jumps several steps at once.
     */
    public function resume(string $feature, string $reason): void
    {
        Catalog::transaction(function () use ($feature, $reason): void {
            $pausedAt = Catalog::table('platform_feature_rules')->where('feature', $feature)->lockForUpdate()->value('paused_at');
            if ($pausedAt === null) {
                throw Problem::conflict('feature-not-paused', 'This feature is not paused.');
            }
            $shifted = $this->shift([$feature], CarbonImmutable::parse((string) $pausedAt));
            Catalog::table('platform_feature_rules')->where('feature', $feature)
                ->update(['paused_at' => null, 'paused_reason' => null, 'updated_by' => $this->staff->userId(), 'updated_at' => now()]);
            Registry::invalidate();
            $this->record('features.resumed', $feature, $reason, ['moved' => $shifted]);
        });
    }

    /** Roll back to a lower percent now, and pause so the next step waits. */
    public function rollback(string $feature, int $percent, string $reason): void
    {
        $rule = Registry::rule($feature);
        if ($rule === null || $rule->percent <= $percent) {
            throw Problem::conflict('nothing-to-roll-back', 'The feature is not above that percent.');
        }
        Catalog::transaction(function () use ($feature, $percent, $reason, $rule): void {
            $now = CarbonImmutable::now();
            $this->insertChange($feature, ['id' => (string) Str::uuid7(), 'at' => $now->getTimestamp(), 'scheduled' => false, 'state' => null, 'plans' => null, 'percent' => $percent], $reason);
            Catalog::table('platform_feature_rules')->where('feature', $feature)->whereNull('paused_at')
                ->update(['paused_at' => $now, 'paused_reason' => mb_substr($reason, 0, 500), 'updated_by' => $this->staff->userId(), 'updated_at' => now()]);
            Registry::invalidate();
            $this->record('features.rolled_back', $feature, $reason, ['from' => (string) $rule->percent, 'to' => (string) $percent]);
        });
    }

    /** Stop the feature for the whole app, System Lab included: beats every override and rule. */
    public function emergencyOff(string $feature, string $reason): void
    {
        Catalog::transaction(function () use ($feature, $reason): void {
            $this->ensureRule($feature);
            $updated = Catalog::table('platform_feature_rules')->where('feature', $feature)->whereNull('emergency_at')
                ->update(['emergency_at' => now(), 'emergency_reason' => mb_substr($reason, 0, 500), 'emergency_by' => $this->staff->userId(), 'updated_at' => now()]);
            if ($updated === 0) {
                throw Problem::conflict('feature-stopped', 'This feature is already stopped for everyone.');
            }
            Registry::invalidate();
            $this->record('features.emergency_off', $feature, $reason);
        });
    }

    public function emergencyLift(string $feature, string $reason): void
    {
        Catalog::transaction(function () use ($feature, $reason): void {
            $updated = Catalog::table('platform_feature_rules')->where('feature', $feature)->whereNotNull('emergency_at')
                ->update(['emergency_at' => null, 'emergency_reason' => null, 'emergency_by' => null, 'updated_by' => $this->staff->userId(), 'updated_at' => now()]);
            if ($updated === 0) {
                throw Problem::conflict('feature-not-stopped', 'This feature is not stopped.');
            }
            Registry::invalidate();
            $this->record('features.emergency_lifted', $feature, $reason);
        });
    }

    /** Move a change that hasn't happened yet (or is waiting for a resume) to another time. */
    public function reschedule(string $feature, string $changeId, CarbonImmutable $at, string $reason): void
    {
        Catalog::transaction(function () use ($feature, $changeId, $at, $reason): void {
            $from = $this->pendingChange($feature, $changeId);
            $this->keepOrder($feature, $changeId, $from, $at);
            Catalog::table('platform_feature_changes')->where('id', $changeId)
                ->update(['at' => $at, 'scheduled' => true, 'noted_at' => null, 'updated_at' => now()]);
            Registry::invalidate();
            $this->record('features.rescheduled', $feature, $reason, ['change' => $changeId, 'from' => $from->toIso8601ZuluString(), 'to' => $at->toIso8601ZuluString()]);
        });
    }

    /** A step keeps its place: moved past the next one (or before the last), the percent would go down. */
    private function keepOrder(string $feature, string $changeId, CarbonImmutable $from, CarbonImmutable $at): void
    {
        $rows = Catalog::table('platform_feature_changes')->where('feature', $feature)->where('status', 'active')->where('scheduled', true)
            ->whereNotNull('percent')->whereNull('noted_at')->get(['id', 'at', 'percent']);
        $moved = $rows->firstWhere('id', $changeId);
        if ($moved === null) {
            return;
        }
        foreach ($rows as $row) {
            $other = (int) Registry::ts($row->at);
            $passesHigher = $other > $from->getTimestamp() && $other <= $at->getTimestamp() && (int) $row->percent > (int) $moved->percent;
            $passesLower = $other < $from->getTimestamp() && $other >= $at->getTimestamp() && (int) $row->percent < (int) $moved->percent;
            if ($passesHigher || $passesLower) {
                throw Problem::unprocessable('steps-out-of-order', 'Each step needs a higher percent and a later time than the one before.');
            }
        }
    }

    public function cancel(string $feature, string $changeId, string $reason): void
    {
        Catalog::transaction(function () use ($feature, $changeId, $reason): void {
            $this->pendingChange($feature, $changeId);
            Catalog::table('platform_feature_changes')->where('id', $changeId)->update(['status' => 'cancelled', 'updated_at' => now()]);
            Registry::invalidate();
            $this->record('features.cancelled', $feature, $reason, ['change' => $changeId]);
        });
    }

    /** Pause every release: no change made ahead of its time applies until resumed. */
    public function pauseReleases(string $reason): void
    {
        Catalog::transaction(function () use ($reason): void {
            $paused = Catalog::table('platform_feature_controls')->where('id', 1)->lockForUpdate()->value('releases_paused_at');
            if ($paused !== null) {
                throw Problem::conflict('releases-paused', 'Releases are already paused.');
            }
            Catalog::table('platform_feature_controls')->upsert(
                [['id' => 1, 'releases_paused_at' => now(), 'paused_reason' => mb_substr($reason, 0, 500), 'paused_by' => $this->staff->userId(), 'updated_at' => now()]],
                ['id'], ['releases_paused_at', 'paused_reason', 'paused_by', 'updated_at'],
            );
            Registry::invalidate();
            $this->record('features.releases_paused', null, $reason);
        });
    }

    public function resumeReleases(string $reason): void
    {
        Catalog::transaction(function () use ($reason): void {
            $paused = Catalog::table('platform_feature_controls')->where('id', 1)->lockForUpdate()->value('releases_paused_at');
            if ($paused === null) {
                throw Problem::conflict('releases-not-paused', 'Releases are not paused.');
            }
            // features paused on their own move when they are resumed
            $features = array_values(Catalog::table('platform_feature_rules')->whereNull('paused_at')->pluck('feature')->map(fn ($f): string => (string) $f)->all());
            $shifted = $this->shift($features, CarbonImmutable::parse((string) $paused));
            // what a feature paused meanwhile was already holding back stays held until that feature is resumed
            Catalog::table('platform_feature_rules')->where('paused_at', '>', $paused)->update(['paused_at' => $paused, 'updated_at' => now()]);
            Catalog::table('platform_feature_controls')->where('id', 1)->update(['releases_paused_at' => null, 'paused_reason' => null, 'paused_by' => $this->staff->userId(), 'updated_at' => now()]);
            Registry::invalidate();
            $this->record('features.releases_resumed', null, $reason, ['moved' => $shifted]);
        });
    }

    /**
     * The plan matrix: which plans include each feature sold by plan. Taking a feature out of a plan never cuts the
     * workspaces that have it from that plan mid-period without a choice (`keep`): `renewal` keeps it until their
     * term ends, `forever` keeps it for good (each as an override on the workspace), `lock` locks it when saved.
     *
     * @param  list<array{feature: string, plan: string, included: bool}>  $changes
     * @return array{changes: array<string, array{turns_on: int, turns_off: int}>, kept: int}
     */
    public function changePlans(array $changes, ?string $keep, string $reason, bool $dryRun = false): array
    {
        $known = $this->plans->keys();
        $now = Registry::now();
        $rules = Registry::rules($now);
        $sets = [];
        foreach ($changes as $c) {
            if (! in_array($c['plan'], $known, true)) {
                throw Problem::unprocessable('unknown-plan', "Unknown plan {$c['plan']}.");
            }
            $rule = $rules[$c['feature']] ?? null;
            if ($rule === null || $rule->state !== Rule::STATE_PLANS) {
                throw Problem::unprocessable('feature-not-by-plan', "{$c['feature']} is not sold by plan: set it to \"by plan\" on its page first.");
            }
            $sets[$c['feature']] ??= $rule->plans;
            $sets[$c['feature']] = $c['included']
                ? array_values(array_unique([...$sets[$c['feature']], $c['plan']]))
                : array_values(array_diff($sets[$c['feature']], [$c['plan']]));
        }

        $raw = Registry::raw();
        $entries = [];
        foreach ($sets as $feature => $plans) {
            $entry = ['id' => (string) Str::uuid7(), 'at' => $now, 'scheduled' => false, 'state' => null, 'plans' => $plans, 'percent' => null];
            $entries[$feature] = $entry;
            $raw['changes'][$feature][] = $entry;
        }
        $states = $this->population->load();
        $features = Features::known();
        $before = FeaturePopulation::decide($states, $rules, $now, $features);
        $after = FeaturePopulation::decide($states, Registry::rulesFrom($raw, $now), $now, $features);

        // the workspaces that lose a feature they have from their plan
        $losing = [];
        foreach ($sets as $feature => $_) {
            foreach ($before as $workspaceId => $decisions) {
                if ($decisions[$feature]->rule === Decision::PLAN && ! $after[$workspaceId][$feature]->on) {
                    $losing[$feature][$workspaceId] = $states[$workspaceId]['plan']['period_end'] ?? null;
                }
            }
        }
        if ($losing !== [] && ! in_array($keep, ['renewal', 'forever', 'lock'], true)) {
            throw Problem::unprocessable('choice-required', 'Some workspaces lose a feature they have: choose keep = renewal, forever or lock.', [
                'losing' => array_map(static fn (array $ws): int => count($ws), $losing),
            ]);
        }
        // added to a plan that doesn't have what the feature needs: nobody on it would get it
        $blocked = [];
        foreach (array_keys($sets) as $feature) {
            foreach ($after as $workspaceId => $decisions) {
                $need = self::blocker($before[$workspaceId], $feature) === null ? self::blocker($decisions, $feature) : null;
                if ($need !== null) {
                    $blocked[$need] = ($blocked[$need] ?? 0) + 1;
                }
            }
        }
        if ($blocked !== [] && ! $dryRun) {
            ksort($blocked);
            throw Problem::make(409, 'feature-needs', 'A feature this one needs is not on the same plans. Tick both in one change.',
                ['needs' => array_map(static fn (string $f, int $n): array => ['feature' => $f, 'workspaces' => $n], array_keys($blocked), array_values($blocked))]);
        }
        $diff = FeaturePopulation::diff($before, $after);
        $kept = $keep === 'lock' ? 0 : array_sum(array_map('count', $losing));
        if ($dryRun) {
            return ['changes' => $diff, 'kept' => $kept];
        }

        Catalog::transaction(function () use ($entries, $losing, $keep, $reason, $diff, $kept): void {
            foreach ($entries as $feature => $entry) {
                $this->insertChange($feature, $entry, $reason);
            }
            if ($keep !== 'lock') {
                foreach ($losing as $feature => $workspaces) {
                    foreach ($workspaces as $workspaceId => $periodEnd) {
                        // an override set by staff already wins: it is left alone, unless its end has passed
                        Catalog::table('workspace_features')->where('workspace_id', $workspaceId)->where('feature', $feature)->where('ends_at', '<=', CarbonImmutable::now())->delete();
                        Catalog::table('workspace_features')->insertOrIgnore([
                            'workspace_id' => $workspaceId, 'feature' => $feature, 'enabled' => true,
                            'reason' => mb_substr("Kept from a plan change: {$reason}", 0, 500),
                            'ends_at' => $keep === 'renewal' ? $periodEnd : null,
                            'updated_by' => $this->staff->userId(), 'updated_at' => now(),
                        ]);
                        Features::invalidate($workspaceId);
                    }
                }
            }
            Registry::invalidate();
            $this->record('features.plans_changed', null, $reason, ['plans' => array_map(static fn (array $e): array => $e['plans'], $entries), 'keep' => $keep, 'kept' => $kept, 'preview' => $diff]);
        });

        return ['changes' => $diff, 'kept' => $kept];
    }

    /**
     * The change worked out without saving: its timeline entries, the needs it widens, and what it does.
     *
     * @param  Input  $input
     * @return array{entries: list<ChangeRow>, widened: array<string, list<ChangeRow>>, picks: array<string, list<string>>, diff: array<string, array{turns_on: int, turns_off: int}>, needs: list<array{feature: string, workspaces: int}>, cut: list<string>, until: int}
     */
    private function plan(string $feature, array $input): array
    {
        $now = Registry::now();
        $entries = $this->entries($input, $now);
        $until = max([$now, ...array_column($entries, 'at')]);

        $raw = Registry::raw();
        $base = $raw;
        $this->onlyGrows($base, $feature, $entries);
        $raw['rules'][$feature] ??= self::defaultRow();
        $meta = $this->meta($input);
        if (array_key_exists('seller_view', $meta) && $meta['seller_view'] !== null) {
            $raw['rules'][$feature]['seller_view'] = $meta['seller_view'];
        }
        if (array_key_exists('stage', $meta)) {
            $raw['rules'][$feature]['stage'] = $meta['stage'];
        }
        if (array_key_exists('expected_at', $meta)) {
            $raw['rules'][$feature]['expected_at'] = Registry::ts($meta['expected_at']);
        }
        foreach ($entries as $entry) {
            $raw['changes'][$feature][] = $entry;
        }
        $raw['changes'][$feature] = self::sorted($raw['changes'][$feature] ?? []);

        $states = $this->population->load();
        $features = Features::known();
        $before = FeaturePopulation::decide($states, Registry::rulesFrom($base, $until), $until, $features);

        // the needs that keep it off: widen them (in the "after" picture) when asked, until nothing blocks
        $widened = [];
        $picks = [];
        $needs = [];
        $after = $before;
        for ($round = 0; $round <= count(Dependencies::allNeeds($feature)); $round++) {
            $after = FeaturePopulation::decide($states, Registry::rulesFrom($raw, $until), $until, $features);
            $needs = self::blocked($after, $feature);
            if ($needs === [] || ! ($input['with_needs'] ?? false)) {
                break;
            }
            $rules = Registry::rulesFrom($raw, $until);
            $target = $rules[$feature];
            foreach (array_column($needs, 'feature') as $need) {
                if (isset($rules[$need]) && $rules[$need]->stoppedForEveryone()) {
                    continue; // nothing widens an emergency off
                }
                if (! isset($widened[$need])) {
                    $entry = self::widen($rules[$need] ?? null, $target, $entries[0]['at'] ?? $now, $now);
                    $widened[$need][] = $entry;
                    $raw['rules'][$need] ??= self::defaultRow();
                    $raw['changes'][$need] = self::sorted([...($raw['changes'][$need] ?? []), $entry]);
                }
                // who the wider rule doesn't reach, picked by name: those the feature is picked for, and those who had the
                // need another way (a pilot listed in the config): a need is never taken from anyone
                $trial = FeaturePopulation::decide($states, Registry::rulesFrom($raw, $until), $until, $features);
                foreach ($trial as $workspaceId => $decisions) {
                    $lost = $before[$workspaceId][$need]->on && ! $decisions[$need]->on && $decisions[$need]->rule !== Decision::NEEDS;
                    if ($lost || self::blocker($decisions, $feature) === $need) {
                        $picks[$need][] = (string) $workspaceId;
                        $state = $states[$workspaceId];
                        $state['picks'][$need] = $now;
                        $states[$workspaceId] = $state;
                    }
                }
            }
        }

        // steps can take the feature from someone on the way (by plan → everyone at 10%): counted as turned off too
        $diff = FeaturePopulation::diff($before, $after);
        $off = [];
        foreach (array_unique(array_column($entries, 'at')) as $at) {
            $was = FeaturePopulation::decide($states, Registry::rulesFrom($base, $at), $at, [$feature]);
            $is = FeaturePopulation::decide($states, Registry::rulesFrom($raw, $at), $at, [$feature]);
            foreach ($is as $workspaceId => $decisions) {
                if ($was[$workspaceId][$feature]->on && ! $decisions[$feature]->on) {
                    $off[$workspaceId] = true;
                }
            }
        }
        if (count($off) > ($diff[$feature]['turns_off'] ?? 0)) {
            $diff[$feature] = ['turns_on' => $diff[$feature]['turns_on'] ?? 0, 'turns_off' => count($off)];
            ksort($diff);
        }

        return ['entries' => $entries, 'widened' => $widened, 'picks' => $picks, 'diff' => $diff, 'needs' => $needs,
            'cut' => self::cut($before, $after, $feature, Registry::rulesFrom($raw, $until)[$feature]), 'until' => $until];
    }

    /**
     * A percent is only lowered now (a roll back, or a change made now that the preview counts), never at a later date.
     *
     * @param  Raw  $base
     * @param  list<ChangeRow>  $entries
     */
    private function onlyGrows(array $base, string $feature, array $entries): void
    {
        $first = $entries[0] ?? null;
        if ($first === null || ! $first['scheduled'] || $first['percent'] === null || ! isset($base['rules'][$feature])) {
            return;
        }
        $rule = Registry::rulesFrom($base, $first['at'])[$feature];
        if (in_array($rule->state, [Rule::STATE_PLANS, Rule::STATE_EVERYONE], true) && $first['percent'] < $rule->percent
            && ($first['state'] ?? $rule->state) === $rule->state && ($first['plans'] ?? $rule->plans) == $rule->plans) {
            throw Problem::unprocessable('steps-out-of-order', 'A step at a later date can only raise the percent. Roll back to lower it now.');
        }
    }

    /**
     * The workspaces whose plan is taken out of a feature that stays sold by plan.
     *
     * @param  array<string, array<string, Decision>>  $before
     * @param  array<string, array<string, Decision>>  $after
     * @return list<string>
     */
    private static function cut(array $before, array $after, string $feature, Rule $rule): array
    {
        if ($rule->state !== Rule::STATE_PLANS) {
            return [];
        }
        $cut = [];
        foreach ($after as $workspaceId => $decisions) {
            if ($before[$workspaceId][$feature]->rule === Decision::PLAN && $decisions[$feature]->rule === Decision::NOT_IN_PLAN) {
                $cut[] = (string) $workspaceId;
            }
        }

        return $cut;
    }

    /**
     * @param  Input  $input
     * @return list<ChangeRow>
     */
    private function entries(array $input, int $now): array
    {
        $known = $this->plans->keys();
        foreach ($input['plans'] ?? [] as $plan) {
            if (! in_array($plan, $known, true)) {
                throw Problem::unprocessable('unknown-plan', "Unknown plan {$plan}.");
            }
        }
        $who = array_filter([
            'state' => $input['state'] ?? null,
            'plans' => isset($input['plans']) ? array_values(array_unique($input['plans'])) : null,
        ], static fn ($v): bool => $v !== null);

        $steps = $input['steps'] ?? null;
        if ($steps !== null && $steps !== []) {
            $entries = [];
            $last = null;
            foreach (array_values($steps) as $i => $step) {
                $at = self::at($step['at'] ?? null, $now);
                if ($last !== null && ($step['percent'] <= $last['percent'] || $at < $last['at'])) {
                    throw Problem::unprocessable('steps-out-of-order', 'Each step needs a higher percent and a later time than the one before.');
                }
                $entries[] = $last = ['id' => (string) Str::uuid7(), 'at' => $at, 'scheduled' => $at > $now,
                    'state' => $i === 0 ? ($who['state'] ?? null) : null, 'plans' => $i === 0 ? ($who['plans'] ?? null) : null, 'percent' => (int) $step['percent']];
            }

            return $entries;
        }
        if ($who === [] && ! isset($input['percent'])) {
            return [];
        }
        $at = self::at($input['at'] ?? null, $now);

        return [['id' => (string) Str::uuid7(), 'at' => $at, 'scheduled' => $at > $now, 'state' => $who['state'] ?? null, 'plans' => $who['plans'] ?? null,
            'percent' => isset($input['percent']) ? (int) $input['percent'] : null]];
    }

    /**
     * A need, widened so it is on wherever the feature that needs it is: a need that is off, picked, or follows a config
     * takes the feature's state (whoever had it is picked: plan()); otherwise the wider of the two. Plans are joined, the
     * percent is the higher.
     *
     * @return ChangeRow
     */
    private static function widen(?Rule $need, Rule $target, int $at, int $now): array
    {
        $needState = $need->state ?? Rule::STATE_DEFAULT;
        $replace = in_array($needState, [Rule::STATE_DEFAULT, Rule::STATE_OFF, Rule::STATE_PICKED], true); // no percent of its own yet
        $state = $replace || Rule::WIDTH[$target->state] > Rule::WIDTH[$needState] ? $target->state : $needState;

        return [
            'id' => (string) Str::uuid7(), 'at' => $at, 'scheduled' => $at > $now, 'state' => $state,
            'plans' => array_values(array_unique([...($replace ? [] : ($need->plans ?? [])), ...$target->plans])),
            'percent' => $replace ? $target->percent : max($need->percent ?? 100, $target->percent),
        ];
    }

    /**
     * @param  array<string, array<string, Decision>>  $after
     * @return list<array{feature: string, workspaces: int}>
     */
    private static function blocked(array $after, string $feature): array
    {
        $counts = [];
        foreach ($after as $decisions) {
            $need = self::blocker($decisions, $feature);
            if ($need !== null) {
                $counts[$need] = ($counts[$need] ?? 0) + 1;
            }
        }
        ksort($counts);

        return array_map(static fn (string $f, int $n): array => ['feature' => $f, 'workspaces' => $n], array_keys($counts), array_values($counts));
    }

    /**
     * The need that keeps the feature off for one workspace: the nearest one that is off by its own rule (a need may be
     * off for its own need). Null when nothing does, or when staff turned that need off for this workspace on purpose.
     *
     * @param  array<string, Decision>  $decisions
     */
    private static function blocker(array $decisions, string $feature): ?string
    {
        $need = $feature;
        while (isset($decisions[$need]) && $decisions[$need]->rule === Decision::NEEDS && $decisions[$need]->detail !== null) {
            $need = $decisions[$need]->detail;
        }

        return $need === $feature || (isset($decisions[$need]) && $decisions[$need]->rule === Decision::OVERRIDE) ? null : $need;
    }

    /**
     * @param  list<ChangeRow>  $changes
     * @return list<ChangeRow>
     */
    private static function sorted(array $changes): array
    {
        usort($changes, static fn (array $a, array $b): int => $a['at'] <=> $b['at']);

        return $changes;
    }

    private static function at(?string $at, int $now): int
    {
        if ($at === null) {
            return $now;
        }
        $ts = CarbonImmutable::parse($at)->getTimestamp();
        if ($ts < $now - 60) {
            throw Problem::unprocessable('date-in-past', 'A change can be now or later, not in the past.');
        }

        return max($ts, $now);
    }

    /** @return array{stage: string|null, seller_view: string, expected_at: int|null, paused_at: int|null, emergency_at: int|null} */
    private static function defaultRow(): array
    {
        return ['stage' => null, 'seller_view' => 'hidden', 'expected_at' => null, 'paused_at' => null, 'emergency_at' => null];
    }

    /**
     * @param  Input  $input
     * @return array<string, string|null>
     */
    private function meta(array $input): array
    {
        $meta = [];
        foreach (['stage', 'seller_view', 'expected_at'] as $key) {
            if (array_key_exists($key, $input) && ($key !== 'seller_view' || $input[$key] !== null)) {
                $meta[$key] = $key === 'expected_at' && $input[$key] !== null ? CarbonImmutable::parse($input[$key])->toIso8601ZuluString() : $input[$key];
            }
        }

        return $meta;
    }

    private function ensureRule(string $feature): void
    {
        Catalog::table('platform_feature_rules')->insertOrIgnore(['feature' => $feature, 'updated_by' => $this->staff->userId()]);
    }

    /** @param  ChangeRow  $entry */
    private function insertChange(string $feature, array $entry, string $reason): void
    {
        Catalog::table('platform_feature_changes')->insert([
            'id' => $entry['id'], 'feature' => $feature, 'at' => CarbonImmutable::createFromTimestamp($entry['at']), 'scheduled' => $entry['scheduled'],
            'state' => $entry['state'], 'plans' => $entry['plans'] !== null ? json_encode($entry['plans']) : null, 'percent' => $entry['percent'],
            'reason' => mb_substr($reason, 0, 500), 'created_by' => $this->staff->userId(),
            // a change made now has nothing left for the scheduler to announce
            'noted_at' => $entry['scheduled'] ? null : now(),
        ]);
    }

    /** A change still to come (or waiting for a resume), locked; 404 when it isn't this feature's, 409 when it already applied. */
    private function pendingChange(string $feature, string $changeId): CarbonImmutable
    {
        $row = Str::isUuid($changeId)
            ? Catalog::table('platform_feature_changes')->where('id', $changeId)->where('feature', $feature)->where('status', 'active')->lockForUpdate()->first(['at'])
            : null;
        if ($row === null) {
            throw Problem::notFound('unknown-change', 'No such change for this feature.');
        }
        $at = CarbonImmutable::parse((string) $row->at);
        $raw = Registry::raw();
        $holds = array_filter([$raw['rules'][$feature]['paused_at'] ?? null, $raw['releases_paused_at']], static fn (?int $t): bool => $t !== null);
        $scheduled = (bool) Catalog::table('platform_feature_changes')->where('id', $changeId)->value('scheduled');
        $pending = $at->getTimestamp() > Registry::now() || ($scheduled && $holds !== [] && $at->getTimestamp() > min($holds));
        if (! $pending) {
            throw Problem::conflict('change-applied', 'This change has already happened: make a new change instead.');
        }

        return $at;
    }

    /**
     * Moves the features' changes made ahead of time that come after $since later by the time since then.
     *
     * @param  list<string>  $features
     */
    private function shift(array $features, CarbonImmutable $since): int
    {
        if ($features === []) {
            return 0;
        }
        $seconds = max(0, CarbonImmutable::now()->getTimestamp() - $since->getTimestamp());

        $marks = implode(', ', array_fill(0, count($features), '?'));

        return Catalog::connection()->update(
            "update platform_feature_changes set at = at + make_interval(secs => ?), noted_at = null, updated_at = now()
             where feature in ({$marks}) and status = 'active' and scheduled and at > ?",
            [$seconds, ...$features, $since],
        );
    }

    /** @return array{state: string, plans: list<string>, percent: int, stage: string|null, seller_view: string} */
    public static function summary(Rule $rule): array
    {
        return ['state' => $rule->state, 'plans' => $rule->plans, 'percent' => $rule->percent, 'stage' => $rule->stage, 'seller_view' => $rule->sellerView];
    }

    /** @param  array<string, mixed>  $data */
    private function record(string $action, ?string $feature, string $reason, array $data = [], ?string $workspaceId = null): void
    {
        $this->audit->record($action, (string) $this->staff->email(), $feature !== null ? ['feature', $feature] : ['features', 'releases'], $workspaceId, null, $reason, $data);
    }
}
