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
 * 150 orders, conversations, consents, campaigns and an HQ demo account. Never runs in production; sends nothing.
 *
 *   php artisan trik:demo            create it, or say it exists (safe to run again)
 *   php artisan trik:demo --fresh    delete the demo data (and only that), then create it again
 */
final class DemoCommand extends Command
{
    protected $signature = 'trik:demo {--fresh : Delete the demo data first, then create it again} {--i-know-this-is-not-production : Allow an environment other than local, testing or demo, or a remote database}';

    protected $description = 'Create a demo organisation with realistic data (two workspaces, orders, inbox, campaigns, HQ login)';

    public function handle(): int
    {
        $host = (string) config('database.connections.'.config('database.default').'.host', '');
        $refusal = DemoGuard::refusal((string) config('app.env'), $host, (bool) $this->option(DemoGuard::ACKNOWLEDGE));
        if ($refusal !== null) {
            $this->components->error($refusal);

            return self::FAILURE;
        }

        // nothing leaves this process: no mail, no queued jobs (the lab provider would not send them anyway), no live updates
        Config::set(['mail.default' => 'array', 'queue.connections.null' => ['driver' => 'null'], 'queue.default' => 'null']);
        $this->laravel->instance(Realtime::class, new NullRealtime);

        $dataset = $this->laravel->make(DemoDataset::class);

        try {
            $result = $dataset->run((bool) $this->option('fresh'));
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
        $this->line('Sign in (password for every account: <info>'.DemoDataset::PASSWORD.'</info>)');
        $this->table(['Where', 'Email', 'Role'], [
            ['Seller app (http://localhost:3000)', $emails['owner'], 'owner of both workspaces'],
            ['Seller app', $emails['admin'], 'admin'],
            ['Seller app', $emails['agent'], 'agent'],
            ['HQ app (http://localhost:3200)', $emails['staff'], 'HQ owner (needs a code, below)'],
        ]);
        $this->line('HQ authenticator secret: <info>'.DemoDataset::STAFF_SECRET.'</info> (add it to any authenticator app); a code valid now: <info>'.DemoDataset::staffCode().'</info>');
        $this->line('Both workspaces are System Lab workspaces on the lab WhatsApp provider: nothing is sent to anyone. In HQ, turn on "Include lab" in Workspaces to see them.');

        return self::SUCCESS;
    }
}
