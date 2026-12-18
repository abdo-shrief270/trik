<?php

declare(strict_types=1);

namespace App\Support\Http;

use App\Http\Middleware\ResolveWorkspace;
use Closure;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Safe retries for writes. A client that sends `Idempotency-Key` on POST/PUT/PATCH/DELETE gets
 * the first response replayed for any retry with the same key (24 h), so a flaky mobile network
 * never confirms an order or sends a message twice.
 *
 *  - Only for signed-in callers. Keys are scoped to the caller, workspace, method and path.
 *  - The same key with a different body is refused (422); a retry while the first is still
 *    running is refused (409).
 *  - Only successes (2xx) are kept. Every 4xx (validation, auth, permission, not found, a 409 precondition such as
 *    `two-factor-enabled` or `order-changed`, 429) and every 5xx is not stored: nothing was written, so a retry with the
 *    same key is evaluated afresh (a corrected body succeeds; a fixable conflict clears once fixed). Storing them let
 *    anyone fill the store with one free entry per new key.
 *  - A response body over `trik.idempotency.max_body_bytes` is not kept, only its fingerprint and status: a retry with
 *    the same body gets 409 `idempotency-replay-unavailable` (the write never runs twice; read the result with a GET).
 *  - A budget per account (#516): the stored bytes (body + a fixed overhead per entry) are counted per user and per
 *    workspace in fixed windows (`trik.idempotency.budget`: 4 MiB per user and 16 MiB per workspace per hour by
 *    default; 0 turns a limit off). One atomic INCRBY per scope (O(1)), a counter that expires with its window. A
 *    response that would exceed it is NOT stored and is still returned normally (the write is never failed for the
 *    budget) with `Idempotency-Stored: false`; a retry with that key therefore runs again, as for a key that was never
 *    stored. One warning per scope and window is logged. The counters live on the same store as the entries.
 *    The workspace scope counts only a workspace whose membership `ResolveWorkspace` verified (never the raw header:
 *    anyone could otherwise spend another workspace's budget). On `idempotency:required` routes (sends, orders) an
 *    exhausted budget is a 429 `idempotency-budget-exceeded` before the write runs, and an admitted write is always
 *    stored: a retry of a paid send never runs twice.
 *  - Stored in the durable store (`cache.durable`: the Redis queue instance in production, #361), never in the
 *    evictable cache: an evicted response would let a retry run the write twice. That instance never evicts and a
 *    full one stops the queues, hence the two rules above.
 *
 * Use the `idempotency.required` middleware on routes where a missing key is an error.
 */
final class Idempotency
{
    public const HEADER = 'Idempotency-Key';

    public const REPLAYED_HEADER = 'Idempotent-Replayed';

    public const STORED_HEADER = 'Idempotency-Stored';

    /** Bytes counted per entry on top of its body: the fingerprint, status, content type and the Redis key. */
    public const ENTRY_OVERHEAD_BYTES = 512;

    public const TTL_SECONDS = 86400;

    public const DEFAULT_MAX_BODY_BYTES = 65536;

    private const METHODS = ['POST', 'PUT', 'PATCH', 'DELETE'];

    public function __construct(private readonly CacheFactory $cache) {}

    public function handle(Request $request, Closure $next, string $mode = 'optional'): Response
    {
        $key = (string) $request->headers->get(self::HEADER, '');

        // Registered on the api group and again as `idempotency:required` on some routes: work once.
        if ($request->attributes->get('idempotency.handled') === true) {
            if ($mode === 'required') {
                // a send or create: refuse it up front rather than run it without replay safety (#516)
                $this->admit($this->store(), $request);
                $request->attributes->set('idempotency.required', true);
            }

            return $next($request);
        }

        if ($key === '' || ! in_array($request->method(), self::METHODS, true)) {
            if ($mode === 'required' && in_array($request->method(), self::METHODS, true)) {
                throw Problem::badRequest('idempotency-key-required', 'Send an '.self::HEADER.' header (a UUID per action) with this request.');
            }

            return $next($request);
        }

        // Only signed-in callers: guest responses (sign-in, sign-up) carry tokens and are never cached.
        if (Auth::guard('sanctum')->user() === null && $request->user() === null) {
            return $next($request);
        }

        if (strlen($key) > 255 || preg_match('/^[\x21-\x7E]+$/', $key) !== 1) {
            throw Problem::badRequest('idempotency-key-invalid', self::HEADER.' must be 1 to 255 visible ASCII characters.');
        }

        $request->attributes->set('idempotency.handled', true);
        $store = $this->store();
        $slot = 'idempotency:'.hash('sha256', implode('|', [$this->caller($request), $request->header('X-Workspace-Id', '-'), $request->method(), $request->path(), $key]));
        $fingerprint = hash('sha256', self::fingerprintSource($request));

        if (($saved = $this->saved($store, $slot)) !== null) {
            return $this->replay($saved, $fingerprint);
        }

        $locks = $store->getStore();

        if (! $locks instanceof LockProvider) {
            throw new \RuntimeException('Idempotency-Key needs a cache store that supports locks (Redis in production).');
        }

        $lock = $locks->lock($slot.':lock', 60);

        if (! $lock->get()) {
            throw Problem::conflict('idempotency-in-progress', 'A request with this '.self::HEADER.' is still being processed. Retry shortly.');
        }

        try {
            // another attempt may have finished while we waited for the lock
            if (($saved = $this->saved($store, $slot)) !== null) {
                return $this->replay($saved, $fingerprint);
            }

            $response = $next($request);

            if (self::keeps($response->getStatusCode())) {
                $body = (string) $response->getContent();
                $tooLarge = strlen($body) > $this->maxBodyBytes();

                if (! $this->withinBudget($store, $request, ($tooLarge ? 0 : strlen($body)) + self::ENTRY_OVERHEAD_BYTES)) {
                    $response->headers->set(self::STORED_HEADER, 'false');

                    return $response;
                }

                $store->put($slot, [
                    'fingerprint' => $fingerprint,
                    'status' => $response->getStatusCode(),
                    'content_type' => (string) $response->headers->get('Content-Type', 'application/json'),
                    'body' => $tooLarge ? null : $body,
                ], self::TTL_SECONDS);
            }

            return $response;
        } finally {
            $lock->release();
        }
    }

    /**
     * Charges the entry to the caller's and the workspace's budget for the current window; false (and nothing kept
     * charged) when either is exhausted. Check-after-INCRBY, so concurrent requests never both fit the last bytes.
     * A write admitted on an `idempotency:required` route is always kept (and charged).
     */
    private function withinBudget(Repository $store, Request $request, int $cost): bool
    {
        [$window, $ttl] = [self::budgetWindow(), self::budgetTtl()];
        $charged = [];

        foreach ($this->budgetScopes($request) as [$scope, $id, $limit, $counter]) {
            $store->add($counter, 0, $ttl);
            $used = $store->increment($counter, $cost);
            $charged[] = $counter;

            if (! is_int($used) || $used <= $limit || $request->attributes->get('idempotency.required') === true) {
                continue;
            }

            foreach ($charged as $c) {
                $store->decrement($c, $cost);
            }

            // once per scope and window
            if ($store->add($counter.':warned', 1, $ttl)) {
                Log::warning('Idempotency budget exhausted: responses are no longer stored for this '.$scope.' until the window ends.', [
                    'scope' => $scope, 'id' => $id, 'limit_bytes' => $limit, 'window_seconds' => $window,
                ]);
            }

            return false;
        }

        return true;
    }

    /**
     * Refuses a required-key write when a budget has no room left for one more entry (read only: nothing charged).
     */
    private function admit(Repository $store, Request $request): void
    {
        foreach ($this->budgetScopes($request) as [, , $limit, $counter]) {
            $used = $store->get($counter);

            if (is_numeric($used) && (int) $used + self::ENTRY_OVERHEAD_BYTES > $limit) {
                throw new Problem(429, 'idempotency-budget-exceeded', 'Too Many Requests',
                    'Too many writes with an '.self::HEADER.' in this window. Retry after it ends.',
                    [], ['Retry-After' => (string) self::budgetTtl()]);
            }
        }
    }

    /**
     * The budgets that apply: the caller, and the workspace only once `ResolveWorkspace` verified membership.
     *
     * @return list<array{string, string, int, string}> scope, id, limit, counter key
     */
    private function budgetScopes(Request $request): array
    {
        $bucket = intdiv(time(), self::budgetWindow());
        $workspace = $request->attributes->get(ResolveWorkspace::VERIFIED);
        $scopes = [];

        foreach ([
            ['user', $this->caller($request), self::budgetLimit('user_bytes_per_window', 4 * 1024 * 1024)],
            ['workspace', is_string($workspace) ? $workspace : '', self::budgetLimit('workspace_bytes_per_window', 16 * 1024 * 1024)],
        ] as [$scope, $id, $limit]) {
            if ($limit > 0 && $id !== '') {
                $scopes[] = [$scope, $id, $limit, 'idempotency-budget:'.$scope.':'.hash('sha256', $id).':'.$bucket];
            }
        }

        return $scopes;
    }

    /** Seconds until the current window ends (+1), the counters' TTL. */
    private static function budgetTtl(): int
    {
        $window = self::budgetWindow();

        return $window - (time() % $window) + 1;
    }

    private static function budgetWindow(): int
    {
        $window = config('trik.idempotency.budget.window_seconds');

        return is_numeric($window) && (int) $window > 0 ? (int) $window : 3600;
    }

    private static function budgetLimit(string $name, int $default): int
    {
        $limit = config('trik.idempotency.budget.'.$name);

        return is_numeric($limit) && (int) $limit >= 0 ? (int) $limit : $default;
    }

    /**
     * Reads the stored response. Impure: another attempt may store it meanwhile.
     *
     * @phpstan-impure
     */
    private function saved(Repository $store, string $slot): mixed
    {
        $saved = $store->get($slot);

        // an entry an older release kept for a status no longer kept (a 422…) is evaluated afresh
        return is_array($saved) && ! self::keeps(is_numeric($saved['status'] ?? null) ? (int) $saved['status'] : 0) ? null : $saved;
    }

    private function replay(mixed $saved, string $fingerprint): Response
    {
        if (! is_array($saved) || ($saved['fingerprint'] ?? null) !== $fingerprint) {
            throw Problem::unprocessable('idempotency-key-reused', 'This '.self::HEADER.' was already used for a different request.');
        }

        if (! is_string($saved['body'] ?? null)) {
            throw new Problem(409, 'idempotency-replay-unavailable', 'Conflict',
                'The first request with this '.self::HEADER.' already completed, but its response is too large to replay. Read the result instead of retrying.',
                ['original_status' => (int) $saved['status']], [self::REPLAYED_HEADER => 'true']);
        }

        return new Response($saved['body'], (int) $saved['status'], [
            'Content-Type' => (string) $saved['content_type'],
            self::REPLAYED_HEADER => 'true',
        ]);
    }

    /**
     * What makes two requests "the same body". A multipart upload (#94) is compared by its fields and its files' names,
     * sizes and SHA-256, not its raw bytes: the boundary is random on every try, and PHP may not keep the raw body at all.
     */
    private static function fingerprintSource(Request $request): string
    {
        if ($request->files->count() === 0 && ! str_starts_with(strtolower((string) $request->headers->get('Content-Type', '')), 'multipart/form-data')) {
            return $request->getContent();
        }
        $files = [];
        foreach (Arr::dot($request->allFiles()) as $field => $file) {
            if ($file instanceof UploadedFile) {
                $path = $file->getRealPath();
                $files[$field] = [$file->getClientOriginalName(), $file->getSize(), is_string($path) && $path !== '' ? hash_file('sha256', $path) : null];
            }
        }
        ksort($files);
        $fields = $request->request->all();
        ksort($fields);

        return 'multipart:'.json_encode(['fields' => $fields, 'files' => $files], JSON_THROW_ON_ERROR);
    }

    /**
     * The responses kept for replay: successes only. A 4xx (409 conflicts included: they are refused preconditions)
     * means nothing was written, so the same key may be retried and is evaluated afresh.
     */
    public static function keeps(int $status): bool
    {
        return $status >= 200 && $status < 300;
    }

    private function maxBodyBytes(): int
    {
        $max = config('trik.idempotency.max_body_bytes');

        return is_numeric($max) && (int) $max >= 0 ? (int) $max : self::DEFAULT_MAX_BODY_BYTES;
    }

    private function caller(Request $request): string
    {
        $user = Auth::guard('sanctum')->user() ?? $request->user();

        return 'user:'.$user?->getAuthIdentifier();
    }

    private function store(): Repository
    {
        $name = config('trik.idempotency.store');
        $name = is_string($name) && $name !== '' ? $name : config('cache.durable');

        return $this->cache->store(is_string($name) && $name !== '' ? $name : null);
    }
}
