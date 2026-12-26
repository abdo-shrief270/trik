<?php

declare(strict_types=1);

namespace Modules\Platform\Application;

use App\Support\Features\Decision;
use App\Support\Features\Dependencies;
use App\Support\Features\Features;
use App\Support\Features\Registry;
use App\Support\Features\Rule;
use App\Support\Sharding\Catalog;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Carbon;
use Modules\Confirmation\Application\SetupPerson;
use Modules\Confirmation\Application\SetupSteps;
use Modules\Platform\Domain\StarterSet;
use Throwable;

/**
 * "Start a shop" in Trik HQ: everything a new shop needs turned on in one request, what the shop still has to do (the same
 * steps its home page shows, SetupSteps) and what this server can't do yet (ServerConnections).
 *
 * Turning the set on writes an override "on" for each feature the shop doesn't have, the way the workspace's Features tab does
 * (WorkspaceFeatures: the same reason, the same audit entry, one per feature). Who wins stays as docs/runbooks/feature-rollout.md
 * says:
 *  - what is on already is left as it is, whatever turned it on (a plan, everyone, a pick), so its rule keeps deciding;
 *  - `emergency`: stopped for the whole app. The override is kept, so the feature starts here when the stop is lifted;
 *  - `turned_off`: staff turned it off for this shop. One button never undoes that: the Features tab does;
 *  - `not_in_plan`: sold by plan, and this shop's plan doesn't have it. Giving it away is a decision of its own, there too;
 *  - `needs`: a feature it needs stays off for one of these reasons;
 *  - a paused feature is turned on: a pause holds planned changes, and this one is made now. `paused` says so on the screen.
 *
 * Each feature is saved on its own, the needed ones first: when one can't be saved the others stand, and the same request again
 * does only what is left. Doing it twice changes and records nothing more.
 *
 * @phpstan-type Item array{feature: string, group: string, stores: list<string>, on: bool, why: string|null, detail: string|null, reason: string|null, ends_at: string|null, paused: bool, can_turn_on: bool}
 */
final class StartShop
{
    public function __construct(
        private readonly WorkspaceFeatures $features,
        private readonly SetupSteps $steps,
        private readonly ServerConnections $connections,
        private readonly TenantContext $tenant,
    ) {}

    /**
     * @param  bool  $askWhatsApp  somebody pressed for it: whether the confirmation message is approved, asked with the shop's credentials
     * @return array<string, mixed>
     */
    public function show(string $workspaceId, bool $askWhatsApp = false): array
    {
        return $this->present($workspaceId, $this->items($workspaceId), askWhatsApp: $askWhatsApp);
    }

    /**
     * Turns on what the shop doesn't have yet of its kind's set.
     *
     * @return array<string, mixed> show(), with `result`
     */
    public function start(string $workspaceId, string $store, string $reason): array
    {
        $before = $this->items($workspaceId);
        $failed = [];
        foreach (StarterSet::of($store) as $feature) {
            if (! $before[$feature]['can_turn_on']) {
                continue;
            }
            $need = array_values(array_intersect(Dependencies::needs($feature), array_keys($failed)))[0] ?? null;
            if ($need !== null) {
                $failed[$feature] = ['needs', $need];

                continue;
            }
            try {
                $this->features->turnOn($workspaceId, $feature, $reason, ['set' => $store]);
            } catch (Throwable $e) {
                report($e);
                $failed[$feature] = ['not_saved', null];
            }
        }

        $after = $this->items($workspaceId);
        foreach ($failed as $feature => [$why, $detail]) {
            if (! $after[$feature]['on']) {
                $after[$feature] = [...$after[$feature], 'why' => $why, 'detail' => $detail];
            }
        }
        $set = StarterSet::of($store);

        return [...$this->present($workspaceId, $after, $store), 'result' => [
            'turned_on' => array_values(array_filter($set, static fn (string $f): bool => $after[$f]['on'] && ! $before[$f]['on'])),
            'not_on' => array_values(array_filter($set, static fn (string $f): bool => ! $after[$f]['on'])),
        ]];
    }

    /**
     * @param  array<string, Item>  $items
     * @return array<string, mixed>
     */
    private function present(string $workspaceId, array $items, ?string $store = null, bool $askWhatsApp = false): array
    {
        $steps = $this->tenant->run($workspaceId, fn (): array => $this->steps->forStaff($this->owner($workspaceId), $askWhatsApp));

        return [
            'store' => $store ?? self::storeOf($items, $steps),
            'features' => array_values($items),
            'steps' => $steps,
            'connections' => $this->connections->list(),
        ];
    }

    /**
     * Where the shop sells, as far as Trik can tell: the store it connected, else what was turned on for it, else what it said.
     *
     * @param  array<string, Item>  $items
     * @param  list<array{id: string, platforms: list<string>, note: string|null, ...}>  $steps
     */
    private static function storeOf(array $items, array $steps): string
    {
        $platforms = [];
        $without = false;
        foreach ($steps as $step) {
            if ($step['id'] === 'store') {
                $platforms = $step['platforms'];
                $without = $step['note'] === 'without_store';
            }
        }
        foreach (['woocommerce', 'custom'] as $kind) {
            if (in_array($kind, $platforms, true)) {
                return $kind;
            }
        }
        if ($platforms !== []) {
            return 'easyorders'; // the store connection alone, as Shopify needs too
        }
        $on = array_filter($items, static fn (array $item): bool => $item['on']);
        $only = static fn (string $kind, string $feature): bool => isset($on[$feature]) && $on[$feature]['reason'] !== null;

        return match (true) {
            $only('woocommerce', 'commerce_woocommerce') => 'woocommerce',
            $only('custom', 'commerce_custom') => 'custom',
            $without, ! isset($on['commerce']) && array_diff(StarterSet::of('none'), array_keys($on)) === [] => 'none',
            default => 'easyorders',
        };
    }

    /** @return array<string, Item> every feature of the set, whatever the shop sells on, the needed ones first */
    private function items(string $workspaceId): array
    {
        $state = Features::state($workspaceId);
        $rules = Registry::rules();
        $decisions = Features::decideAll($workspaceId);
        $reasons = Catalog::table('workspace_features')->where('workspace_id', $workspaceId)->pluck('reason', 'feature')->all();
        $now = Registry::now();

        $items = [];
        $stays = []; // off, and turning the set on doesn't change that
        foreach (StarterSet::all() as $feature => $group) {
            $decision = $decisions[$feature];
            $rule = $rules[$feature] ?? null;
            $override = $state['overrides'][$feature] ?? null;
            if ($override !== null && $override['ends_at'] !== null && $override['ends_at'] <= $now) {
                $override = null;
            }
            $asked = $override !== null && $override['enabled']; // turned on here already: what keeps it off is elsewhere
            $needs = array_values(array_filter(Dependencies::needs($feature), static fn (string $need): bool => isset($stays[$need])));
            $plan = Features::planNow($state['plan'] ?? null, $now);
            [$why, $detail, $can] = match (true) {
                $decision->on => [null, null, false],
                $override !== null && ! $override['enabled'] => [$decision->rule === Decision::EMERGENCY ? 'emergency' : 'turned_off', null, false],
                ! $asked && $rule?->state === Rule::STATE_PLANS && ! array_key_exists($feature, $state['picks']) && ! in_array($plan, $rule->plans, true) => [$decision->rule === Decision::EMERGENCY ? 'emergency' : 'not_in_plan', $plan, false],
                $needs !== [] => [$decision->rule === Decision::EMERGENCY ? 'emergency' : 'needs', $needs[0], false],
                $decision->rule === Decision::EMERGENCY => ['emergency', null, ! $asked],
                $decision->rule === Decision::NEEDS && ! ($items[(string) $decision->detail]['can_turn_on'] ?? false) => ['needs', $decision->detail, ! $asked],
                default => [null, null, ! $asked],
            };
            if (! $decision->on && ! $asked && ! $can) {
                $stays[$feature] = true;
            }
            $items[$feature] = [
                'feature' => $feature,
                'group' => $group,
                'stores' => StarterSet::stores($feature),
                'on' => $decision->on,
                'why' => $why,
                'detail' => $why === 'emergency' ? null : $detail,
                'reason' => $override !== null ? (string) ($reasons[$feature] ?? '') : null,
                'ends_at' => $override !== null && $override['ends_at'] !== null ? Carbon::createFromTimestamp($override['ends_at'], 'UTC')->toIso8601String() : null,
                'paused' => $rule !== null && ($rule->pausedAt !== null || $rule->releasesPaused),
                'can_turn_on' => $can,
            ];
        }

        return $items;
    }

    /** The workspace's first owner: whose email and two-step sign-in the steps are about, as on their own home page. */
    private function owner(string $workspaceId): SetupPerson
    {
        $owner = Catalog::table('workspaces_members as m')->join('users as u', 'u.id', '=', 'm.user_id')
            ->where('m.workspace_id', $workspaceId)->where('m.role', 'owner')->orderBy('m.created_at')
            ->first(['u.email_verified_at', 'u.two_factor_confirmed_at']);
        $date = static fn (mixed $at): ?string => $at === null ? null : Carbon::parse((string) $at, 'UTC')->toIso8601String();

        return new SetupPerson($date($owner?->email_verified_at), $date($owner?->two_factor_confirmed_at));
    }
}
