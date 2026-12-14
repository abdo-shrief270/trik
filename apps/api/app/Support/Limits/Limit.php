<?php

declare(strict_types=1);

namespace App\Support\Limits;

/**
 * The per-account limits staff can override in Trik HQ (#424). The default and the ceiling come from config
 * `trik.limits.<key>`; the effective value for one workspace or organization comes from AccountLimits. 0 turns the
 * thing off. Lowering a limit below what an account already uses removes nothing: only new things are refused.
 */
enum Limit: string
{
    case MaxWorkspacesPerOrganization = 'max_workspaces_per_organization';
    case MaxOpenInvitations = 'max_open_invitations';
    case BroadcastDailyCap = 'broadcast_daily_cap';

    /** The highest value anyone can set, whatever their permissions. */
    public const int MAX = 1_000_000;

    public function scope(): LimitScope
    {
        return match ($this) {
            self::MaxWorkspacesPerOrganization => LimitScope::Organization,
            self::MaxOpenInvitations, self::BroadcastDailyCap => LimitScope::Workspace,
        };
    }

    /** What applies without an override. */
    public function default(): int
    {
        return max(0, (int) config("trik.limits.{$this->value}.default", 0));
    }

    /** The highest override staff can set without platform.limits.above_ceiling. */
    public function ceiling(): int
    {
        return max(0, (int) config("trik.limits.{$this->value}.ceiling", 0));
    }

    /** @return list<self> the limits of one scope, in declaration order */
    public static function forScope(LimitScope $scope): array
    {
        return array_values(array_filter(self::cases(), fn (self $limit): bool => $limit->scope() === $scope));
    }
}
