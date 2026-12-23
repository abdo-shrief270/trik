<?php

declare(strict_types=1);

namespace App\Support\Http;

use App\Support\Cache\Durable;
use App\Support\Cache\WindowCounter;
use App\Support\Tenancy\TenantContext;
use Closure;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * `Idempotency-Key` for callers with an API key instead of a member session (the store API #121, the public API #284):
 * the app-wide Idempotency middleware serves signed-in members only. Scoped to `$scope` (a store, a workspace's live or
 * test keys), the method and the path; 24 hours; the same key with another body is 422 `idempotency-key-reused`, a
 * retry while the first runs is 409 `idempotency-in-progress`, only 2xx answers are kept (on the durable store, never
 * the evictable cache). The stored bytes count against the workspace's idempotency budget
 * (`trik.idempotency.budget.workspace_bytes_per_window`, as for members, #516) in the counter `$budget` names: with it
 * spent, a write is refused before it runs with 429 `idempotency-budget-exceeded`, so a key can't fill the durable
 * store. A multipart body is compared by its fields and files (RequestFingerprint), not its raw bytes. Call inside the
 * caller's workspace.
 */
final class KeyIdempotency
{
    public const int TTL_SECONDS = 86400;

    private const int ENTRY_OVERHEAD_BYTES = 512;

    public function __construct(private readonly TenantContext $tenant) {}

    /**
     * @param  string  $namespace  the cache key prefix (`commerce:store-api:idem:`)
     * @param  string  $budget  the budget counter's name (`store-api`)
     * @param  Closure(): JsonResponse  $run
     */
    public function run(Request $request, string $namespace, string $scope, string $budget, Closure $run, string $missing = 'Send an Idempotency-Key header, the same on retries of one request.'): JsonResponse
    {
        $key = (string) $request->header('Idempotency-Key', '');
        if ($key === '') {
            throw Problem::badRequest('idempotency-key-missing', $missing);
        }
        if (strlen($key) > 255 || preg_match('/^[\x21-\x7E]+$/', $key) !== 1) {
            throw Problem::badRequest('idempotency-key-invalid', 'Idempotency-Key must be 1 to 255 visible ASCII characters.');
        }
        $slot = $namespace.hash('sha256', $scope.'|'.$request->method().'|'.$request->path().'|'.$key);
        $fingerprint = RequestFingerprint::of($request);
        $store = Durable::store();

        $seen = $store->get($slot);
        if (is_array($seen)) {
            return $this->replay($seen, $fingerprint);
        }

        $locks = $store->getStore();
        if (! $locks instanceof LockProvider) {
            throw new \RuntimeException('API keys need a cache store that supports locks (Redis in production).');
        }
        $lock = $locks->lock($slot.':lock', 30);
        if (! $lock->get()) {
            throw Problem::conflict('idempotency-in-progress', 'A request with this Idempotency-Key is still running.');
        }
        try {
            $seen = $store->get($slot);
            if (is_array($seen)) {
                return $this->replay($seen, $fingerprint);
            }
            $counter = $this->budgetKey($budget);
            $this->refuseOverBudget($store, $counter);
            $response = $run();
            if ($response->isSuccessful()) {
                $body = (string) $response->getContent();
                $store->put($slot, ['fingerprint' => $fingerprint, 'status' => $response->getStatusCode(), 'body' => $body], self::TTL_SECONDS);
                if ($counter !== null) {
                    WindowCounter::add($store, $counter, strlen($body) + self::ENTRY_OVERHEAD_BYTES, self::budgetWindow());
                }
            }

            return $response;
        } finally {
            $lock->release();
        }
    }

    /** The workspace's budget counter for this window, or null without a limit. */
    private function budgetKey(string $budget): ?string
    {
        if (self::budgetLimit() <= 0) {
            return null;
        }

        return 'idempotency-budget:'.$budget.':'.hash('sha256', $this->tenant->require()).':'.intdiv(time(), self::budgetWindow());
    }

    private function refuseOverBudget(Repository $store, ?string $counter): void
    {
        if ($counter !== null && (int) $store->get($counter, 0) >= self::budgetLimit()) {
            throw new Problem(429, 'idempotency-budget-exceeded', 'Too Many Requests',
                'This workspace sent more writes than can be kept for retries this hour. Try again later.',
                [], ['Retry-After' => (string) (self::budgetWindow() - time() % self::budgetWindow())]);
        }
    }

    private static function budgetWindow(): int
    {
        return max(60, (int) config('trik.idempotency.budget.window_seconds', 3600));
    }

    private static function budgetLimit(): int
    {
        return (int) config('trik.idempotency.budget.workspace_bytes_per_window', 16 * 1024 * 1024);
    }

    /** @param array<string, mixed> $seen */
    private function replay(array $seen, string $fingerprint): JsonResponse
    {
        if (! hash_equals((string) $seen['fingerprint'], $fingerprint)) {
            throw Problem::unprocessable('idempotency-key-reused', 'This Idempotency-Key was used with a different body.');
        }

        return JsonResponse::fromJsonString((string) $seen['body'], (int) $seen['status'], ['Idempotent-Replayed' => 'true']);
    }
}
