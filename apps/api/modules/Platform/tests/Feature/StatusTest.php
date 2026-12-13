<?php

declare(strict_types=1);

use App\Support\Sharding\Catalog;
use App\Support\Sharding\ShardMirror;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Modules\Platform\Domain\PlatformRole;
use Modules\WhatsApp\Application\ConnectNumber;
use Modules\WhatsApp\Domain\Provider;
use Modules\WhatsApp\Infrastructure\Models\WhatsAppNumber;

require_once __DIR__.'/../PlatformHelpers.php';

beforeEach(function (): void {
    config(['services.centrifugo.url' => null]);
    $this->staffMember = paUser(PlatformRole::Engineer);
    $this->engineer = paSignIn($this->staffMember);
    $this->seller = ownerWithWorkspace('Laila Store');
    $this->number = app(TenantContext::class)->run($this->seller['workspace'], fn (): WhatsAppNumber => app(ConnectNumber::class)->handle(Provider::Fake, 'PNID-S', ['api_key' => 'k']));
});

/** The public document, fresh (the 30 s cache is dropped). */
function statusNow(): array
{
    Cache::forget('status-page');
    app('auth')->forgetGuards();

    return test()->flushHeaders()->getJson('/v1/status')->assertOk()->json('data');
}

function stateOf(array $status, string $component): string
{
    return collect($status['components'])->firstWhere('key', $component)['state'];
}

function waitingDelivery(string $ws, string $numberId, int $minutesOld): void
{
    inWs($ws, fn () => DB::table('whatsapp_webhook_events')->insert([
        'id' => (string) Str::uuid7(), 'workspace_id' => $ws, 'number_id' => $numberId, 'provider' => 'fake',
        'payload' => '{}', 'attempts' => 1, 'created_at' => now()->subMinutes($minutesOld),
    ]));
}

function outgoing(string $ws, string $numberId, int $sent, int $failed): void
{
    inWs($ws, function () use ($ws, $numberId, $sent, $failed): void {
        foreach (range(1, $sent) as $i) {
            DB::table('whatsapp_messages')->insert([
                'id' => (string) Str::uuid7(), 'workspace_id' => $ws, 'number_id' => $numberId, 'direction' => 'out', 'contact_phone' => '201012345678',
                'type' => 'text', 'body' => '{}', 'status' => $i <= $failed ? 'failed' : 'delivered', 'attempts' => 1, 'created_at' => now()->subMinutes(2), 'updated_at' => now(),
            ]);
        }
    });
}

describe('the public status (#440)', function (): void {
    it('answers anyone, cached 30 seconds, with every component operational when all is well', function (): void {
        $res = test()->flushHeaders()->getJson('/v1/status')->assertOk();
        expect($res->headers->get('Cache-Control'))->toContain('public')->toContain('max-age=30');
        $s = $res->json('data');
        expect($s['overall'])->toBe('operational')
            ->and(collect($s['components'])->pluck('key')->all())->toBe(['website', 'web_app', 'api', 'whatsapp_receiving', 'whatsapp_sending', 'store_sync', 'realtime', 'email'])
            ->and(collect($s['components'])->pluck('state')->unique()->all())->toBe(['operational'])
            ->and($s['incidents'])->toBe([]);
    });

    it('computes states from the signals of real workspaces only', function (): void {
        // a lab workspace's trouble never shows
        $lab = ownerWithWorkspace('Lab');
        Catalog::table('workspaces')->where('id', $lab['workspace'])->update(['sandbox' => true]);
        app(ShardMirror::class)->workspace($lab['workspace']); // as SandboxWorkspaces does
        $labNumber = app(TenantContext::class)->run($lab['workspace'], fn (): WhatsAppNumber => app(ConnectNumber::class)->handle(Provider::Fake, 'PNID-LAB', ['api_key' => 'k']));
        waitingDelivery($lab['workspace'], $labNumber->id, 30);
        outgoing($lab['workspace'], $labNumber->id, 20, 20);
        expect(statusNow()['overall'])->toBe('operational');

        waitingDelivery($this->seller['workspace'], $this->number->id, 3);
        expect(stateOf(statusNow(), 'whatsapp_receiving'))->toBe('degraded');
        waitingDelivery($this->seller['workspace'], $this->number->id, 15);
        expect(stateOf($s = statusNow(), 'whatsapp_receiving'))->toBe('outage')->and($s['overall'])->toBe('outage');

        outgoing($this->seller['workspace'], $this->number->id, 20, 3); // 15% failing
        expect(stateOf(statusNow(), 'whatsapp_sending'))->toBe('degraded');

        Catalog::table('failed_jobs')->insert(['uuid' => (string) Str::uuid(), 'connection' => 'redis', 'queue' => 'default', 'exception' => 'Swift: 550 relay denied smtp.internal',
            'payload' => json_encode(['displayName' => 'X', 'data' => ['commandName' => 'Illuminate\\Notifications\\SendQueuedNotifications']]), 'failed_at' => now()]);
        expect(stateOf(statusNow(), 'email'))->toBe('degraded');

        config(['services.centrifugo.url' => 'http://centrifugo:8000']);
        Http::fake(['centrifugo:8000/*' => Http::response('', 503)]);
        expect(stateOf($s = statusNow(), 'realtime'))->toBe('outage');

        // never internals
        expect(json_encode($s))->not->toContain('smtp')->not->toContain('centrifugo:8000')->not->toContain('Laila')->not->toContain('201012345678');
    });

    it('reads email trouble from the last hour\'s newest failures only, and from any payload', function (): void {
        $mail = fn (int $minutesAgo, string $command = 'Illuminate\\Notifications\\SendQueuedNotifications') => Catalog::table('failed_jobs')->insert([
            'uuid' => (string) Str::uuid(), 'connection' => 'redis', 'queue' => 'default', 'exception' => 'x', 'failed_at' => now()->subMinutes($minutesAgo),
            // a serialized protected property (\u0000*\u0000), which a jsonb cast refuses
            'payload' => json_encode(['displayName' => 'X', 'data' => ['commandName' => $command, 'command' => 'O:1:"A":1:{s:4:"'."\0*\0".'n";i:1;}']]),
        ]);
        $mail(120); // two hours ago
        $mail(5, 'Modules\\WhatsApp\\Application\\Jobs\\SendOutgoingMessage'); // not mail
        expect(stateOf(statusNow(), 'email'))->toBe('operational');

        $mail(5);
        expect(stateOf(statusNow(), 'email'))->toBe('degraded');
    });

    it('shows incidents and maintenance staff publish, in both languages, and only ever makes states worse', function (): void {
        $id = paAs($this->engineer)->postJson('/v1/admin/status/incidents', [
            'kind' => 'incident', 'status' => 'investigating', 'impact' => 'major', 'components' => ['whatsapp_sending'],
            'title_ar' => 'تأخير في إرسال رسائل واتساب', 'title_en' => 'Delays sending WhatsApp messages',
            'body_ar' => 'بندوّر على السبب.', 'body_en' => 'We are looking into it.',
        ])->assertCreated()->assertJsonPath('data.updates.0.status', 'investigating')->json('data.id');

        $s = statusNow();
        expect(stateOf($s, 'whatsapp_sending'))->toBe('outage')->and($s['overall'])->toBe('outage')
            ->and($s['incidents'][0]['title'])->toBe(['ar' => 'تأخير في إرسال رسائل واتساب', 'en' => 'Delays sending WhatsApp messages'])
            ->and(json_encode($s))->not->toContain($this->staffMember['user']->email); // who wrote it stays in Trik HQ

        paAs($this->engineer)->postJson("/v1/admin/status/incidents/{$id}/updates", ['status' => 'scheduled', 'body_ar' => 'xxx', 'body_en' => 'xxx'])
            ->assertUnprocessable()->assertJsonValidationErrors('status'); // not an incident status
        paAs($this->engineer)->postJson("/v1/admin/status/incidents/{$id}/updates", ['status' => 'monitoring', 'impact' => 'minor', 'body_ar' => 'اتصلح، بنراقب.', 'body_en' => 'Fixed; monitoring.'])->assertOk();
        expect(stateOf(statusNow(), 'whatsapp_sending'))->toBe('degraded');
        paAs($this->engineer)->postJson("/v1/admin/status/incidents/{$id}/updates", ['status' => 'resolved', 'body_ar' => 'اتحلت.', 'body_en' => 'Resolved.'])->assertOk();
        $s = statusNow();
        expect(stateOf($s, 'whatsapp_sending'))->toBe('operational')
            ->and($s['incidents'][0])->toMatchArray(['status' => 'resolved'])->and($s['incidents'][0]['updates'])->toHaveCount(3);
        paAs($this->engineer)->postJson("/v1/admin/status/incidents/{$id}/updates", ['status' => 'resolved', 'body_ar' => 'xxx', 'body_en' => 'xxx'])
            ->assertStatus(409)->assertJsonPath('code', 'incident-closed');

        // planned maintenance: needs a window; shows as maintenance while it runs
        $m = ['kind' => 'maintenance', 'status' => 'scheduled', 'impact' => 'minor', 'components' => ['api', 'web_app'],
            'title_ar' => 'صيانة قاعدة البيانات', 'title_en' => 'Database maintenance', 'body_ar' => 'من ٢ لـ ٣ الفجر.', 'body_en' => '02:00 to 03:00.'];
        paAs($this->engineer)->postJson('/v1/admin/status/incidents', $m)->assertUnprocessable()->assertJsonValidationErrors('scheduled_start');
        paAs($this->engineer)->postJson('/v1/admin/status/incidents', [...$m, 'scheduled_start' => now()->addHour()->toIso8601String(), 'scheduled_end' => now()->addHours(2)->toIso8601String()])->assertCreated();
        expect(stateOf(statusNow(), 'api'))->toBe('operational');
        $this->travel(61)->minutes();
        expect(stateOf($s = statusNow(), 'api'))->toBe('maintenance')->and($s['overall'])->toBe('maintenance');
        $this->travel(2)->hours();
        expect(stateOf(statusNow(), 'api'))->toBe('operational');

        expect(Catalog::table('platform_audit_events')->where('action', 'like', 'status.%')->count())->toBe(4);
    });

    it('needs platform.maintenance.manage and a fresh code to publish', function (): void {
        $support = paSignIn(paUser(PlatformRole::Support));
        paAs($support)->getJson('/v1/admin/status/incidents')->assertForbidden();
        paAs($this->engineer)->getJson('/v1/admin/status/incidents')->assertOk()->assertJsonPath('computed.api', 'operational');
        $this->travel(11)->minutes();
        paAs($this->engineer)->postJson('/v1/admin/status/incidents', ['kind' => 'incident'])->assertUnauthorized()->assertJsonPath('code', 'step-up-required');
    });
});
