<?php

declare(strict_types=1);

namespace Modules\Inbox\Http\Controllers;

use App\Support\Http\Problem;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Modules\Inbox\Application\QuickReplies;
use Modules\Inbox\Infrastructure\Models\Conversation;
use Modules\Inbox\Infrastructure\Models\QuickReply;
use Modules\Workspaces\Application\AuditLog;

/**
 * Quick replies (#64): the team's shared answers (managed with inbox.quick_replies.manage, audited) and each person's
 * own. Someone else's personal quick reply doesn't exist for you (404).
 */
final class QuickReplyController
{
    public const int MAX_PER_WORKSPACE = 500;

    public function index(Request $request): JsonResponse
    {
        $request->validate(['q' => ['sometimes', 'nullable', 'string', 'max:32']]);
        $text = mb_strtolower(ltrim(trim((string) $request->query('q', '')), '/'));
        $like = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $text).'%';

        $rows = self::visible(ConversationController::userId($request))
            // a few hundred rows at most per workspace: a filter, no index needed
            ->when($text !== '', fn ($q) => $q->where(fn ($q) => $q->whereRaw('shortcut like ?', [$like])->orWhereRaw('lower(title) like ?', [$like])))
            ->orderByDesc('usage_count')->orderBy('shortcut')->limit(self::MAX_PER_WORKSPACE)->get();

        return response()->json(['data' => $rows->map(fn (QuickReply $r): array => $r->toApi())->values()->all()]);
    }

    public function store(Request $request, AuditLog $audit, TenantContext $tenant): JsonResponse
    {
        $data = self::validated($request, creating: true);
        $userId = ConversationController::userId($request);
        $shared = (bool) ($data['shared'] ?? false);
        if ($shared) {
            Gate::authorize('inbox.quick_replies.manage');
        }
        if (QuickReply::query()->count() >= self::MAX_PER_WORKSPACE) {
            throw Problem::unprocessable('too-many-quick-replies', 'This workspace has '.self::MAX_PER_WORKSPACE.' quick replies already. Delete some first.');
        }

        $reply = new QuickReply;
        $reply->fill([...self::fields($data), 'owner_id' => $shared ? null : $userId, 'created_by' => $userId]);
        self::save($reply);
        if ($shared) {
            $audit->workspace($tenant->require(), 'inbox.quick_reply_created', $userId, null, ['quick_reply_id' => $reply->id, 'shortcut' => $reply->shortcut]);
        }

        return response()->json(['data' => $reply->toApi()], 201);
    }

    public function update(Request $request, string $quickReply, AuditLog $audit, TenantContext $tenant): JsonResponse
    {
        $data = self::validated($request, creating: false);
        $userId = ConversationController::userId($request);
        $reply = self::visible($userId)->findOrFail($quickReply);
        $wasShared = $reply->owner_id === null;
        $shared = array_key_exists('shared', $data) ? (bool) $data['shared'] : $wasShared;
        if ($wasShared || $shared) {
            Gate::authorize('inbox.quick_replies.manage');
        }

        $reply->fill([...self::fields($data), 'owner_id' => $shared ? null : ($wasShared ? $userId : $reply->owner_id)]);
        if ($reply->body_ar === null && $reply->body_en === null) {
            throw Problem::invalid(['body_ar' => ['Write the reply in Arabic, English or both.']]);
        }
        self::save($reply);
        if ($wasShared || $shared) {
            $audit->workspace($tenant->require(), 'inbox.quick_reply_updated', $userId, null, ['quick_reply_id' => $reply->id, 'shortcut' => $reply->shortcut, 'shared' => $shared]);
        }

        return response()->json(['data' => $reply->toApi()]);
    }

    public function destroy(Request $request, string $quickReply, AuditLog $audit, TenantContext $tenant): Response
    {
        $userId = ConversationController::userId($request);
        $reply = self::visible($userId)->findOrFail($quickReply);
        if ($reply->owner_id === null) {
            Gate::authorize('inbox.quick_replies.manage');
        }
        $reply->delete();
        if ($reply->owner_id === null) {
            $audit->workspace($tenant->require(), 'inbox.quick_reply_deleted', $userId, null, ['quick_reply_id' => $reply->id, 'shortcut' => $reply->shortcut]);
        }

        return response()->noContent();
    }

    public function render(Request $request, string $conversation, string $quickReply, QuickReplies $replies): JsonResponse
    {
        $data = $request->validate(['language' => ['sometimes', 'in:ar,en']]);
        $model = Conversation::query()->findOrFail($conversation);
        $reply = self::visible(ConversationController::userId($request))->findOrFail($quickReply);

        return response()->json(['data' => $replies->render($reply, $model, (string) ($data['language'] ?? 'ar'))]);
    }

    /** @return Builder<QuickReply> the team's and the person's own */
    private static function visible(string $userId): Builder
    {
        return QuickReply::query()->where(fn ($q) => $q->whereNull('owner_id')->orWhere('owner_id', $userId));
    }

    /** @return array<string, mixed> */
    private static function validated(Request $request, bool $creating): array
    {
        $req = $creating ? 'required' : 'sometimes';
        $data = $request->validate([
            'title' => [$req, 'string', 'max:100', 'regex:/\S/u'],
            'shortcut' => [$req, 'string', 'regex:/^\/?[\p{L}\p{N}_-]{1,32}$/u'],
            'body_ar' => ['sometimes', 'nullable', 'string', 'max:4096'],
            'body_en' => ['sometimes', 'nullable', 'string', 'max:4096'],
            'shared' => ['sometimes', 'boolean'],
        ]);
        if ($creating && trim((string) ($data['body_ar'] ?? '')) === '' && trim((string) ($data['body_en'] ?? '')) === '') {
            throw Problem::invalid(['body_ar' => ['Write the reply in Arabic, English or both.']]);
        }

        return $data;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, string|null>
     */
    private static function fields(array $data): array
    {
        $out = [];
        if (isset($data['title'])) {
            $out['title'] = trim((string) $data['title']);
        }
        if (isset($data['shortcut'])) {
            $out['shortcut'] = mb_strtolower(ltrim((string) $data['shortcut'], '/'));
        }
        foreach (['body_ar', 'body_en'] as $field) {
            if (array_key_exists($field, $data)) {
                $value = trim((string) ($data[$field] ?? ''));
                $out[$field] = $value === '' ? null : $value;
            }
        }

        return $out;
    }

    private static function save(QuickReply $reply): void
    {
        try {
            DB::transaction(fn () => $reply->save()); // a savepoint: the conflict doesn't abort a caller's transaction
        } catch (UniqueConstraintViolationException) {
            throw Problem::conflict('shortcut-taken', 'That shortcut is already used. Pick another one.');
        }
    }
}
