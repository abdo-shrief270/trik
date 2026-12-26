<?php

/*
 * What the load test works with, made through Laravel's own code (docs/runbooks/load-test.md). In the API's container:
 *   php /load/seed.php make  <numbers> <sends per number> <run>   workspaces, numbers and campaigns that wait; prints the numbers as JSON
 *   php /load/seed.php start <run>                               the campaigns begin
 *   php /load/seed.php tick <run>                                those whose counters stand still go on (CampaignProgress, every minute)
 *   php /load/seed.php stop <run>                                what isn't sent yet is cancelled
 * Only for a test server: it refuses without LOAD_TEST=yes in the environment, and where a workspace or a person is that it didn't make.
 */

declare(strict_types=1);

use App\Support\Tenancy\TenantContext;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Modules\Campaigns\Application\CampaignProgress;
use Modules\Developer\Infrastructure\Models\WebhookSubscription;
use Modules\Identity\Infrastructure\Models\User;
use Modules\WhatsApp\Application\CancelBroadcast;
use Modules\WhatsApp\Application\SendBroadcast;
use Modules\WhatsApp\Domain\Messages\TemplateMessage;
use Modules\WhatsApp\Domain\Provider;
use Modules\WhatsApp\Infrastructure\Models\WhatsAppNumber;
use Modules\Workspaces\Application\CreateWorkspace;

chdir('/app');
require '/app/vendor/autoload.php';
$app = require '/app/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$refuse = function (string $why): never {
    fwrite(STDERR, "Refused: {$why}. This is only for a test server.\n");
    exit(3);
};
if (getenv('LOAD_TEST') !== 'yes') {
    $refuse('LOAD_TEST is not set');
}
if (preg_match('/trik\.chat|trikhq\.cloud/', config('app.url').config('whatsapp.webhook_base_url', '')) === 1) {
    $refuse('its address is Trik\'s real one');
}
$strangers = DB::table('workspaces')->where('name', 'not like', 'Load test %')->count() + DB::table('users')->where('email', 'not like', '%@load.test')->count();
if ($strangers > 0) {
    $refuse("{$strangers} workspaces or people in the database are not this test's");
}

[, $what] = $argv;
$context = $app->make(TenantContext::class);
$template = new TemplateMessage('load_test', 'ar', [['type' => 'body', 'parameters' => [['type' => 'text', 'text' => 'خصم 20%']]]]);

if ($what === 'make') {
    [, , $numbers, $sends, $run] = $argv;
    config(['trik.limits.broadcast_daily_cap.default' => 1_000_000_000, 'trik.limits.max_workspaces_per_organization.default' => 100_000]);
    Queue::fake(); // the campaigns wait for `start`
    $made = [];
    $owner = User::query()->firstWhere('email', 'owner@load.test') ?? User::query()->forceCreate(['id' => (string) Str::uuid7(), 'name' => 'Load test', 'email' => 'owner@load.test', 'password' => Str::random(40)]);
    foreach (range(0, (int) $numbers - 1) as $i) {
        $workspace = $app->make(CreateWorkspace::class)->forUser("Load test {$run} {$i}", (string) $owner->id)->id;
        $made[] = $context->run($workspace, function () use ($i, $sends, $template, $run): string {
            $number = WhatsAppNumber::query()->forceCreate(['id' => (string) Str::uuid7(), 'provider' => Provider::MetaCloud, 'external_id' => sprintf('77%s%04d', substr($run, -8), $i), 'waba_id' => '1',
                'credentials' => ['access_token' => 'load-test'], 'status' => 'active']);
            if ((int) $sends > 0) {
                app(SendBroadcast::class)->stream($number, (string) Str::uuid7(), $template,
                    (function () use ($sends, $i) {
                        foreach (array_chunk(range(0, (int) $sends - 1), 5000) as $part) {
                            yield array_map(fn (int $n): string => sprintf('2011%03d%05d', $i, $n), $part);
                        }
                    })());
            }

            if (getenv('REACTIONS') === 'yes') {
                WebhookSubscription::query()->create(['url' => 'https://hooks.invalid/', 'secret' => 'whsec_load', 'events' => ['message.received'], 'source' => 'app', 'active' => true]);
            }

            return $number->external_id;
        });
        fwrite(STDERR, "\rnumber ".($i + 1)." of {$numbers}");
    }
    fwrite(STDERR, "\n");
    echo json_encode($made);
} elseif (in_array($what, ['start', 'tick', 'stop'], true)) {
    foreach (DB::table('workspaces')->where('name', 'like', "Load test {$argv[2]} %")->pluck('id') as $workspace) {
        $context->run((string) $workspace, function () use ($template, $what): void {
            $broadcasts = DB::table('whatsapp_broadcast_stats')
                ->when($what === 'tick', fn ($q) => $q->where('queued', '>', 0)->where('updated_at', '<', now()->subMinutes(CampaignProgress::STALL_MINUTES)));
            foreach ($broadcasts->get(['broadcast_id', 'number_id']) as $broadcast) {
                $what === 'stop'
                    ? app(CancelBroadcast::class)->handle((string) $broadcast->broadcast_id)
                    : app(SendBroadcast::class)->resume((string) $broadcast->number_id, (string) $broadcast->broadcast_id, $template);
            }
        });
    }
}
