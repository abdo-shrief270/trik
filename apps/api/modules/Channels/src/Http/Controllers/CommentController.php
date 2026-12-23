<?php

declare(strict_types=1);

namespace Modules\Channels\Http\Controllers;

use App\Support\Features\Features;
use App\Support\Http\CursorPage;
use App\Support\Http\Problem;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Modules\Channels\Application\CommentRules;
use Modules\Channels\Application\Comments;
use Modules\Channels\Infrastructure\Models\Comment;
use Modules\Channels\Infrastructure\Models\CommentRule;

/** The comments queue (#274) and comment-to-message rules (#254). */
final class CommentController
{
    public function index(Request $request, Comments $comments, TenantContext $tenant): JsonResponse
    {
        self::requireMeta($tenant);
        $data = $request->validate([
            'status' => ['sometimes', Rule::in(['open', 'done', 'all'])],
            'account_id' => ['sometimes', 'uuid'],
            'post_id' => ['sometimes', 'string', 'max:100'],
            'channel' => ['sometimes', Rule::in(['facebook', 'instagram'])],
        ]);
        $status = $data['status'] ?? 'open';
        $page = Comment::query()
            ->when($status !== 'all', fn ($q) => $q->where('status', $status))
            ->when(isset($data['account_id']), fn ($q) => $q->where('account_id', $data['account_id']))
            ->when(isset($data['post_id']), fn ($q) => $q->where('post_id', $data['post_id']))
            ->when(isset($data['channel']), fn ($q) => $q->where('channel', $data['channel']))
            ->orderByDesc('commented_at')->orderByDesc('id')
            ->cursorPaginate(CursorPage::perPage($request), cursor: CursorPage::cursor($request, ['commented_at' => 'datetime', 'id' => 'uuid']));

        /** @var list<Comment> $rows */
        $rows = array_values($page->items());
        $shown = $comments->present($rows);
        $response = CursorPage::response($page, fn (Comment $c): array => $shown[$c->id]);
        /** @var array{data: list<array<string, mixed>>, meta: array<string, mixed>} $body */
        $body = $response->getData(true);

        // every open comment of the workspace, whatever the filters: the number next to "Comments" (W16)
        return $response->setData([...$body, 'meta' => [...$body['meta'], 'open' => $comments->openCount()]]);
    }

    public function show(string $comment, Comments $comments, TenantContext $tenant): JsonResponse
    {
        self::requireMeta($tenant);

        return response()->json(['data' => $comments->one(Comment::query()->find($comment) ?? throw Problem::notFound())]);
    }

    public function update(Request $request, string $comment, Comments $comments, TenantContext $tenant): JsonResponse
    {
        self::requireMeta($tenant);
        $data = $request->validate(['status' => ['required', Rule::in(['open', 'done'])]]);
        $model = Comment::query()->find($comment) ?? throw Problem::notFound();
        $model->update(['status' => $data['status']]);

        return response()->json(['data' => $comments->one($model)]);
    }

    public function reply(Request $request, string $comment, Comments $comments, TenantContext $tenant): JsonResponse
    {
        self::requireMeta($tenant);
        $data = $request->validate(['text' => ['required', 'string', 'min:1', 'max:1000']]);

        return response()->json(['data' => $comments->one($comments->reply($comment, trim($data['text']), AccountController::userId($request)))]);
    }

    public function privateReply(Request $request, string $comment, Comments $comments, TenantContext $tenant): JsonResponse
    {
        self::requireMeta($tenant);
        $data = $request->validate(['text' => ['required', 'string', 'min:1', 'max:1000']]);

        return response()->json(['data' => $comments->one($comments->privateReply($comment, trim($data['text']), AccountController::userId($request)))]);
    }

    public function hide(Request $request, string $comment, Comments $comments, TenantContext $tenant): JsonResponse
    {
        self::requireMeta($tenant);
        $data = $request->validate(['hidden' => ['required', 'boolean']]);

        return response()->json(['data' => $comments->one($comments->hide($comment, (bool) $data['hidden']))]);
    }

    public function rules(TenantContext $tenant): JsonResponse
    {
        self::requireMeta($tenant);

        return response()->json(['data' => CommentRule::query()->orderBy('position')->orderBy('id')->get()->map(fn (CommentRule $r): array => $r->toApi())->values()->all()]);
    }

    public function storeRule(Request $request, CommentRules $rules, TenantContext $tenant): JsonResponse
    {
        self::requireMeta($tenant);
        $data = $request->validate(self::ruleRules(true));

        return response()->json(['data' => $rules->create($data, AccountController::userId($request))->toApi()], 201);
    }

    public function updateRule(Request $request, string $rule, CommentRules $rules, TenantContext $tenant): JsonResponse
    {
        self::requireMeta($tenant);
        $data = $request->validate(self::ruleRules(false));

        return response()->json(['data' => $rules->update($rule, $data, AccountController::userId($request))->toApi()]);
    }

    public function destroyRule(Request $request, string $rule, CommentRules $rules, TenantContext $tenant): JsonResponse
    {
        self::requireMeta($tenant);
        $rules->delete($rule, AccountController::userId($request));

        return response()->json(null, 204);
    }

    /** @return array<string, mixed> */
    private static function ruleRules(bool $creating): array
    {
        $required = $creating ? 'required' : 'sometimes';

        return [
            'name' => [$required, 'string', 'min:1', 'max:80'],
            'account_id' => ['sometimes', 'nullable', 'uuid'],
            'keywords' => ['sometimes', 'array', 'max:20'],
            'keywords.*' => ['string', 'min:1', 'max:60'],
            'post_ids' => ['sometimes', 'array', 'max:50'],
            'post_ids.*' => ['string', 'regex:/^[0-9_]{1,100}$/'],
            'private_reply' => ['sometimes', 'nullable', 'string', 'max:1000', $creating ? 'required_without:public_replies' : 'nullable'],
            'public_replies' => ['sometimes', 'array', 'max:5', $creating ? 'required_without:private_reply' : 'nullable'],
            'public_replies.*' => ['string', 'min:1', 'max:1000'],
            'active' => ['sometimes', 'boolean'],
            'position' => ['sometimes', 'integer', 'min:0', 'max:1000'],
        ];
    }

    private static function requireMeta(TenantContext $tenant): void
    {
        $ws = $tenant->require();
        if (! Features::enabled('instagram', $ws) && ! Features::enabled('messenger', $ws)) {
            throw Problem::notFound('feature-disabled', 'Not available for this workspace.');
        }
    }
}
