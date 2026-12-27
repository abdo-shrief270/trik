<?php

declare(strict_types=1);

use App\Support\Realtime\Live;
use App\Support\Realtime\Realtime;
use App\Support\Sharding\Catalog;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Modules\Platform\Application\Jobs\TellWhatTurned;
use Modules\Platform\Domain\PlatformRole;
use Modules\WhatsApp\Application\ConnectNumber;
use Modules\WhatsApp\Domain\Provider;
use Modules\WhatsApp\Infrastructure\Models\WhatsAppNumber;
use Tests\TestCase;

require_once __DIR__.'/../PlatformHelpers.php';

beforeEach(function (): void {
    $this->engineer = paSignIn(paUser(PlatformRole::Engineer));
    $this->seller = ownerWithWorkspace('Laila Store');
    $this->other = ownerWithWorkspace('Nour');
});

function asUser(array $who): TestCase
{
    app('auth')->forgetGuards();

    return test()->flushHeaders()->withHeaders($who['headers']);
}

/** The channels that were told, HQ's own aside. @return list<string> */
function sellersHeard(RecordingRealtime $rt): array
{
    return array_values(array_filter(array_column($rt->live, 'channel'), fn (string $c): bool => ! str_starts_with($c, 'workspace:hq:')));
}

function announce(array $staff, array $extra = []): array
{
    return paAs($staff)->postJson('/v1/admin/announcements', [
        'tone' => 'warning', 'body_ar' => 'صيانة الليلة من ٢ لـ ٣', 'body_en' => 'Maintenance tonight 02:00–03:00', 'reason' => 'planned upgrade', ...$extra,
    ])->assertCreated()->json('data');
}

describe('announcements (#434)', function (): void {
    it('tells the open screens at once, and only those it is for; one that begins or ends by itself, at that second', function (): void {
        app()->instance(Realtime::class, $rt = new RecordingRealtime);
        $told = function () use ($rt): array {
            $channels = sellersHeard($rt);
            $rt->live = [];
            foreach ($channels as $channel) { // the next one is not in the same burst
                Cache::forget("live:{$channel}|notices");
            }

            return $channels;
        };
        $all = announce($this->engineer);
        expect($rt->live)->toContain(['channel' => Live::EVERYONE, 'data' => ['type' => 'changed', 'area' => 'notices', 'spread' => Live::SPREAD_MS]])
            ->and($told())->toBe([Live::EVERYONE]);
        $this->travel(3)->seconds();
        paAs($this->engineer)->postJson("/v1/admin/announcements/{$all['id']}/end", ['reason' => 'done'])->assertOk();
        expect($told())->toBe([Live::EVERYONE]);

        $this->freezeSecond();
        announce($this->engineer, ['workspace_ids' => [$this->other['workspace']], 'starts_at' => now()->addSeconds(40)->toIso8601String(), 'ends_at' => now()->addMinutes(5)->toIso8601String()]);
        expect($told())->toBe(['workspace:'.$this->other['workspace']]);

        Queue::fake();
        $this->artisan('platform:features-tick')->assertSuccessful();
        $this->travel(20)->seconds();
        $this->artisan('platform:features-tick')->assertSuccessful(); // not a second time
        Queue::assertPushedTimes(TellWhatTurned::class, 1);
        $job = Queue::pushed(TellWhatTurned::class)->first();
        expect($job->area)->toBe('notices')->and($job->workspaceIds)->toBe([$this->other['workspace']])->and($job->delay->getTimestamp())->toBe(now()->addSeconds(20)->getTimestamp());
        $told();
        $job->handle();
        expect($told())->toBe(['workspace:'.$this->other['workspace']]);
        $this->travel(230)->seconds(); // it ends in less than a minute
        $this->artisan('platform:features-tick')->assertSuccessful();
        Queue::assertPushedTimes(TellWhatTurned::class, 2);
    });

    it('tells every open screen that maintenance mode came or went', function (): void {
        app()->instance(Realtime::class, $rt = new RecordingRealtime);
        paAs($this->engineer)->putJson('/v1/admin/maintenance', ['enabled' => true, 'message_ar' => 'صيانة', 'message_en' => 'Maintenance', 'reason' => 'an upgrade'])->assertOk();
        expect(sellersHeard($rt))->toBe([Live::EVERYONE])->and(array_column($rt->live, 'channel'))->toContain('workspace:hq:announcements');
    });

    it('shows a banner to everyone, or only to the workspaces it names, between its start and end', function (): void {
        paAs($this->engineer)->postJson('/v1/admin/announcements', ['tone' => 'warning', 'body_ar' => 'x', 'reason' => 'x x x'])
            ->assertUnprocessable()->assertJsonValidationErrors(['body_ar', 'body_en']);
        paAs($this->engineer)->postJson('/v1/admin/announcements', ['tone' => 'info', 'body_ar' => 'ابو', 'body_en' => 'abc', 'workspace_ids' => [(string) Str::uuid7()], 'reason' => 'x x x'])
            ->assertUnprocessable()->assertJsonValidationErrors('workspace_ids');

        $all = announce($this->engineer);
        expect($all)->toMatchArray(['status' => 'running', 'workspace_ids' => null]);
        $targeted = announce($this->engineer, ['tone' => 'incident', 'body_en' => 'WhatsApp sending is delayed', 'workspace_ids' => [$this->other['workspace']]]);
        $both = announce($this->engineer, ['tone' => 'info', 'workspace_ids' => [$this->seller['workspace'], $this->other['workspace']]]);
        $later = announce($this->engineer, ['starts_at' => now()->addHour()->toIso8601String()]);
        expect($later['status'])->toBe('scheduled');

        $mine = asUser($this->seller)->getJson('/v1/announcements')->assertOk()->json();
        expect(collect($mine['data'])->pluck('id')->sort()->values()->all())->toBe(collect([$all['id'], $both['id']])->sort()->values()->all())
            ->and(collect($mine['data'])->firstWhere('id', $both['id'])['workspace_ids'])->toBe([$this->seller['workspace']]) // never the other workspace
            ->and($mine['maintenance'])->toBeNull();
        expect(collect(asUser($this->other)->getJson('/v1/announcements')->json('data'))->first()['tone'])->toBe('incident'); // incidents first

        // the scheduled one shows once it starts; ending one hides it
        $this->travel(61)->minutes();
        expect(collect(asUser($this->seller)->getJson('/v1/announcements')->json('data'))->pluck('id'))->toContain($later['id']);
        paAs(paSignIn(paUser(PlatformRole::Engineer)))->postJson("/v1/admin/announcements/{$later['id']}/end", ['reason' => 'done early'])
            ->assertOk()->assertJsonPath('data.status', 'ended');
        expect(collect(asUser($this->seller)->getJson('/v1/announcements')->json('data'))->pluck('id'))->not->toContain($later['id']);
    });

    it('cancels one that has not started without ever showing it, and ends one only once', function (): void {
        $later = announce($this->engineer, ['starts_at' => now()->addDay()->toIso8601String(), 'ends_at' => now()->addDays(2)->toIso8601String()]);
        paAs($this->engineer)->postJson("/v1/admin/announcements/{$later['id']}/end", ['reason' => 'cancelled'])->assertOk()->assertJsonPath('data.status', 'ended');
        $this->travel(25)->hours();
        expect(asUser($this->seller)->getJson('/v1/announcements')->json('data'))->toBe([]);
        paAs(paSignIn(paUser(PlatformRole::Engineer)))->postJson("/v1/admin/announcements/{$later['id']}/end", ['reason' => 'again'])
            ->assertStatus(409)->assertJsonPath('code', 'announcement-ended');
        expect(Catalog::table('platform_audit_events')->where('target_id', $later['id'])->pluck('action')->sort()->values()->all())->toBe(['announcement.created', 'announcement.ended']);
    });
});

describe('maintenance mode (#434)', function (): void {
    it('refuses app writes with 503 and the message, while reads, sign-in, Trik HQ and webhooks keep working', function (): void {
        $number = app(TenantContext::class)->run($this->seller['workspace'], fn (): WhatsAppNumber => app(ConnectNumber::class)->handle(Provider::Fake, 'PNID-M', ['api_key' => 'k']));
        paAs($this->engineer)->putJson('/v1/admin/maintenance', ['enabled' => true, 'reason' => 'restore drill'])
            ->assertUnprocessable()->assertJsonValidationErrors(['message_ar', 'message_en']);
        paAs($this->engineer)->putJson('/v1/admin/maintenance', [
            'enabled' => true, 'message_ar' => 'تريك في صيانة لدقايق: تقدر تتفرج بس التعديل متوقف.', 'message_en' => 'Trik is under maintenance for a few minutes: you can look, changes are paused.', 'reason' => 'database upgrade',
        ])->assertOk()->assertJsonPath('data.enabled', true);

        $res = asUser($this->seller)->postJson('/v1/workspaces', ['name' => 'Second'])->assertStatus(503)->assertJsonPath('code', 'maintenance');
        expect($res->json('message.ar'))->toStartWith('تريك في صيانة')->and($res->json('detail'))->toStartWith('Trik is under maintenance');
        asUser($this->seller)->getJson('/v1/auth/me')->assertOk();
        asUser($this->seller)->getJson('/v1/announcements')->assertOk()->assertJsonPath('maintenance.message_en', 'Trik is under maintenance for a few minutes: you can look, changes are paused.');
        app('auth')->forgetGuards();
        test()->flushHeaders()->postJson('/v1/auth/login', ['email' => $this->seller['user']->email, 'password' => 'password', 'device_name' => 'phone'])->assertSuccessful();
        announce($this->engineer); // Trik HQ keeps working
        deliver($number, customerWrites(text: 'لسه مستني', id: 'wamid.M1')); // inbound is still stored
        expect(inWs($this->seller['workspace'], fn () => DB::table('whatsapp_messages')->where('direction', 'in')->count()))->toBe(1);

        paAs($this->engineer)->putJson('/v1/admin/maintenance', ['enabled' => false, 'reason' => 'done'])->assertOk()->assertJsonPath('data.enabled', false)->assertJsonPath('data.message_en', null);
        asUser($this->seller)->postJson('/v1/workspaces', ['name' => 'Second'])->assertSuccessful();
        // `at` defaults to now(), the transaction's start: one test's rows tie, so no order by it
        expect(Catalog::table('platform_audit_events')->whereIn('action', ['maintenance.on', 'maintenance.off'])->pluck('reason', 'action')->sortKeys()->all())->toBe(['maintenance.off' => 'done', 'maintenance.on' => 'database upgrade']);
    });

    it('needs platform.maintenance.manage and a fresh code', function (): void {
        $support = paSignIn(paUser(PlatformRole::Support));
        paAs($support)->getJson('/v1/admin/maintenance')->assertForbidden();
        paAs($support)->postJson('/v1/admin/announcements', ['tone' => 'info', 'body_ar' => 'ابو', 'body_en' => 'abc', 'reason' => 'x x x'])->assertForbidden();
        $this->travel(11)->minutes();
        paAs($this->engineer)->getJson('/v1/admin/maintenance')->assertOk()->assertJsonPath('data.enabled', false);
        paAs($this->engineer)->putJson('/v1/admin/maintenance', ['enabled' => false, 'reason' => 'x x x'])->assertUnauthorized()->assertJsonPath('code', 'step-up-required');
        asUser($this->seller)->getJson('/v1/admin/announcements')->assertNotFound();
    });
});

it('keeps the moment of an announcement or planned maintenance written with a time offset', function (): void {
    $admin = paSignIn(paUser(PlatformRole::Admin));
    $at = now()->addHours(5)->startOfSecond();
    $r = paAs($admin)->postJson('/v1/admin/announcements', ['tone' => 'info', 'body_ar' => 'نص تجربة', 'body_en' => 'A test', 'reason' => 'probe it', 'starts_at' => $at->copy()->setTimezone('+03:00')->toIso8601String()]);
    expect([$r->status(), $r->json('data.starts_at')])->toBe([201, $at->copy()->utc()->toIso8601String()]);
    $m = paAs($admin)->postJson('/v1/admin/status/incidents', ['kind' => 'maintenance', 'status' => 'scheduled', 'impact' => 'minor', 'components' => ['api'], 'title_ar' => 'صيانة مخططة', 'title_en' => 'Planned', 'body_ar' => 'تحديث', 'body_en' => 'Upgrade',
        'scheduled_start' => $at->copy()->setTimezone('+03:00')->toIso8601String(), 'scheduled_end' => $at->copy()->addHour()->setTimezone('+03:00')->toIso8601String()]);
    expect([$m->status(), $m->json('data.scheduled_start')])->toBe([201, $at->copy()->utc()->toIso8601String()]);
});
