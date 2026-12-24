<?php

declare(strict_types=1);

namespace App\Support\Commerce;

use App\Support\Http\Problem;
use Illuminate\Http\Request;

/**
 * One way a store proves who it is to the store pages API. Tag an implementation with TAG in its module's service provider:
 *
 *     $this->app->tag([StoreKeyCaller::class], StoreCallerResolver::TAG);
 *
 * The first resolver that recognises the request's credential decides; the others are not asked. It runs before any
 * workspace is active, on every request, and must check everything: the signature, the expiry, that the credential was
 * made for Trik, and that the store it names is connected (active) now, so disconnecting a store or uninstalling the
 * app ends its access at once. The middleware (StorePages' AuthenticateStore) does the rest: failed attempts per address,
 * the feature flags, a suspended workspace, the scope, the limits, and the tenant context.
 */
interface StoreCallerResolver
{
    public const string TAG = 'store-pages.callers';

    /** Is this request's credential of this resolver's kind? By its shape only: cheap, and no error. */
    public function recognises(Request $request): bool;

    /**
     * The verified caller, or null for a credential that is malformed, unknown, revoked or expired (always the same 401
     * `invalid-store-credential`, counted against the address).
     *
     * @throws Problem only for something the caller can act on
     */
    public function resolve(Request $request): ?StoreCaller;
}
