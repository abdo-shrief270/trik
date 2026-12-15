<?php

declare(strict_types=1);

namespace Modules\Inbox\Http\Controllers;

use App\Support\Http\Problem;
use App\Support\Inbox\TeamDirectory;
use App\Support\Tenancy\TenantContext;
use DateTimeImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Modules\Inbox\Application\ConversationTags;
use Modules\Inbox\Application\ManageConversation;
use Modules\Inbox\Domain\ConversationStatus;
use Modules\Inbox\Domain\Priority;
use Modules\Inbox\Infrastructure\Models\Conversation;
use Modules\Workspaces\Application\AuditLog;
use Modules\Workspaces\Application\WorkspaceLocale;

/**
 * Bulk actions (#71): assign, move to a team (#553), close, reopen, tag, untag, snooze, unsnooze or set the priority of
 * up to 100 conversations at once. Each conversation is handled on its own (one failure never stops the rest) with the same rules
 * as one at a time, and reported back; the action goes to the workspace audit log.
 */
final class BulkController
{
    public const int MAX = 100;

    public const array ACTIONS = ['assign', 'team', 'close', 'reopen', 'tag', 'untag', 'snooze', 'unsnooze', 'priority'];

    public function store(Request $request, ManageConversation $manage, ConversationTags $tags, AuditLog $audit, TenantContext $tenant, WorkspaceLocale $locale, TeamDirectory $teams): JsonResponse
    {
        $data = $request->validate([
            'action' => ['required', Rule::in(self::ACTIONS)],
            'conversation_ids' => ['required', 'array', 'min:1', 'max:'.self::MAX],
            'conversation_ids.*' => ['uuid', 'distinct'],
            'assignee_id' => ['required_if:action,assign', 'present_if:action,assign', 'nullable', 'uuid'],
            'team_id' => ['present_if:action,team', 'nullable', 'uuid'],
            'tag_ids' => ['required_if:action,tag,untag', 'array', 'min:1', 'max:'.ConversationTags::MAX_PER_CONVERSATION],
            'tag_ids.*' => ['uuid', 'distinct'],
            'until' => ['nullable', 'string', 'max:40'],
            'preset' => ['nullable', 'in:tomorrow,next_week'],
            'priority' => ['required_if:action,priority', Rule::enum(Priority::class)],
        ]);
        $action = (string) $data['action'];
        $actor = ConversationController::userId($request);
        $workspace = $tenant->require();
        $canAssign = Gate::allows('inbox.conversations.assign');

        // checked once for the whole request
        /** @var list<string> $tagIds */
        $tagIds = in_array($action, ['tag', 'untag'], true) ? array_values($data['tag_ids'] ?? []) : [];
        if ($action === 'tag') {
            $tagIds = $tags->known($tagIds);
        }
        $until = $action === 'snooze' ? SnoozeController::until($data, $locale->timezone($workspace)) : null;
        $teamId = $action === 'team' && isset($data['team_id']) ? (string) $data['team_id'] : null;
        if ($teamId !== null && ! $teams->exists($teamId)) {
            throw Problem::invalid(['team_id' => ['No such team in this workspace.']]);
        }

        $results = [];
        foreach ($data['conversation_ids'] as $id) {
            $results[] = ['conversation_id' => $id, ...$this->one($manage, (string) $id, $action, $data, $tagIds, $until, $actor, $canAssign)];
        }

        $done = array_values(array_filter($results, fn (array $r): bool => $r['result'] === 'ok'));
        $audit->workspace($workspace, 'inbox.bulk_'.$action, $actor, null, array_filter([
            'requested' => count($data['conversation_ids']),
            'succeeded' => count($done),
            'conversation_ids' => array_column($done, 'conversation_id'),
            'assignee_id' => $action === 'assign' ? ($data['assignee_id'] ?? null) : null,
            'team_id' => $teamId,
            'tag_ids' => $tagIds !== [] ? $tagIds : null,
            'priority' => $action === 'priority' ? $data['priority'] : null,
            'until' => $until?->format(DATE_ATOM),
        ], fn ($v) => $v !== null));

        return response()->json(['data' => $results]);
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  list<string>  $tagIds
     * @return array{result: string, code?: string}
     */
    private function one(ManageConversation $manage, string $id, string $action, array $data, array $tagIds, ?DateTimeImmutable $until, string $actor, bool $canAssign): array
    {
        try {
            return DB::transaction(function () use ($manage, $id, $action, $data, $tagIds, $until, $actor, $canAssign): array {
                $c = Conversation::query()->lockForUpdate()->find($id);
                if ($c === null) {
                    return ['result' => 'not_found'];
                }
                $changed = match ($action) {
                    'assign' => $manage->assign($c, isset($data['assignee_id']) ? (string) $data['assignee_id'] : null, $actor, $canAssign),
                    'team' => $manage->setTeam($c, isset($data['team_id']) ? (string) $data['team_id'] : null, $actor, $canAssign),
                    'close' => $manage->setStatus($c, ConversationStatus::Closed),
                    'reopen' => $manage->setStatus($c, ConversationStatus::Open),
                    'tag' => $manage->addTags($c, $tagIds),
                    'untag' => $manage->removeTags($c, $tagIds),
                    'snooze' => $manage->snooze($c, $until ?? throw Problem::invalid(['until' => ['Give a time or a preset.']]), $actor),
                    'unsnooze' => $manage->unsnooze($c),
                    'priority' => $manage->setPriority($c, Priority::from((string) $data['priority'])),
                    default => false,
                };
                $didChange = $changed instanceof Conversation ? $changed->wasChanged() : $changed;

                return ['result' => $didChange ? 'ok' : 'unchanged'];
            });
        } catch (Problem $e) {
            return ['result' => 'error', 'code' => $e->problemCode];
        }
    }
}
