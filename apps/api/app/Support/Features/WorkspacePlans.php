<?php

declare(strict_types=1);

namespace App\Support\Features;

/**
 * The plan a workspace is on, for features sold by plan (implemented by the Billing module; bound to NoPlans when it
 * isn't there). `plan` is the plan's key, or `trial` while the workspace is in its trial; a workspace without a running
 * subscription (none yet, cancelled or expired) has no plan. `until`: when that answer stops being true without any
 * write (the trial's end), evaluated when read. `period_end`: the end of the current term (HQ's "keep until renewal").
 */
interface WorkspacePlans
{
    public const string TRIAL = 'trial';

    /** @return array{plan: string, until: string|null, period_end: string|null}|null */
    public function of(string $workspaceId): ?array;

    /**
     * Every workspace with a running subscription, on every shard (Trik HQ's counts and previews).
     *
     * @return array<string, array{plan: string, until: string|null, period_end: string|null}>
     */
    public function all(): array;

    /** @return list<string> the plans, cheapest first, `trial` first of all */
    public function keys(): array;

    /** @return list<string> the plans a seller can move to (not hidden, no trial), cheapest first */
    public function offered(): array;

    /** @return array<string, array{ar: string, en: string}> the plans' names as sellers read them, by key */
    public function names(): array;
}
