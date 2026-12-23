<?php

declare(strict_types=1);

namespace Modules\Confirmation\Http\Controllers;

use App\Support\Http\Problem;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\Rule;
use Modules\Confirmation\Application\CallQueue;
use Modules\Confirmation\Domain\CallOutcome;
use Modules\Confirmation\Infrastructure\Models\Call;
use Modules\Orders\Domain\CancelReason;

/** The agents' call queue (#193). Every action checks the queue's team first; claims are per person. */
final class CallController
{
    public const int DIALS = 30;

    public const int DIAL_WINDOW = 600;

    public function __construct(private readonly CallQueue $queue) {}

    public function index(Request $request): JsonResponse
    {
        $user = $this->user($request);
        $data = $request->validate([
            'scope' => ['sometimes', 'in:due,all,mine'],
            // why they need a call, comma-separated (`meta.reasons` lists the queue's own)
            'reason' => ['sometimes', 'string', 'max:400', 'regex:/^[a-z0-9_-]{1,40}(,[a-z0-9_-]{1,40}){0,9}$/'],
            'per_page' => ['sometimes', 'integer', 'between:1,100'],
            'cursor' => ['sometimes', 'string', 'max:64'],
        ]);
        $offset = 0;
        if (isset($data['cursor'])) {
            $decoded = base64_decode(strtr($data['cursor'], '-_', '+/'), true);
            if ($decoded === false || preg_match('/^o:(\d{1,6})$/', $decoded, $m) !== 1) {
                throw Problem::badRequest('invalid-cursor', 'The cursor is not valid. Start again from the first page.');
            }
            $offset = (int) $m[1];
        }
        /** @var 'due'|'all'|'mine' $scope */
        $scope = $data['scope'] ?? 'due';
        $page = $this->queue->list($scope, $user, (int) ($data['per_page'] ?? 25), $offset,
            isset($data['reason']) ? explode(',', $data['reason']) : []);

        return response()->json([
            'data' => $this->queue->present($page['calls'], $user),
            'meta' => ['due' => $page['due'], 'open' => $page['open'], 'reasons' => (object) $page['reasons'],
                'next_cursor' => $page['next'] === null ? null : rtrim(strtr(base64_encode('o:'.$page['next']), '+/', '-_'), '=')],
        ]);
    }

    public function next(Request $request): JsonResponse|Response
    {
        $user = $this->user($request);
        $call = $this->queue->next($user);

        return $call === null ? response()->noContent() : $this->one($call, $user);
    }

    public function claim(Request $request, string $call): JsonResponse
    {
        $user = $this->user($request);

        return $this->one($this->queue->claim($call, $user), $user);
    }

    public function release(Request $request, string $call): JsonResponse
    {
        $user = $this->user($request);

        return $this->one($this->queue->release($call, $user), $user);
    }

    public function dial(Request $request, string $call, TenantContext $tenant): JsonResponse
    {
        $user = $this->user($request);
        // after the workspace check: a number handed out is a number seen, so a person can't sweep the queue
        $key = 'call-dial:'.$tenant->require().':'.$user;
        if (RateLimiter::tooManyAttempts($key, self::DIALS)) {
            throw Problem::make(429, 'too-many-dials', 'Too many numbers dialled in a short time. Wait a few minutes.', ['retry_after' => RateLimiter::availableIn($key)]);
        }
        RateLimiter::hit($key, self::DIAL_WINDOW);

        return response()->json(['data' => ['tel' => $this->queue->dial($call, $user)]]);
    }

    public function outcome(Request $request, string $call): JsonResponse
    {
        $user = $this->user($request);
        $data = $request->validate([
            'outcome' => ['required', Rule::in(CallOutcome::values())],
            'note' => ['sometimes', 'nullable', 'string', 'max:500'],
            'callback_at' => ['sometimes', 'nullable', 'date'],
            'reason_code' => ['sometimes', 'nullable', Rule::in(CancelReason::values())],
        ]);
        $callback = isset($data['callback_at']) ? Carbon::parse($data['callback_at'])->utc() : null;

        return $this->one($this->queue->record($call, $user, CallOutcome::from($data['outcome']), $data['note'] ?? null, $callback,
            CancelReason::tryFrom((string) ($data['reason_code'] ?? ''))), $user);
    }

    private function user(Request $request): string
    {
        $user = (string) $request->user()?->getAuthIdentifier();
        $this->queue->assertMayWork($user);

        return $user;
    }

    private function one(Call $call, string $user): JsonResponse
    {
        $call->refresh();

        return response()->json(['data' => $this->queue->present([$call], $user)[0] ?? throw Problem::notFound()]);
    }
}
