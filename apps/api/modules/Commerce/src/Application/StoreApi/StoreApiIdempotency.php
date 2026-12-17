<?php

declare(strict_types=1);

namespace Modules\Commerce\Application\StoreApi;

use App\Support\Http\KeyIdempotency;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * `Idempotency-Key` for the store API (#121), scoped to the store: the shared KeyIdempotency (the public API #284 uses
 * it too) with the store API's cache prefix and budget counter, so stored answers and budgets are unchanged. Same rules:
 * 24 hours; another body with the same key is 422 `idempotency-key-reused`; a retry while the first runs is 409
 * `idempotency-in-progress`; only 2xx answers are kept; a spent workspace budget is 429 `idempotency-budget-exceeded`.
 * Call inside the store's workspace.
 */
final class StoreApiIdempotency
{
    public const TTL_SECONDS = KeyIdempotency::TTL_SECONDS;

    public function __construct(private readonly KeyIdempotency $idempotency) {}

    /** @param Closure(): JsonResponse $run */
    public function run(Request $request, string $storeId, Closure $run): JsonResponse
    {
        return $this->idempotency->run($request, 'commerce:store-api:idem:', $storeId, 'store-api', $run,
            'Send an Idempotency-Key header, the same on retries of one order.');
    }
}
