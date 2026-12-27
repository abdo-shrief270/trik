<?php

declare(strict_types=1);

namespace Modules\Confirmation\Application;

use App\Support\Features\Features;
use App\Support\Tenancy\TenantContext;
use Closure;
use Modules\Commerce\Application\ConnectedStores;
use Modules\Confirmation\Domain\SetupStep;
use Modules\Confirmation\Infrastructure\Models\ConfirmationSettings;
use Modules\Orders\Application\OrderMilestones;
use Modules\WhatsApp\Application\ConfirmationTemplate;
use Modules\WhatsApp\Application\NumberDirectory;
use Modules\Workspaces\Application\TeamStanding;
use Modules\Workspaces\Application\WorkspaceLocale;

/**
 * What the active workspace still has to do before it confirms orders, and where each step stands: the one source of the
 * seller's home page (`forMember`) and of Trik HQ's "Start a shop" (`forStaff`). Everything is read from what the shop really
 * has; nothing is ticked by hand.
 *
 * States: `done`, `todo`, `pending` (waiting for WhatsApp's review, or for people who were invited), `off` (its feature is off
 * here), `unknown` (WhatsApp didn't answer, or for staff wasn't asked: `not_asked`), and for a member `no_access` (their role may not see it) and `needs_email` (the API
 * answers only people whose email is confirmed).
 *
 * @phpstan-type Step array{id: string, optional: bool, state: string, waits_for: string|null, at: string|null, phone: string|null, platforms: list<string>, count: int|null, more: bool, last_at: string|null, note: string|null}
 */
final class SetupSteps
{
    public function __construct(
        private readonly TenantContext $tenant,
        private readonly NumberDirectory $numbers,
        private readonly ConfirmationTemplate $template,
        private readonly ConnectedStores $stores,
        private readonly OrderMilestones $orders,
        private readonly TeamStanding $team,
        private readonly WorkspaceLocale $locale,
    ) {}

    /**
     * For a member: only what their role may see, and nothing beyond each step's state.
     *
     * @param  Closure(string): bool  $can  whether they have a permission
     * @return list<array{id: string, optional: bool, state: string}>
     */
    public function forMember(SetupPerson $person, Closure $can): array
    {
        $closed = [];
        foreach (SetupStep::cases() as $step) {
            $permission = $step->permission();
            $closed[$step->value] = match (true) {
                $permission === null => null,
                ! $can($permission) => 'no_access',
                // the list of members is the one of these reads that needs no confirmed email
                $person->emailVerifiedAt === null && $step !== SetupStep::Team => 'needs_email',
                default => null,
            };
        }

        return array_map(
            static fn (array $s): array => ['id' => $s['id'], 'optional' => $s['optional'], 'state' => $s['state']],
            $this->read($person, array_filter($closed), false, true),
        );
    }

    /**
     * For Trik HQ: every step with its date, and what is beside it (the shop's own number, its platforms, counts). WhatsApp is
     * asked with the shop's credentials only when `$askWhatsApp` says so: looking at a shop never does.
     *
     * @return list<Step>
     */
    public function forStaff(SetupPerson $owner, bool $askWhatsApp = false): array
    {
        return $this->read($owner, [], true, $askWhatsApp);
    }

    /**
     * @param  array<string, string>  $closed  steps this person is not told about, with the state that says why
     * @return list<Step>
     */
    private function read(SetupPerson $person, array $closed, bool $facts, bool $askWhatsApp): array
    {
        $workspaceId = $this->tenant->require();
        $orders = $facts && Features::enabled('orders', $workspaceId) ? $this->orders->counts() : null;
        $steps = [];
        $whatsapp = 'todo';
        foreach (SetupStep::cases() as $step) {
            $id = $step->value;
            $feature = $step->feature();
            $found = match (true) {
                $feature !== null && ! Features::enabled($feature, $workspaceId) => ['state' => 'off'],
                isset($closed[$id]) => ['state' => $closed[$id]],
                default => match ($step) {
                    SetupStep::Email => ['state' => $person->emailVerifiedAt !== null ? 'done' : 'todo', 'at' => $person->emailVerifiedAt],
                    SetupStep::WhatsApp => $this->whatsapp(),
                    SetupStep::Template => $this->template($whatsapp, $askWhatsApp),
                    SetupStep::Store => $this->store($workspaceId, $orders),
                    SetupStep::Confirmation => $this->confirmation(),
                    SetupStep::FirstOrder => $this->firstOrder($orders),
                    SetupStep::Team => $this->team($workspaceId),
                    SetupStep::TwoFactor => ['state' => $person->twoFactorAt !== null ? 'done' : 'todo', 'at' => $person->twoFactorAt],
                },
            };
            $whatsapp = $step === SetupStep::WhatsApp ? $found['state'] : $whatsapp;
            $steps[$id] = ['id' => $id, 'optional' => $step->optional(), 'waits_for' => null, 'at' => null, 'phone' => null, 'platforms' => [], 'count' => null, 'more' => false, 'last_at' => null, 'note' => null, ...$found];
        }
        foreach ($steps as $id => $step) {
            $steps[$id]['waits_for'] = $step['state'] === 'off' ? 'features' : ($step['state'] === 'todo' ? $this->waitsFor($id, $steps, $workspaceId) : null);
        }

        return array_values($steps);
    }

    /**
     * The step (or `features`) that comes before one nobody can do yet.
     *
     * @param  array<string, Step>  $steps
     */
    private function waitsFor(string $id, array $steps, string $workspaceId): ?string
    {
        $before = match ($id) {
            'template' => 'whatsapp',
            'confirmation' => 'template',
            'first_order' => 'confirmation',
            default => null,
        };
        if ($id === 'whatsapp') {
            // the two ways a shop connects a number that also receives
            return Features::enabled('own_meta_app', $workspaceId) || Features::enabled('whatsapp_onboarding', $workspaceId) ? null : 'features';
        }

        return $before !== null && $steps[$before]['state'] !== 'done' ? $before : null;
    }

    /** @return array{state: string, at?: string|null, phone?: string|null, note?: string|null} */
    private function whatsapp(): array
    {
        $number = $this->numbers->first();

        return $number === null ? ['state' => 'todo'] : [
            'state' => 'done', 'at' => $number['connected_at'], 'phone' => $number['phone'], 'note' => $number['test'] ? 'test_number' : null,
        ];
    }

    /** @return array{state: string, at?: string|null, note?: string|null} */
    private function template(string $whatsapp, bool $ask): array
    {
        if ($whatsapp !== 'done') {
            return ['state' => $whatsapp]; // no number yet, so no template; or a number this person may not see
        }
        $template = $this->template->standing(ConfirmationSettings::current()->template_name, $ask);

        return [
            'state' => match ($template['status']) {
                'approved' => 'done', 'in_review' => 'pending', 'unknown' => 'unknown', default => 'todo',
            },
            'at' => $template['at'],
            'note' => match (true) {
                $template['status'] === 'rejected' => 'rejected',
                $template['status'] === 'unknown' && ! $ask => 'not_asked',
                default => null,
            },
        ];
    }

    /**
     * @param  array{confirmed: int, confirmed_more: bool, first_confirmed_at: string|null, from_stores: int, from_stores_more: bool, last_from_store_at: string|null}|null  $orders  for staff only
     * @return array{state: string, at?: string|null, platforms?: list<string>, count?: int|null, more?: bool, last_at?: string|null, note?: string|null}
     */
    private function store(string $workspaceId, ?array $orders): array
    {
        $stores = $this->stores->standing();
        if ($stores['platforms'] === []) {
            // "I don't have a store" finishes the step; a store connected later finishes it by itself
            return $this->locale->withoutStore($workspaceId) ? ['state' => 'done', 'note' => 'without_store'] : ['state' => 'todo'];
        }

        return ['state' => 'done', 'at' => $stores['since'], 'platforms' => $stores['platforms'], 'count' => $orders['from_stores'] ?? null, 'more' => $orders['from_stores_more'] ?? false, 'last_at' => $orders['last_from_store_at'] ?? null];
    }

    /** @return array{state: string, at?: string|null} */
    private function confirmation(): array
    {
        $settings = ConfirmationSettings::current();

        return ['state' => $settings->enabled ? 'done' : 'todo', 'at' => $settings->enabled ? $settings->enabled_at?->toIso8601String() : null];
    }

    /**
     * @param  array{confirmed: int, confirmed_more: bool, first_confirmed_at: string|null, from_stores: int, from_stores_more: bool, last_from_store_at: string|null}|null  $orders  for staff only
     * @return array{state: string, at?: string|null, count?: int|null, more?: bool}
     */
    private function firstOrder(?array $orders): array
    {
        if ($orders === null) {
            return ['state' => $this->orders->hasConfirmed() ? 'done' : 'todo'];
        }

        return ['state' => $orders['confirmed'] > 0 ? 'done' : 'todo', 'at' => $orders['first_confirmed_at'], 'count' => $orders['confirmed'], 'more' => $orders['confirmed_more']];
    }

    /** @return array{state: string, at: string|null, count: int} */
    private function team(string $workspaceId): array
    {
        $team = $this->team->of($workspaceId);
        $joined = $team['members'] > 1;
        $waiting = ! $joined && $team['invitations'] > 0;

        return ['state' => $joined ? 'done' : ($waiting ? 'pending' : 'todo'), 'at' => $waiting ? $team['invited_at'] : null, 'count' => $waiting ? $team['invitations'] : $team['members']];
    }
}
