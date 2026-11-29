<?php

declare(strict_types=1);

namespace Modules\Platform\Infrastructure\Console;

use Illuminate\Console\Command;
use Modules\Platform\Application\StaffDirectory;
use Modules\Platform\Domain\PlatformRole;

/**
 * The only way to grant or revoke platform staff (ADR 0013 §2): on the server, as deploy.
 *
 *   php artisan trik:staff grant mona@example.com support --note="pilot support"
 *   php artisan trik:staff revoke mona@example.com
 *   php artisan trik:staff list
 */
final class StaffCommand extends Command
{
    protected $signature = 'trik:staff {action : grant, revoke or list} {email? : the account\'s email} {role? : owner, admin, support, engineer or finance} {--note= : why} {--by= : who is granting (defaults to the server user)}';

    protected $description = 'Grant, revoke or list platform staff (the admin area). Staff need two-step sign-in on.';

    public function handle(StaffDirectory $staff): int
    {
        $by = (string) ($this->option('by') ?: ('console:'.(get_current_user() ?: 'unknown')));

        switch ($this->argument('action')) {
            case 'list':
                $rows = array_map(fn (array $s): array => [$s['email'], $s['name'], $s['role'], $s['granted_at'], $s['granted_by'], $s['note']], $staff->active());
                $this->table(['email', 'name', 'role', 'granted', 'by', 'note'], $rows);

                return self::SUCCESS;

            case 'grant':
                $email = (string) $this->argument('email');
                $role = PlatformRole::tryFrom((string) $this->argument('role'));
                if ($email === '' || $role === null) {
                    $this->error('Usage: trik:staff grant <email> <owner|admin|support|engineer|finance> [--note=…]');

                    return self::INVALID;
                }
                try {
                    $staff->grant($email, $role, $by, $this->option('note') !== null ? (string) $this->option('note') : null);
                } catch (\DomainException $e) {
                    $this->error($e->getMessage());

                    return self::FAILURE;
                }
                $this->info("{$email} is now platform {$role->value}.");

                return self::SUCCESS;

            case 'revoke':
                $email = (string) $this->argument('email');
                if (! $staff->revoke($email, $by)) {
                    $this->warn("{$email} isn't platform staff.");

                    return self::FAILURE;
                }
                $this->info("{$email} is no longer platform staff. Their admin sessions stop at their next request.");

                return self::SUCCESS;
        }

        $this->error('Action must be grant, revoke or list.');

        return self::INVALID;
    }
}
