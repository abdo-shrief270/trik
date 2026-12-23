<?php

declare(strict_types=1);

namespace Modules\Automations\Application;

use App\Support\Authorization\PermissionRegistry;
use App\Support\Authorization\WorkspacePermissions;
use App\Support\Features\Features;
use App\Support\Http\Problem;
use App\Support\Http\SafeUrl;
use App\Support\Http\UnsafeUrl;
use App\Support\Inbox\TeamDirectory;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Automations\Domain\Definition;
use Modules\Automations\Domain\RecipeLibrary;
use Modules\Automations\Domain\StepType;
use Modules\Automations\Infrastructure\Models\Automation;
use Modules\Automations\Infrastructure\Models\AutomationVersion;
use Modules\Contacts\Application\ContactAttributes;
use Modules\Contacts\Application\Segments;
use Modules\Inbox\Application\ConversationTags;
use Modules\WhatsApp\Application\NumberDirectory;
use Modules\Workspaces\Application\AuditLog;

/**
 * Creating, editing and publishing automations (#245, #252): drafts are checked for shape and limits on every save,
 * fully on publish (the graph, the references, the publisher's permissions). Publishing freezes the draft as a new
 * version (the same draft again publishes nothing new); runs keep the version they started on. Every move is audited
 * (`automation.created`, `updated`, `published`, `paused`, `resumed`, `archived`, `restored`).
 *
 * A save, publish or restore may send the revision the person saw (`expected_revision`): when someone changed the draft
 * meanwhile nothing is saved, and the answer is 409 `automation-changed` with the automation as it is now (`current`).
 */
final class Automations
{
    public function __construct(
        private readonly TenantContext $tenant,
        private readonly WorkspacePermissions $permissions,
        private readonly PermissionRegistry $registry,
        private readonly AuditLog $audit,
        private readonly SafeUrl $safe,
    ) {}

    /** @param array{name: string, description?: string|null, priority?: int, definition?: array<string, mixed>} $data */
    public function create(array $data, string $actorId, ?string $recipeKey = null): Automation
    {
        $definition = $data['definition'] ?? ['steps' => []];
        self::assertDraft($definition);

        return DB::transaction(function () use ($data, $definition, $actorId, $recipeKey): Automation {
            $ws = $this->tenant->require();
            DB::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', ['automations:limit:'.$ws]);
            if (Automation::query()->where('status', '<>', 'archived')->count() >= (int) config('automations.max_automations', 200)) {
                throw Problem::conflict('automation-limit', 'This workspace has as many automations as it can. Archive one first.');
            }
            $automation = Automation::query()->create([
                'id' => (string) Str::uuid7(), 'name' => $data['name'], 'description' => $data['description'] ?? null, 'status' => 'draft',
                'priority' => $data['priority'] ?? 100, 'draft' => $definition, 'draft_updated_at' => now(), 'recipe_key' => $recipeKey,
                'created_by' => $actorId, 'updated_by' => $actorId,
            ]);
            $this->audited($ws, 'created', $actorId, $automation, ['recipe' => $recipeKey]);

            return $automation;
        });
    }

    public function installRecipe(string $key, string $language, string $actorId): Automation
    {
        $recipe = RecipeLibrary::install($key, $language);
        if ($recipe === null) {
            throw Problem::notFound('recipe-not-found', 'No such recipe.');
        }

        return $this->create(['name' => $recipe['name'], 'description' => $recipe['description'], 'definition' => $recipe['definition']], $actorId, $key);
    }

    /** @param array{name?: string, description?: string|null, priority?: int, definition?: array<string, mixed>} $data */
    public function update(Automation $automation, array $data, string $actorId, ?string $expected = null): Automation
    {
        if ($automation->status === 'archived') {
            throw Problem::conflict('automation-archived', 'An archived automation can\'t be changed.');
        }
        if (array_key_exists('definition', $data)) {
            self::assertDraft($data['definition']);
        }

        return DB::transaction(function () use ($automation, $data, $actorId, $expected): Automation {
            $automation = $this->locked($automation, $expected);
            $automation->fill(array_filter([
                'name' => $data['name'] ?? null,
                'priority' => $data['priority'] ?? null,
            ], fn (mixed $v): bool => $v !== null));
            if (array_key_exists('description', $data)) {
                $automation->description = $data['description'];
            }
            if (array_key_exists('definition', $data)) {
                $automation->draft = $data['definition'];
                $automation->draft_updated_at = now();
            }
            if (! $automation->isDirty()) {
                return $automation;
            }
            $priorityChanged = $automation->isDirty('priority');
            $automation->updated_by = $actorId;
            $automation->save();
            if ($priorityChanged) {
                AutomationIndex::changed($automation->workspace_id); // the order keyword rules answer in
            }
            $this->audited($automation->workspace_id, 'updated', $actorId, $automation, ['fields' => array_keys($data)]);

            return $automation;
        });
    }

    /**
     * Publishes the draft (or `$definition`) as a new version, or answers the current one when nothing changed.
     *
     * @param  array<string, mixed>|null  $definition
     */
    public function publish(Automation $automation, string $actorId, ?array $definition = null, string $action = 'published', ?string $expected = null): AutomationVersion
    {
        if ($automation->status === 'archived') {
            throw Problem::conflict('automation-archived', 'An archived automation can\'t be published.');
        }
        if ($expected !== null && $expected !== self::revision($automation)) {
            throw self::changed($automation);
        }
        $raw = $definition ?? $automation->draft;
        $errors = Definition::problems($raw);
        if ($errors !== []) {
            throw Problem::unprocessable('definition-invalid', 'The automation isn\'t ready to publish: fix what is listed.', ['errors' => self::prefixed($errors)]);
        }
        $def = Definition::of($raw);
        $access = $this->permissions->access($this->tenant->require(), $actorId);
        $grants = $access === null ? [] : $access->grants;
        $this->assertCeiling($def, $grants);
        $this->assertReferences($def);

        return DB::transaction(function () use ($automation, $raw, $def, $actorId, $grants, $action, $expected): AutomationVersion {
            $locked = $this->locked($automation, $expected);
            $current = $locked->published_version_id === null ? null : AutomationVersion::query()->find($locked->published_version_id);
            if ($current !== null && $current->definition == $raw && $locked->status === 'active') {
                return $current;
            }
            if ($locked->status !== 'active') {
                DB::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', ['automations:limit:'.$locked->workspace_id]);
                if (Automation::query()->where('status', 'active')->count() >= (int) config('automations.max_active', 50)) {
                    throw Problem::conflict('active-limit', 'This workspace has as many active automations as it can. Pause one first.');
                }
            }
            $version = AutomationVersion::query()->create([
                'id' => (string) Str::uuid7(), 'automation_id' => $locked->id,
                'version' => ((int) AutomationVersion::query()->where('automation_id', $locked->id)->max('version')) + 1,
                'trigger_type' => $def->trigger()->value, 'definition' => $raw, 'published_by' => $actorId,
                'publisher_pii' => $this->registry->allows($grants, 'contacts.pii.view'),
            ]);
            $locked->fill([
                'status' => 'active', 'published_version_id' => $version->id, 'published_version' => $version->version,
                'trigger_type' => $version->trigger_type, 'last_error' => null, 'updated_by' => $actorId,
                // a new trigger starts from now: no backlog of carts from before
                'cursor_at' => $current?->trigger_type === $version->trigger_type ? $locked->cursor_at : null,
                'cursor_key' => $current?->trigger_type === $version->trigger_type ? $locked->cursor_key : null,
            ])->save();
            AutomationIndex::changed($locked->workspace_id);
            $this->audited($locked->workspace_id, $action, $actorId, $locked, ['version' => $version->version]);
            $automation->setRawAttributes($locked->getAttributes(), true);

            return $version;
        });
    }

    /** #252: an earlier version becomes the draft and is published again, as a new version. */
    public function restore(Automation $automation, int $version, string $actorId, ?string $expected = null): AutomationVersion
    {
        $old = AutomationVersion::query()->where('automation_id', $automation->id)->where('version', $version)->first();
        if ($old === null) {
            throw Problem::notFound('version-not-found', 'No such version of this automation.');
        }
        $automation = DB::transaction(function () use ($automation, $old, $actorId, $expected): Automation {
            $locked = $this->locked($automation, $expected);
            $locked->update(['draft' => $old->definition, 'draft_updated_at' => now(), 'updated_by' => $actorId]);

            return $locked;
        });

        return $this->publish($automation, $actorId, $old->definition, 'restored');
    }

    /** What a person edits (name, description, priority, draft), as an opaque text: the same content, the same revision. */
    public static function revision(Automation $automation): string
    {
        $sorted = static function (mixed $value) use (&$sorted): mixed {
            if (! is_array($value)) {
                return $value;
            }
            if (! array_is_list($value)) {
                ksort($value); // jsonb keeps its own key order
            }

            return array_map($sorted, $value);
        };

        return md5((string) json_encode($sorted(['name' => $automation->name, 'description' => $automation->description, 'priority' => $automation->priority, 'draft' => $automation->draft])));
    }

    /** The automation as it is now, locked for this transaction, unless it isn't what the person saw any more. */
    private function locked(Automation $automation, ?string $expected): Automation
    {
        /** @var Automation $locked */
        $locked = Automation::query()->lockForUpdate()->findOrFail($automation->id);
        if ($expected !== null && $expected !== self::revision($locked)) {
            throw self::changed($locked);
        }

        return $locked;
    }

    private static function changed(Automation $now): Problem
    {
        return Problem::make(409, 'automation-changed', 'Someone changed this automation after you opened it. Look at it again before you save.',
            ['current' => app(AutomationPresenter::class)->one($now)]);
    }

    /** No new runs; runs already going carry on. */
    public function pause(Automation $automation, string $actorId): Automation
    {
        return $this->move($automation, 'active', 'paused', 'paused', $actorId);
    }

    public function resume(Automation $automation, string $actorId): Automation
    {
        if ($automation->status === 'paused' && Automation::query()->where('status', 'active')->count() >= (int) config('automations.max_active', 50)) {
            throw Problem::conflict('active-limit', 'This workspace has as many active automations as it can. Pause one first.');
        }

        return $this->move($automation, 'paused', 'active', 'resumed', $actorId);
    }

    /** Archived: nothing new starts and the runs still going end (`archived`). Kept for its history. */
    public function archive(Automation $automation, string $actorId): Automation
    {
        return DB::transaction(function () use ($automation, $actorId): Automation {
            if ($automation->status === 'archived') {
                return $automation;
            }
            $automation->update(['status' => 'archived', 'updated_by' => $actorId]);
            DB::update("update automations_runs set status = 'exited', exit_reason = 'archived', next_at = null, finished_at = now(), updated_at = now()"
                ." where automation_id = ? and status in ('running', 'waiting')", [$automation->id]);
            AutomationIndex::changed($automation->workspace_id);
            $this->audited($automation->workspace_id, 'archived', $actorId, $automation);

            return $automation;
        });
    }

    private function move(Automation $automation, string $from, string $to, string $action, string $actorId): Automation
    {
        if ($automation->status === $to) {
            return $automation;
        }
        if ($automation->status !== $from) {
            throw Problem::conflict('automation-not-'.$from, "Only a {$from} automation can be {$action}.");
        }

        return DB::transaction(function () use ($automation, $to, $action, $actorId): Automation {
            $automation->update(['status' => $to, 'updated_by' => $actorId]);
            AutomationIndex::changed($automation->workspace_id);
            $this->audited($automation->workspace_id, $action, $actorId, $automation);

            return $automation;
        });
    }

    /**
     * The grant ceiling: steps that change conversations or contacts need what a person would need to do it by hand.
     *
     * @param  list<string>  $grants
     */
    private function assertCeiling(Definition $def, array $grants): void
    {
        foreach ($def->steps() as $i => $step) {
            $permission = StepType::from((string) $step['type'])->permission();
            if ($permission !== null && ! $this->registry->allows($grants, $permission)) {
                throw Problem::make(403, 'missing-permission', "The step \"{$step['id']}\" needs the \"{$permission}\" permission, which you don't have.",
                    ['permission' => $permission, 'step' => $step['id'], 'path' => "definition.steps.{$i}"]);
            }
        }
    }

    /** Tags, teams, people, numbers, fields and webhook addresses must exist (be safe) now. */
    private function assertReferences(Definition $def): void
    {
        $errors = [];
        $tags = [];
        $tagTrigger = $def->triggerParams()['tag_id'] ?? null;
        if (is_string($tagTrigger)) {
            $tags['trigger.tag_id'] = $tagTrigger;
        }
        $segments = [];
        foreach ($def->conditions() as $i => $c) {
            if ($c['field'] === 'contact.tag' && is_string($c['value'] ?? null)) {
                $tags["conditions.{$i}.value"] = $c['value'];
            }
            if ($c['field'] === 'contact.segment' && is_string($c['value'] ?? null)) {
                $segments["conditions.{$i}.value"] = $c['value'];
            }
        }
        $fields = null;
        foreach ($def->steps() as $i => $step) {
            $path = "steps.{$i}";
            if (is_string($step['tag_id'] ?? null)) {
                $tags["{$path}.tag_id"] = $step['tag_id'];
            }
            if (($step['condition']['field'] ?? null) === 'contact.tag' && is_string($step['condition']['value'] ?? null)) {
                $tags["{$path}.condition.value"] = $step['condition']['value'];
            }
            if (($step['condition']['field'] ?? null) === 'contact.segment' && is_string($step['condition']['value'] ?? null)) {
                $segments["{$path}.condition.value"] = $step['condition']['value'];
            }
            if (is_string($step['team_id'] ?? null) && ! app(TeamDirectory::class)->exists($step['team_id'])) {
                $errors["{$path}.team_id"][] = 'No such team in this workspace.';
            }
            if (is_string($step['user_id'] ?? null)) {
                $access = $this->permissions->access($this->tenant->require(), $step['user_id']);
                if ($access === null || ! $this->registry->allows($access->grants, 'inbox.conversations.view')) {
                    $errors["{$path}.user_id"][] = 'That person is not on this workspace\'s team or cannot see conversations.';
                }
            }
            if (is_string($step['number_id'] ?? null) && ! app(NumberDirectory::class)->isActive($step['number_id'])) {
                $errors["{$path}.number_id"][] = 'No connected number with that id.';
            }
            if (($step['type'] ?? null) === StepType::SetField->value) {
                $fields ??= app(ContactAttributes::class)->byKey();
                if (! isset($fields[(string) $step['key']])) {
                    $errors["{$path}.key"][] = 'No custom field with that key (Settings → Customers → Fields).';
                }
            }
            if (($step['type'] ?? null) === StepType::Webhook->value) {
                try {
                    $this->safe->check((string) $step['url']);
                } catch (UnsafeUrl $e) {
                    $errors["{$path}.url"][] = $e->getMessage();
                }
            }
        }
        foreach ($tags as $path => $tag) {
            try {
                app(ConversationTags::class)->known([$tag]);
            } catch (Problem) {
                $errors[$path][] = 'No such tag in this workspace.';
            }
        }
        foreach ($segments as $path => $segment) {
            if (! Features::enabled('crm', $this->tenant->require()) || ! app(Segments::class)->exists($segment)) {
                $errors[$path][] = 'No such segment in this workspace.';
            }
        }
        if ($errors !== []) {
            throw Problem::unprocessable('definition-invalid', 'The automation names something that doesn\'t exist.', ['errors' => self::prefixed($errors)]);
        }
    }

    private static function assertDraft(mixed $definition): void
    {
        $errors = Definition::problems($definition, draft: true);
        if ($errors !== []) {
            throw Problem::invalid(self::prefixed($errors));
        }
    }

    /**
     * @param  array<string, array<int, string>>  $errors
     * @return array<string, list<string>>
     */
    private static function prefixed(array $errors): array
    {
        $out = [];
        foreach ($errors as $path => $messages) {
            $out['definition'.($path === 'definition' ? '' : '.'.$path)] = array_values($messages);
        }

        return $out;
    }

    /** @param array<string, mixed> $data */
    private function audited(string $workspaceId, string $action, string $actorId, Automation $automation, array $data = []): void
    {
        $entry = ['automation_id' => $automation->id, 'name' => $automation->name, ...array_filter($data, fn (mixed $v): bool => $v !== null)];
        DB::afterCommit(fn () => $this->audit->workspace($workspaceId, 'automation.'.$action, $actorId, null, $entry));
    }
}
