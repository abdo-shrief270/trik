<?php

declare(strict_types=1);

namespace Modules\Inbox\Http\Controllers;

use App\Support\Http\Problem;
use App\Support\Realtime\Realtime;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Modules\Inbox\Application\Channels;
use Modules\Inbox\Domain\TagColor;
use Modules\Inbox\Infrastructure\Models\Tag;
use Modules\Workspaces\Application\AuditLog;

/** The workspace's tag catalogue (#68). Changes are audited and announced (`tags.updated`) so lists refetch. */
final class TagController
{
    public const int MAX_PER_WORKSPACE = 200;

    public function index(): JsonResponse
    {
        return response()->json(['data' => Tag::query()->orderBy('name')->limit(self::MAX_PER_WORKSPACE)->get()->map(fn (Tag $t): array => $t->toApi())->values()->all()]);
    }

    public function store(Request $request, AuditLog $audit, TenantContext $tenant, Realtime $realtime): JsonResponse
    {
        $data = $request->validate(self::rules(required: true));
        if (Tag::query()->count() >= self::MAX_PER_WORKSPACE) {
            throw Problem::unprocessable('too-many-tags', 'This workspace has '.self::MAX_PER_WORKSPACE.' tags already. Delete some first.');
        }
        $tag = new Tag;
        $tag->fill(['name' => trim((string) $data['name']), 'color' => $data['color']]);
        self::save($tag);
        $this->changed($tenant->require(), 'inbox.tag_created', $request, $tag, $audit, $realtime);

        return response()->json(['data' => $tag->toApi()], 201);
    }

    public function update(Request $request, string $tag, AuditLog $audit, TenantContext $tenant, Realtime $realtime): JsonResponse
    {
        $data = $request->validate(self::rules(required: false));
        $model = Tag::query()->findOrFail($tag);
        $model->fill(array_filter(['name' => isset($data['name']) ? trim((string) $data['name']) : null, 'color' => $data['color'] ?? null], fn ($v) => $v !== null));
        if ($model->isDirty()) {
            self::save($model);
            $this->changed($tenant->require(), 'inbox.tag_updated', $request, $model, $audit, $realtime);
        }

        return response()->json(['data' => $model->toApi()]);
    }

    public function destroy(Request $request, string $tag, AuditLog $audit, TenantContext $tenant, Realtime $realtime): Response
    {
        $model = Tag::query()->findOrFail($tag);
        $model->delete(); // off every conversation too (on delete cascade)
        $this->changed($tenant->require(), 'inbox.tag_deleted', $request, $model, $audit, $realtime);

        return response()->noContent();
    }

    /** @return array<string, mixed> */
    private static function rules(bool $required): array
    {
        $req = $required ? 'required' : 'sometimes';

        return [
            'name' => [$req, 'string', 'max:40', 'regex:/\S/u'],
            'color' => [$req, Rule::in(TagColor::ALL)],
        ];
    }

    private static function save(Tag $tag): void
    {
        try {
            DB::transaction(fn () => $tag->save()); // a savepoint: the conflict doesn't abort a caller's transaction
        } catch (UniqueConstraintViolationException) {
            throw Problem::conflict('tag-exists', 'A tag with that name already exists.');
        }
    }

    private function changed(string $workspaceId, string $action, Request $request, Tag $tag, AuditLog $audit, Realtime $realtime): void
    {
        $audit->workspace($workspaceId, $action, ConversationController::userId($request), null, ['tag_id' => $tag->id, 'name' => $tag->name]);
        $realtime->publish([['channel' => Channels::inbox($workspaceId), 'data' => ['type' => 'tags.updated']]]);
    }
}
