<?php

declare(strict_types=1);

use App\Support\Sharding\Catalog;
use Illuminate\Http\Client\Request;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Modules\Platform\Application\Alerts\AlertSources;
use Modules\Platform\Application\Alerts\GoServicesSource;
use Modules\Platform\Application\PlatformAlerts;
use Modules\Platform\Application\SystemHealth;
use Modules\Platform\Infrastructure\Notifications\PlatformAlertNotice;

/*
 * `go.*`: Redpanda and the Go services in Trik HQ › Health and the platform alerts (docs/runbooks/go-services.md), from their metrics.
 */

beforeEach(function (): void {
    $this->travelTo('2026-12-25 10:00:00');
    Notification::fake();
    config(['trik.alerts.go.enabled' => true]);
    app()->instance(AlertSources::class, new AlertSources([app(GoServicesSource::class)]));
    $this->go = new ArrayObject([
        // topic => [end, finished]
        'trik.whatsapp.deliveries' => [100, 100], 'trik.whatsapp.statuses' => [300, 300], 'trik.whatsapp.sends' => [10, 10],
        'dead' => 0, 'free' => 100e9, 'refusing' => 0, 'refused' => 0, 'writer_retries' => 0, 'dispatcher_errors' => 0, 'down' => [],
    ]);
    Http::fake(function (Request $r) {
        $go = $this->go;
        $host = (string) parse_url($r->url(), PHP_URL_HOST);
        if (in_array($host, $go['down'], true)) {
            return Http::failedConnection();
        }
        $groups = ['trik.whatsapp.deliveries' => 'message-writer', 'trik.whatsapp.statuses' => 'message-writer-statuses', 'trik.whatsapp.sends' => 'trik-dispatcher'];

        return Http::response("# HELP x\n".match ($host) {
            'webhook-intake' => "trik_intake_answers_total{answer=\"accepted\"} 900\ntrik_intake_answers_total{answer=\"not_stored\"} {$go['refused']}\n",
            'message-writer' => $go['writer_retries'] > 0 ? "trik_writer_retries_total{lane=\"messages\",what=\"postgres\"} {$go['writer_retries']}\n" : '',
            'dispatcher' => "trik_dispatcher_database_errors_total{call=\"begin\"} {$go['dispatcher_errors']}\n",
            'redpanda' => implode('', array_map(function (string $topic, string $group) use ($go): string {
                [$end, $done] = $go[$topic];

                // two partitions; nothing was ever finished on the second one while it is empty
                return "redpanda_kafka_max_offset{redpanda_namespace=\"kafka\",redpanda_partition=\"0\",redpanda_topic=\"{$topic}\",shard=\"0\"} {$end}.000000\n"
                    ."redpanda_kafka_max_offset{redpanda_namespace=\"kafka\",redpanda_partition=\"1\",redpanda_topic=\"{$topic}\",shard=\"0\"} 0.000000\n"
                    ."redpanda_kafka_consumer_group_committed_offset{redpanda_group=\"{$group}\",redpanda_partition=\"0\",redpanda_topic=\"{$topic}\",shard=\"0\"} {$done}.000000\n";
            }, array_keys($groups), $groups))
                ."redpanda_kafka_max_offset{redpanda_namespace=\"kafka\",redpanda_partition=\"0\",redpanda_topic=\"trik.whatsapp.deliveries.dead\",shard=\"0\"} {$go['dead']}\n"
                ."redpanda_storage_disk_free_bytes{} {$go['free']}\nredpanda_storage_disk_free_space_alert{} {$go['refusing']}\n",
            default => throw new LogicException($host),
        });
    });
    $this->watch = function (int $minutes = 0): array {
        $this->travel($minutes)->minutes();
        expect(Artisan::call('platform:watch'))->toBe(0);

        return Catalog::table('platform_alerts')->pluck('state', 'key')->all();
    };
});

it('asks nothing and has no keys where the Go services do not run', function (): void {
    config(['trik.alerts.go.enabled' => false]);
    expect(($this->watch)())->toBe([])
        ->and(array_column(app(SystemHealth::class)->snapshot()['queues'], 'name'))->not->toContain('redpanda:messages');
    Http::assertNothingSent();
});

it('is quiet while everything moves', function (): void {
    ($this->watch)();
    $this->go['trik.whatsapp.deliveries'] = [150, 140]; // ten on their way
    foreach (($this->watch)(1) as $key => $state) {
        expect($state)->toBe('ok', $key);
    }
    $rows = collect(app(SystemHealth::class)->snapshot()['queues'])->keyBy('name');
    expect($rows['redpanda:messages'])->toMatchArray(['pending' => 10, 'oldest_pending_at' => null, 'failed' => 0])->and($rows)->toHaveKeys(['redpanda:statuses', 'redpanda:campaigns']);
});

it('says when a lane stops, few records or many, and when it catches up', function (array $stuck): void {
    ($this->watch)();
    $this->go['trik.whatsapp.deliveries'] = $stuck;
    expect(($this->watch)(1)['go.waiting.messages'])->toBe('ok');
    ($this->watch)(1);
    expect(($this->watch)(2)['go.waiting.messages'])->toBe('warn')
        ->and(($this->watch)(3))->toMatchArray(['go.waiting.messages' => 'alert', 'go.waiting.statuses' => 'ok', 'go.down' => 'ok']);
    $row = collect(app(SystemHealth::class)->snapshot()['queues'])->firstWhere('name', 'redpanda:messages');
    expect($row['pending'])->toBe($stuck[0] - $stuck[1])->and($row['oldest_pending_at'])->not->toBeNull();
    $this->go['trik.whatsapp.deliveries'] = [$stuck[0], $stuck[0]];
    expect(($this->watch)(61)['go.waiting.messages'])->toBe('ok');
})->with(['three records nobody takes' => [[103, 100]], 'a backlog' => [[90_100, 100]]]);

it('lets a paused number keep its campaign batch longer than a customer may wait', function (): void {
    ($this->watch)();
    $this->go['trik.whatsapp.sends'] = [11, 10];
    ($this->watch)(1);
    ($this->watch)(1);
    expect(($this->watch)(5)['go.waiting.campaigns'])->toBe('warn')->and(($this->watch)(5)['go.waiting.campaigns'])->toBe('alert');
});

it('warns at once about a service that does not answer and alerts after three minutes', function (): void {
    ($this->watch)();
    $this->go['down'] = ['message-writer'];
    expect(($this->watch)(1)['go.down'])->toBe('warn')->and(($this->watch)(2)['go.down'])->toBe('warn')->and(($this->watch)(1)['go.down'])->toBe('alert');
    $alerts = collect(app(PlatformAlerts::class)->snapshot())->keyBy('key');
    expect($alerts['go.down']['reading'])->toMatchArray(['services' => ['message-writer'], 'behind_seconds' => 180])
        ->and($alerts['go.down'])->toMatchArray(['family' => 'go', 'subject' => 'down'])
        ->and($alerts['go.retries']['state'])->toBe('unknown'); // nobody could be asked
});

it('knows nothing of the lanes, and says so, without Redpanda', function (): void {
    $this->go['down'] = ['redpanda'];
    ($this->watch)();
    $alerts = collect(app(PlatformAlerts::class)->snapshot())->keyBy('key');
    expect($alerts['go.down']['state'])->toBe('warn')->and($alerts['go.waiting.messages']['state'])->toBe('unknown')->and($alerts['go.disk']['state'])->toBe('unknown');
});

it('alerts for a record put aside, once, for a day', function (): void {
    ($this->watch)();
    $this->go['dead'] = 2;
    expect(($this->watch)(1)['go.dead'])->toBe('alert');
    expect(collect(app(PlatformAlerts::class)->snapshot())->firstWhere('key', 'go.dead')['reading'])->toBe(['topics' => ['trik.whatsapp.deliveries'], 'count' => 2]);
    expect(($this->watch)(60)['go.dead'])->toBe('alert')->and(($this->watch)(23 * 60)['go.dead'])->toBe('ok');
    $this->go['dead'] = 3;
    expect(($this->watch)(1)['go.dead'])->toBe('alert');
});

it('counts refused deliveries since the last run, also after a restart', function (): void {
    $this->go['refused'] = 5000; // from before anybody watched
    expect(($this->watch)()['go.refused'])->toBe('ok');
    $this->go['refused'] = 5003;
    expect(($this->watch)(1)['go.refused'])->toBe('warn');
    $this->go['refused'] = 25; // a new process counts from 0
    expect(($this->watch)(1)['go.refused'])->toBe('alert');
});

it('alerts for retries without end, not for one', function (): void {
    ($this->watch)();
    $this->go['writer_retries'] = 1;
    expect(($this->watch)(1)['go.retries'])->toBe('ok')->and(($this->watch)(1)['go.retries'])->toBe('ok');
    for ($i = 0; $i < 6; $i++) {
        $this->go['writer_retries'] += 12;
        $state = ($this->watch)(1)['go.retries'];
    }
    expect($state)->toBe('alert');
});

it('alerts before Redpanda refuses for want of room', function (float $free, int $refusing, string $state): void {
    $this->go['free'] = $free;
    $this->go['refusing'] = $refusing;
    expect(($this->watch)()['go.disk'])->toBe($state);
})->with([[60e9, 0, 'ok'], [40e9, 0, 'warn'], [30e9, 0, 'alert'], [60e9, 2, 'alert']]);

it('mails each of them in both languages, with the runbook', function (): void {
    $readings = [
        'go.down' => ['services' => ['dispatcher'], 'seconds' => 200], 'go.waiting.messages' => ['pending' => 3, 'seconds' => 320], 'go.waiting.statuses' => ['pending' => 3, 'seconds' => 320],
        'go.waiting.campaigns' => ['pending' => 3, 'seconds' => 320], 'go.dead' => ['count' => 1, 'topics' => ['trik.whatsapp.sends' => ['count' => 1]]],
        'go.refused' => ['count' => 40], 'go.retries' => ['services' => ['message-writer'], 'seconds' => 320], 'go.disk' => ['free_bytes' => 3e10, 'min_bytes' => 2e10],
    ];
    expect(array_keys($readings))->toEqualCanonicalizing(app(GoServicesSource::class)->keys());
    foreach ($readings as $key => $reading) {
        foreach (['en', 'ar'] as $locale) {
            app()->setLocale($locale);
            $mail = (new PlatformAlertNotice('opened', $key, '2026-12-25T10:00:00Z', $reading))->toMail(new AnonymousNotifiable);
            $html = (string) $mail->render();
            expect($mail->subject)->not->toContain('platform::')->and($html)->not->toContain('platform::')->toContain('go-services.md');
        }
    }
});
