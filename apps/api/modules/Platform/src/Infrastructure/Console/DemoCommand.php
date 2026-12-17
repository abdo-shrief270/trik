<?php

declare(strict_types=1);

namespace Modules\Platform\Infrastructure\Console;

use App\Support\Realtime\NullRealtime;
use App\Support\Realtime\Realtime;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Config;
use Modules\Platform\Application\Demo\DemoDataset;
use Modules\Platform\Application\Demo\DemoGuard;

/**
 * Creates (or, with --fresh, recreates) the demo dataset: a demo organisation with two lab workspaces, people, about
 * 150 orders, conversations, consents, campaigns and, when asked for, an HQ demo account. Never runs in production;
 * sends nothing.
 *
 *   php artisan trik:demo                 create it, or say it exists (safe to run again); also `trik:seed-demo`
 *   php artisan trik:demo --fresh         delete the demo data (and only that), then create it again
 *   php artisan trik:demo --with-hq       also an HQ owner account (two-step sign-in)
 *   php artisan trik:demo --password=…    use this password instead of a random one
 *
 * No credential is fixed or written in the repository: the password is random unless given, the HQ authenticator
 * secret is always random, and both are printed once, when the demo is created. Anyone who can read this public
 * repository must not be able to sign in to a demo that runs on a reachable server.
 */
final class DemoCommand extends Command
{
    protected $signature = 'trik:demo {--fresh : Delete the demo data first, then create it again} {--with-hq : Also create an HQ owner account (staff, two-step sign-in)} {--password= : The password for the demo accounts (at least 12 characters; random when omitted)} {--i-know-this-is-not-production : Allow an environment other than local, testing or demo, or a remote database}';

    /** `trik:seed-demo` (#93) is the same command. */
    protected $aliases = ['trik:seed-demo'];

    protected $description = 'Create a demo organisation with realistic data (two workspaces, orders, inbox, campaigns, HQ login)';

    public function handle(): int
    {
        $host = (string) config('database.connections.'.config('database.default').'.host', '');
        $refusal = DemoGuard::refusal(
            (string) config('app.env'), $host, (bool) $this->option(DemoGuard::ACKNOWLEDGE), (string) config('app.url'), (string) config('session.domain'),
        );
        if ($refusal !== null) {
            $this->components->error($refusal);

            return self::FAILURE;
        }

        // nothing leaves this process: no mail, no queued jobs (the lab provider would not send them anyway), no live updates
        Config::set(['mail.default' => 'array', 'queue.connections.null' => ['driver' => 'null'], 'queue.default' => 'null']);
        $this->laravel->instance(Realtime::class, new NullRealtime);

        $dataset = $this->laravel->make(DemoDataset::class);

        try {
            $password = $this->option('password');
            $result = $dataset->run((bool) $this->option('fresh'), is_string($password) && $password !== '' ? $password : null, (bool) $this->option('with-hq'));
        } catch (\RuntimeException $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        $this->components->info($result['created'] ? 'Demo data created.' : 'The demo data already exists (use --fresh to recreate it).');
        $rows = [];
        foreach ($result['workspaces'] as $w) {
            $campaigns = [];
            foreach ($w['campaigns'] as $status => $n) {
                $campaigns[] = "{$n} {$status}";
            }
            $rows[] = [$w['name'], $w['shard'], $w['orders'], $w['conversations'], $w['messages'], $w['contacts'], implode(', ', $campaigns), $w['stop_requests']];
        }
        $this->table(['Workspace', 'Shard', 'Orders', 'Conversations', 'Messages', 'Contacts', 'Campaigns', 'STOP'], $rows);
        foreach ($result['workspaces'] as $w) {
            $this->line(sprintf('  %s: stages %s; risk low %d, medium %d, high %d; %d low-confidence addresses', $w['name'], json_encode($w['by_stage']), $w['risk']['low'], $w['risk']['medium'], $w['risk']['high'], $w['low_confidence_addresses']));
        }

        $emails = DemoDataset::emails();
        $this->newLine();
        $credentials = $result['credentials'];
        if ($credentials === null) {
            $this->line('Sign in with '.$emails['owner'].', '.$emails['admin'].' or '.$emails['agent'].' and the password printed when the demo was created.');
            $this->line('It is not stored anywhere readable: lost it? Run with --fresh (and --with-hq for an HQ account) to recreate the demo with new logins.');
        } else {
            $this->line('Sign in (password for every account, shown only now: <info>'.$credentials['password'].'</info>)');
            $rows = [
                ['Seller app (http://localhost:3000)', $emails['owner'], 'owner of both workspaces'],
                ['Seller app', $emails['admin'], 'admin'],
                ['Seller app', $emails['agent'], 'agent'],
            ];
            if ($credentials['staff_secret'] !== null) {
                $rows[] = ['HQ app (http://localhost:3200)', $emails['staff'], 'HQ owner (needs a code, below)'];
            }
            $this->table(['Where', 'Email', 'Role'], $rows);
            if ($credentials['staff_secret'] !== null) {
                $this->line('HQ authenticator secret, shown only now: <info>'.$credentials['staff_secret'].'</info> (add it to any authenticator app); a code valid now: <info>'.DemoDataset::staffCode($credentials['staff_secret']).'</info>');
            } else {
                $this->line('No HQ account: add --with-hq (with --fresh on an existing demo) for one.');
            }
        }
        $this->line('Both workspaces are System Lab workspaces on the lab WhatsApp provider: nothing is sent to anyone. In HQ, tick "Include System Lab workspaces" on the Workspaces page to see them.');

        return self::SUCCESS;
    }
}
