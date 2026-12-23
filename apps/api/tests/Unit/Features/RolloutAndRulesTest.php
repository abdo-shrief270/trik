<?php

declare(strict_types=1);

use App\Support\Features\Dependencies;
use App\Support\Features\Rollout;
use App\Support\Features\Rule;

/** Feature flags v2: percent steps, folding a feature's changes at a moment, and the declared needs (no framework). */
function uuidFor(int $i): string
{
    $h = md5("ws-{$i}");

    return substr($h, 0, 8).'-'.substr($h, 8, 4).'-4'.substr($h, 13, 3).'-a'.substr($h, 17, 3).'-'.substr($h, 20, 12);
}

/** @return array{stage: string|null, seller_view: string, expected_at: int|null, paused_at: int|null, emergency_at: int|null} */
function ruleRow(?int $pausedAt = null): array
{
    return ['stage' => 'beta', 'seller_view' => 'locked', 'expected_at' => null, 'paused_at' => $pausedAt, 'emergency_at' => null];
}

/** @return array{id: string, at: int, scheduled: bool, state: string|null, plans: list<string>|null, percent: int|null} */
function change(int $at, ?string $state = null, ?int $percent = null, bool $scheduled = true, ?array $plans = null): array
{
    return ['id' => "c{$at}", 'at' => $at, 'scheduled' => $scheduled, 'state' => $state, 'plans' => $plans, 'percent' => $percent];
}

it('places a workspace in the same spot every time, and raising the percent never turns anyone off', function (): void {
    $workspaces = array_map(uuidFor(...), range(1, 2000));
    expect(Rollout::place('deposits', $workspaces[0]))->toBe(Rollout::place('deposits', strtoupper($workspaces[0])));

    $previous = [];
    foreach ([0, 5, 25, 50, 99, 100] as $percent) {
        $in = array_values(array_filter($workspaces, fn (string $ws): bool => Rollout::in('deposits', $ws, $percent)));
        expect(array_diff($previous, $in))->toBe([]); // nobody who had it loses it
        $previous = $in;
        if ($percent > 0 && $percent < 100) {
            // roughly the share asked for (2,000 workspaces: within 4 points)
            expect(abs(count($in) / 20 - $percent))->toBeLessThan(4);
        }
    }
    expect($previous)->toHaveCount(2000);
});

it('orders the workspaces differently for each feature', function (): void {
    $workspaces = array_map(uuidFor(...), range(1, 200));
    $a = array_filter($workspaces, fn (string $ws): bool => Rollout::in('deposits', $ws, 10));
    $b = array_filter($workspaces, fn (string $ws): bool => Rollout::in('automations', $ws, 10));

    expect($a)->not->toBe($b);
});

it('applies a change at its exact second, not a second before', function (): void {
    $t = 1_800_000_000;
    $changes = [change($t - 100, 'plans', 5, false, ['growth']), change($t, null, 25)];

    expect(Rule::fold('deposits', ruleRow(), $changes, null, $t - 1)->percent)->toBe(5)
        ->and(Rule::fold('deposits', ruleRow(), $changes, null, $t)->percent)->toBe(25)
        ->and(Rule::fold('deposits', ruleRow(), $changes, null, $t)->plans)->toBe(['growth'])
        ->and(Rule::fold('deposits', ruleRow(), $changes, null, $t - 1)->next)->toBe(['id' => "c{$t}", 'at' => $t, 'held' => false])
        ->and(Rule::fold('deposits', ruleRow(), [], null, $t)->state)->toBe(Rule::STATE_DEFAULT);
});

it('holds changes made ahead of time while paused, but never a change made now', function (): void {
    $t = 1_800_000_000;
    $changes = [change($t, 'everyone', 10, false), change($t + 60, null, 50), change($t + 120, null, 30, false)];

    // the feature paused at t+30: the scheduled 50% waits, the rollback to 30% made "now" at t+120 applies
    $paused = Rule::fold('deposits', ruleRow($t + 30), $changes, null, $t + 200);
    expect($paused->percent)->toBe(30)->and($paused->next)->toBe(['id' => 'c'.($t + 60), 'at' => $t + 60, 'held' => true]);

    // "pause all releases" holds them the same way
    expect(Rule::fold('deposits', ruleRow(), [change($t, 'everyone', 10, false), change($t + 60, null, 50)], $t + 30, $t + 200)->percent)->toBe(10)
        ->and(Rule::fold('deposits', ruleRow(), [change($t, 'everyone', 10, false), change($t + 60, null, 50)], null, $t + 200)->percent)->toBe(50);
});

it('declares needs without cycles, all of them known features', function (): void {
    Dependencies::assertAcyclic();
    expect(Dependencies::allNeeds('deposit_links'))->toBe(['deposits', 'risk_actions', 'risk'])
        ->and(Dependencies::neededBy('risk'))->toBe(['risk_actions']);

    $config = (require dirname(__DIR__, 3).'/config/trik.php')['features'];
    foreach (Dependencies::NEEDS as $feature => $needs) {
        expect(array_key_exists($feature, $config))->toBeTrue();
        foreach ($needs as $need) {
            expect(array_key_exists($need, $config))->toBeTrue();
        }
    }
});
