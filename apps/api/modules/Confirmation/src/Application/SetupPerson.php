<?php

declare(strict_types=1);

namespace Modules\Confirmation\Application;

/** Whose email and two-step sign-in the checklist is about: the member who looks, or in Trik HQ the workspace's owner. */
final readonly class SetupPerson
{
    public function __construct(public ?string $emailVerifiedAt, public ?string $twoFactorAt) {}
}
