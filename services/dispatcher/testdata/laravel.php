<?php

/*
 * Laravel's side of the tests with both, over HTTP so that the test needs no PHP of its own. From apps/api:
 *   php -S 127.0.0.1:18090 ../../services/dispatcher/testdata/laravel.php
 * with the test database in DB_*, REDPANDA_PROXY_URL, the test's APP_KEY (dispatchtest.Key), QUEUE_CONNECTION=null and
 * CACHE_STORE=file. Never against a real database: it makes a workspace and sends its campaign to the address it is given.
 */

declare(strict_types=1);

use App\Support\Features\Features;
use App\Support\Tenancy\TenantContext;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\WhatsApp\Application\AcceptWebhook;
use Modules\WhatsApp\Application\Jobs\ApplyEarlyStatuses;
use Modules\WhatsApp\Application\Jobs\DrainBroadcast;
use Modules\WhatsApp\Application\Jobs\ProcessWebhookEvents;
use Modules\WhatsApp\Application\ProviderRegistry;
use Modules\WhatsApp\Application\SendBroadcast;
use Modules\WhatsApp\Domain\Messages\TemplateMessage;
use Modules\WhatsApp\Domain\PhoneNumber;
use Modules\WhatsApp\Domain\Provider;
use Modules\WhatsApp\Infrastructure\Models\WhatsAppNumber;
use Modules\WhatsApp\Tests\Fixtures\CloudApi;
use Modules\Workspaces\Application\CreateWorkspace;
use Modules\Identity\Infrastructure\Models\User;

chdir(getcwd());
require getcwd().'/vendor/autoload.php';
$app = require getcwd().'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if ($app->isProduction()) {
    http_response_code(403);
    exit;
}
header('Content-Type: application/json');
$in = $_GET;
$in['workspace'] ??= null;
config([
    'whatsapp.providers.meta_cloud.graph_url' => $in['graph'] ?? 'http://127.0.0.1:1',
    'whatsapp.default_messages_per_second' => (int) ($in['rate'] ?? 80),
    'whatsapp.dispatch_window_seconds' => (int) ($in['window'] ?? 20),
    'whatsapp.broadcast_run_seconds' => (int) ($in['seconds'] ?? 30),
    'trik.outbox.redpanda.topic_prefix' => $in['prefix'] ?? 'trik.',
    'trik.features.go_dispatcher' => ($in['on'] ?? '1') === '1' ? 'all' : 'none',
]);
$template = new TemplateMessage('summer_sale', 'ar', [['type' => 'body', 'parameters' => [['type' => 'text', 'text' => 'خصم 20%']]]]);

$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if ($path === '/campaign') {
    $workspace = $app->make(CreateWorkspace::class)->forUser('dispatcher test', User::factory()->create()->id)->id;
    echo json_encode($app->make(TenantContext::class)->run($workspace, function () use ($in, $template, $workspace): array {
        config(['trik.limits.broadcast_daily_cap.default' => 10_000_000]);
        $number = WhatsAppNumber::query()->forceCreate(['id' => (string) Str::uuid7(), 'provider' => Provider::MetaCloud, 'external_id' => $external = (string) random_int(10 ** 14, 10 ** 15), 'waba_id' => '1',
            'credentials' => ['access_token' => $in['token'] ?? 't'], 'status' => 'active']);
        $broadcast = (string) Str::uuid7();
        $from = random_int(10 ** 9, 9 * 10 ** 9);
        (new ReflectionMethod(SendBroadcast::class, 'stream'))->invoke(app(SendBroadcast::class), $number->id, $broadcast, $template,
            (function () use ($in, $from) { foreach (array_chunk(range(1, (int) $in['sends']), 5000) as $part) { yield array_map(fn (int $i): string => '20'.($from + $i), $part); } })());

        return ['workspace' => $workspace, 'number' => $number->id, 'external' => $external, 'broadcast' => $broadcast];
    }));

    return;
}

// Meta's statuses, one delivery each ([[id, status], ...]), applied at once; then what the job for the early ones does
if (in_array($path, ['/statuses', '/early'], true)) {
    $app->make(TenantContext::class)->run($in['workspace'], function () use ($app, $in, $path): void {
        foreach ($path === '/statuses' ? json_decode((string) file_get_contents('php://input'), true, flags: JSON_THROW_ON_ERROR) : [] as [$id, $status]) {
            $app->make(AcceptWebhook::class)->handle($in['number'], Provider::MetaCloud, CloudApi::status($id, $status, timestamp: time()));
        }
        $app->call([$path === '/early' ? new ApplyEarlyStatuses($in['workspace'], all: true) : new ProcessWebhookEvents($in['workspace']), 'handle']);
    });
    echo '{}';

    return;
}

// one run of a drain job, as a queue worker does it
Features::invalidate($in['workspace']);
$began = hrtime(true);
$app->make(TenantContext::class)->run($in['workspace'], fn () => (new DrainBroadcast($in['number'], $in['broadcast'], $template))->handle($app->make(ProviderRegistry::class)));
echo json_encode(['ms' => intdiv(hrtime(true) - $began, 1_000_000), 'mb' => intdiv(memory_get_peak_usage(true), 1 << 20)]);
