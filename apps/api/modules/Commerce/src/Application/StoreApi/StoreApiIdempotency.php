<?php

declare(strict_types=1);

namespace Modules\Commerce\Application\StoreApi;

use App\Support\Cache\Durable;
use App\Support\Http\Problem;
use Closure;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * `Idempotency-Key` for the store API (#121), where the caller is a store, not a signed-in member (the app-wide
 * Idempotency middleware serves members only). Scoped to the store; 24 hours; the same key with another body is 422
 * `idempotency-key-reused`, a retry while the first runs is 409 `idempotency-in-progress`, only 2xx answers are
 * kept (on the durable store, never the evictable cache).
 */
final class StoreApiIdempotency
{
    public const TTL_SECONDS = 86400;

    /** @param Closure(): JsonResponse $run */
    public function run(Request $request, string $storeId, Closure $run): JsonResponse
    {
        $key = (string) $request->header('Idempotency-Key', '');
        if ($key === '') {
            throw Problem::badRequest('idempotency-key-missing', 'Send an Idempotency-Key header, the same on retries of one order.');
        }
        if (strlen($key) > 255 || preg_match('/^[\x21-\x7E]+$/', $key) !== 1) {
            throw Problem::badRequest('idempotency-key-invalid', 'Idempotency-Key must be 1 to 255 visible ASCII characters.');
        }
        $slot = 'commerce:store-api:idem:'.hash('sha256', $storeId.'|'.$request->method().'|'.$request->path().'|'.$key);
        $fingerprint = hash('sha256', $request->getContent());
        $store = Durable::store();

        $seen = $store->get($slot);
        if (is_array($seen)) {
            return $this->replay($seen, $fingerprint);
        }

        $locks = $store->getStore();
        if (! $locks instanceof LockProvider) {
            throw new \RuntimeException('The store API needs a cache store that supports locks (Redis in production).');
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
            $response = $run();
            if ($response->isSuccessful()) {
                $store->put($slot, ['fingerprint' => $fingerprint, 'status' => $response->getStatusCode(), 'body' => $response->getContent()], self::TTL_SECONDS);
            }

            return $response;
        } finally {
            $lock->release();
        }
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
