<?php

declare(strict_types=1);

namespace Modules\Platform\Infrastructure;

use App\Support\Authorization\PermissionRegistry;
use Illuminate\Auth\Access\Response;
use Modules\Platform\Application\StaffContext;
use Modules\Platform\Domain\PlatformRole;

/**
 * Gate::before for `platform.*` abilities: answered from the staff role the `platform` middleware set for this
 * request (ADR 0013 §2). Never from workspace or organization roles. Resolved with app() (Octane).
 */
final class PlatformGate
{
    public static function registry(): PermissionRegistry
    {
        $registry = new PermissionRegistry;
        $registry->register('Platform', PlatformRole::PERMISSIONS);

        return $registry;
    }

    public function before(string $ability): ?Response
    {
        if (! str_starts_with($ability, 'platform.')) {
            return null;
        }

        $role = app(StaffContext::class)->role();

        if ($role !== null && self::registry()->allows($role->grants(), $ability)) {
            return Response::allow();
        }

        return Response::deny("Your platform role doesn't include {$ability}.", 'missing-permission');
    }
}
