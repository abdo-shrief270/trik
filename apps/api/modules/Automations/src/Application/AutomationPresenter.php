<?php

declare(strict_types=1);

namespace Modules\Automations\Application;

use App\Support\Privacy\PersonalDataMask;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Modules\Automations\Domain\NameMask;
use Modules\Automations\Infrastructure\Models\Automation;
use Modules\Automations\Infrastructure\Models\AutomationVersion;
use Modules\Automations\Infrastructure\Models\Run;
use Modules\Automations\Infrastructure\Models\RunStep;
use Modules\Contacts\Application\ContactDirectory;
use Modules\MessageCosts\Application\LocalEstimate;

/**
 * The API's shapes: automations (with their live runs, one query a page), versions, runs (the customer's phone masked
 * without `contacts.pii.view`, #85, and their name without `contacts.contacts.view`) and a run's steps with their estimated cost.
 */
final class AutomationPresenter
{
    public function __construct(private readonly ContactDirectory $contacts) {}

    /** @return array<string, mixed> */
    public function one(Automation $a, bool $withDraft = true): array
    {
        return $this->many([$a], $withDraft)[0];
    }

    /**
     * @param  list<Automation>  $automations
     * @return list<array<string, mixed>>
     */
    public function many(array $automations, bool $withDraft = false): array
    {
        $ids = array_map(fn (Automation $a): string => $a->id, $automations);
        $live = [];
        if ($ids !== []) {
            $rows = DB::table('automations_runs')->whereIn('automation_id', $ids)->whereIn('status', ['running', 'waiting'])
                ->groupBy('automation_id')->select('automation_id', DB::raw('count(*) as n'))->get();
            foreach ($rows as $r) {
                $live[(string) $r->automation_id] = (int) $r->n;
            }
        }

        $published = [];
        $versionIds = array_values(array_filter(array_map(fn (Automation $a): ?string => $a->published_version_id, $automations)));
        if ($versionIds !== []) {
            foreach (AutomationVersion::query()->whereIn('id', $versionIds)->get(['id', 'definition']) as $v) {
                $published[$v->id] = $v->definition;
            }
        }

        return array_map(fn (Automation $a): array => [
            'id' => $a->id,
            'name' => $a->name,
            'description' => $a->description,
            'status' => $a->status,
            'trigger' => $a->trigger_type ?? (is_string($a->draft['trigger']['type'] ?? null) ? $a->draft['trigger']['type'] : null),
            'priority' => $a->priority,
            'published_version' => $a->published_version,
            // the draft differs from what runs (publish to apply it)
            'draft_changed' => $a->published_version_id === null || ($published[$a->published_version_id] ?? null) != $a->draft,
            'recipe_key' => $a->recipe_key,
            'live_runs' => $live[$a->id] ?? 0,
            'last_error' => $a->last_error,
            ...($withDraft ? ['definition' => self::definition($a->draft)] : []),
            'revision' => Automations::revision($a), // send it back as `expected_revision`
            'created_at' => $a->created_at?->toIso8601String(),
            'updated_at' => $a->updated_at?->toIso8601String(),
        ], $automations);
    }

    /**
     * A flow as it was saved, with its empty settings as {}: jsonb gives them back as an empty PHP array.
     *
     * @param  array<string, mixed>  $definition
     * @return array<string, mixed>
     */
    private static function definition(array $definition): array
    {
        return ($definition['settings'] ?? null) === [] ? [...$definition, 'settings' => (object) []] : $definition;
    }

    /** @return array<string, mixed> */
    public function version(AutomationVersion $v, bool $withDefinition = true): array
    {
        return [
            'id' => $v->id,
            'version' => $v->version,
            'trigger' => $v->trigger_type,
            'published_by' => $v->published_by,
            'published_at' => $v->created_at?->toIso8601String(),
            ...($withDefinition ? ['definition' => self::definition($v->definition)] : []),
        ];
    }

    /**
     * @param  list<Run>  $runs
     * @return list<array<string, mixed>>
     */
    public function runs(array $runs): array
    {
        $contacts = $this->contacts->find(array_values(array_unique(array_map(fn (Run $r): string => $r->contact_id, $runs))));
        $names = self::revealsNames();

        return array_map(function (Run $r) use ($contacts, $names): array {
            $c = $contacts[$r->contact_id] ?? null;

            return [
                'id' => $r->id,
                'automation_id' => $r->automation_id,
                'version_id' => $r->version_id,
                'contact' => $c === null ? null : ['id' => $c['id'], 'name' => $names ? $c['name'] : NameMask::mask($c['name']), 'phone' => PersonalDataMask::phone($c['phone'])],
                'trigger' => $r->trigger_type,
                'context' => (object) array_intersect_key($r->context, array_flip(['order_id', 'cart_id', 'keyword', 'campaign_id', 'tag_id', 'conversation_id', 'reply_id'])),
                'status' => $r->status->value,
                'current_step' => $r->current_step,
                'next_at' => $r->next_at?->toIso8601String(),
                'exit_reason' => $r->exit_reason,
                'error' => $r->error,
                'steps_taken' => $r->steps_taken,
                'started_at' => $r->created_at?->toIso8601String(),
                'finished_at' => $r->finished_at?->toIso8601String(),
            ];
        }, $runs);
    }

    /**
     * May the request's user read customers' names (`contacts.contacts.view`)? Without it run history and test runs show
     * them masked (NameMask). Code without a signed-in user (jobs) reads them as they are.
     */
    public static function revealsNames(): bool
    {
        $user = Auth::user();

        return $user === null || Gate::forUser($user)->allows('contacts.contacts.view');
    }

    /**
     * @param  list<RunStep>  $steps
     * @return array{steps: list<array<string, mixed>>, cost_micros: int, cost_egp: array<string, mixed>}
     */
    public function steps(array $steps): array
    {
        $cost = 0;
        $out = [];
        foreach ($steps as $s) {
            $cost += (int) $s->cost_micros;
            $out[] = [
                'step_id' => $s->step_id, 'type' => $s->step_type, 'status' => $s->status, 'code' => $s->code,
                'outcome' => $s->outcome, 'message_id' => $s->message_id, 'cost_micros' => $s->cost_micros,
                'at' => $s->created_at?->toIso8601String(),
            ];
        }

        return ['steps' => $out, 'cost_micros' => $cost, 'cost_egp' => LocalEstimate::egp($cost)];
    }
}
