<?php

declare(strict_types=1);

namespace Modules\Automations\Application;

use App\Support\Features\Features;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Modules\Automations\Application\Jobs\AdvanceRun;
use Modules\Automations\Domain\Condition;
use Modules\Automations\Domain\Definition;
use Modules\Automations\Domain\RunStatus;
use Modules\Automations\Domain\TriggerType;
use Modules\Automations\Infrastructure\Models\Automation;
use Modules\Automations\Infrastructure\Models\AutomationVersion;
use Modules\Automations\Infrastructure\Models\Run;

/**
 * A customer enters an automation (#245, #240): the entry conditions, then the guards, then one run.
 *
 * Guards, in this order, under a per-customer lock (two triggers at once can't both pass a limit):
 *  - the customer exists and isn't blocked (#72);
 *  - `once_per_contact`: never a second run of this automation for them;
 *  - `cooldown_minutes`: no new run within that time of the last one;
 *  - at most `automations.max_runs_per_contact_per_day` runs for them in 24 hours, across automations (storm guard);
 *  - at most one live run per automation and customer, and one run per trigger key (an order event, a message): the
 *    insert does nothing on either unique index, so a redelivered event starts nothing.
 * The run's first step is queued after commit.
 */
final class Enrollment
{
    public function __construct(private readonly TenantContext $tenant) {}

    /**
     * @param  array<string, mixed>  $context  what started it (order_id, cart_id, message_id, keyword, number_id, campaign_id)
     * @return string `started`, or why not
     */
    public function enter(string $automationId, string $contactId, TriggerType $trigger, string $triggerKey, array $context): string
    {
        $workspaceId = $this->tenant->require();
        $checked = $this->check($workspaceId, $automationId, $contactId, $trigger, $context);
        if (is_string($checked)) {
            return $checked;
        }
        [$automation, $version, $definition] = $checked;

        return DB::transaction(function () use ($automation, $version, $definition, $contactId, $trigger, $triggerKey, $context, $workspaceId): string {
            DB::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', ['automations:contact:'.$contactId]);
            $guard = $this->guard($workspaceId, $automation, $definition, $contactId);
            if ($guard !== null) {
                return $guard;
            }
            $id = (string) Str::uuid7();
            $inserted = DB::table('automations_runs')->insertOrIgnore([
                'id' => $id, 'workspace_id' => $workspaceId, 'automation_id' => $automation->id, 'version_id' => $version->id,
                'contact_id' => $contactId, 'trigger_type' => $trigger->value, 'trigger_key' => mb_substr($triggerKey, 0, 200),
                'status' => RunStatus::Running->value, 'current_step' => $definition->firstStepId(),
                'context' => json_encode($context, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 'created_at' => now(), 'updated_at' => now(),
            ]);
            if ($inserted === 0) {
                return 'duplicate'; // the same event again, or a run of this automation still live for them
            }
            AdvanceRun::dispatch($id)->afterCommit();

            return 'started';
        });
    }

    /**
     * Would this customer's entry start a run now (the same checks as enter(), read without the lock, nothing written)?
     * A keyword rule that wouldn't (blocked, once per customer, cooldown, the daily limit, its conditions, a live run
     * of it) doesn't hold back Team's welcome message (KeywordAnswers).
     *
     * @param  array<string, mixed>  $context
     */
    public function wouldStart(string $automationId, string $contactId, TriggerType $trigger, array $context = []): bool
    {
        $workspaceId = $this->tenant->require();
        $checked = $this->check($workspaceId, $automationId, $contactId, $trigger, $context, quiet: true);
        if (is_string($checked)) {
            return false;
        }
        [$automation, , $definition] = $checked;

        return $this->guard($workspaceId, $automation, $definition, $contactId, quiet: true) === null
            && ! Run::query()->where('automation_id', $automation->id)->where('contact_id', $contactId)
                ->whereIn('status', [RunStatus::Running->value, RunStatus::Waiting->value])->exists();
    }

    /** Did this trigger (its key, unique per automation) start a run already? */
    public function startedBy(string $automationId, string $triggerKey): bool
    {
        return Run::query()->where('automation_id', $automationId)->where('trigger_key', mb_substr($triggerKey, 0, 200))->exists();
    }

    /**
     * The checks before the lock: the feature, the published version, its trigger, the customer, the entry conditions.
     *
     * @param  array<string, mixed>  $context
     * @return string|array{0: Automation, 1: AutomationVersion, 2: Definition} why not, or what to start
     */
    private function check(string $workspaceId, string $automationId, string $contactId, TriggerType $trigger, array $context, bool $quiet = false): string|array
    {
        if (! Features::enabled('automations', $workspaceId)) {
            return 'feature-off';
        }
        $automation = Automation::query()->where('status', 'active')->find($automationId);
        $version = $automation?->published_version_id === null ? null : AutomationVersion::query()->find($automation->published_version_id);
        if ($automation === null || $version === null) {
            return 'inactive';
        }
        $definition = Definition::of($version->definition);
        if ($definition->trigger() !== $trigger) {
            return 'trigger-changed';
        }
        $facts = new RunFacts($contactId, $context);
        $contact = $facts->contact();
        if ($contact === null) {
            return 'no-contact';
        }
        if ($contact['blocked']) {
            return $quiet ? 'contact-blocked' : $this->skipped($automationId, 'contact-blocked');
        }
        $conditions = $definition->conditions();
        if ($conditions !== []) {
            $known = $facts->forConditions(Condition::fieldsOf($conditions));
            foreach ($conditions as $c) {
                if (! Condition::holds($c, $known)) {
                    return 'conditions';
                }
            }
        }

        return [$automation, $version, $definition];
    }

    /** The limits (under the per-customer lock in enter()): once per customer, the cooldown, the daily limit. */
    private function guard(string $workspaceId, Automation $automation, Definition $definition, string $contactId, bool $quiet = false): ?string
    {
        $mine = Run::query()->where('automation_id', $automation->id)->where('contact_id', $contactId);
        if ($definition->oncePerContact() && (clone $mine)->exists()) {
            return 'once';
        }
        if ($definition->cooldownMinutes() > 0 && (clone $mine)->where('created_at', '>', now()->subMinutes($definition->cooldownMinutes()))->exists()) {
            return 'cooldown';
        }
        $today = Run::query()->where('workspace_id', $workspaceId)->where('contact_id', $contactId)->where('created_at', '>', now()->subDay())->count();
        if ($today >= max(1, (int) config('automations.max_runs_per_contact_per_day', 10))) {
            return $quiet ? 'daily-limit' : $this->skipped($automation->id, 'daily-limit');
        }

        return null;
    }

    private function skipped(string $automationId, string $reason): string
    {
        Log::info('automations.entry_skipped', ['automation' => $automationId, 'reason' => $reason]);

        return $reason;
    }
}
