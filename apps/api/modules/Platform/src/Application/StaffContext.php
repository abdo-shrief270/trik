<?php

declare(strict_types=1);

namespace Modules\Platform\Application;

use Modules\Platform\Domain\PlatformRole;

/**
 * The staff member behind the current admin request, set by the `platform` middleware. Scoped per request (Octane:
 * resolve it with app(), never a provider's $this->app).
 */
final class StaffContext
{
    private ?string $userId = null;

    private ?PlatformRole $role = null;

    private ?string $email = null;

    private ?int $tokenId = null;

    public function set(string $userId, PlatformRole $role, string $email, ?int $tokenId): void
    {
        [$this->userId, $this->role, $this->email, $this->tokenId] = [$userId, $role, $email, $tokenId];
    }

    public function userId(): ?string
    {
        return $this->userId;
    }

    public function role(): ?PlatformRole
    {
        return $this->role;
    }

    public function email(): ?string
    {
        return $this->email;
    }

    public function tokenId(): ?int
    {
        return $this->tokenId;
    }
}
