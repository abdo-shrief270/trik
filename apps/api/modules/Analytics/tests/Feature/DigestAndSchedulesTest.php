<?php

declare(strict_types=1);

use App\Support\Mail\TrikMail;
use App\Support\Sharding\Catalog;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Modules\Addresses\Domain\Address;
use Modules\Analytics\Application\Digest;
use Modules\Analytics\Application\ReportSchedules;
use Modules\Analytics\Infrastructure\Console\ReportsTickCommand;
use Modules\Analytics\Infrastructure\Notifications\DailyDigestNotice;
use Modules\Analytics\Infrastructure\Notifications\ScheduledReportNotice;
use Modules\Orders\Application\OrderInput;
use Modules\Orders\Application\OrderItemInput;
use Modules\Orders\Application\RecordOrder;
use Modules\Orders\Domain\OrderSource;
use Modules\WhatsApp\Application\Jobs\SendOutgoingMessage;
use Modules\Workspaces\Domain\WorkspaceRole;

function dgOrder(string $ws, int $minutesAgo): void
{
    inWs($ws, function () use ($minutesAgo): void {
        $id = Str::random(8);
        app(RecordOrder::class)->handle(new OrderInput(OrderSource::Shopify, $id, '#'.$id, '0101'.random_int(1000000, 9999999), 'C',
            new Address(raw: 'x'), [new OrderItemInput('x', 1, 50000)], Carbon::now()->subMinutes($minutesAgo), paymentMethod: 'cod'));
    });
}

beforeEach(function (): void {
    Queue::fake([SendOutgoingMessage::class]);
    config(['trik.features.orders' => 'all', 'trik.features.reports' => 'all']);
    $this->travelTo(CarbonImmutable::parse('2026-12-15 10:00', 'Africa/Cairo'));
    $this->owner = ownerWithWorkspace('Laila Fashion');
    $this->ws = $this->owner['workspace'];
});

describe('daily digest', function (): void {
    it('goes to owners and admins by default, others opt in, once a day, and skips quiet days', function (): void {
        Notification::fake();
        $admin = teammate($this->ws, WorkspaceRole::Admin);
        $supervisor = teammate($this->ws, WorkspaceRole::Supervisor);
        $agent = teammate($this->ws, WorkspaceRole::Agent);

        inboxAs($supervisor['headers'])->getJson('/v1/analytics/digest')->assertOk()->assertJsonPath('data.enabled', false)->assertJsonPath('data.default', true)
            ->assertJsonPath('data.hour', 9)->assertJsonPath('data.timezone', 'Africa/Cairo');
        inboxAs($supervisor['headers'])->putJson('/v1/analytics/digest', ['enabled' => true])->assertOk()->assertJsonPath('data.enabled', true)->assertJsonPath('data.default', false);
        inboxAs($admin['headers'])->putJson('/v1/analytics/digest', ['enabled' => false])->assertOk();
        inboxAs($agent['headers'])->putJson('/v1/analytics/digest', ['enabled' => true])->assertForbidden();
        inboxAs($this->owner['headers'])->getJson('/v1/analytics/digest')->assertOk()->assertJsonPath('data.enabled', true);

        // nothing happened yesterday: no email
        expect(inWs($this->ws, fn () => app(Digest::class)->send($this->ws, '2026-12-14')))->toBe(0);
        Notification::assertNothingSent();

        dgOrder($this->ws, 60 * 20); // yesterday afternoon
        expect(inWs($this->ws, fn () => app(Digest::class)->send($this->ws, '2026-12-14')))->toBe(2)
            ->and(inWs($this->ws, fn () => app(Digest::class)->send($this->ws, '2026-12-14')))->toBe(0); // a retry
        Notification::assertSentOnDemandTimes(DailyDigestNotice::class, 2);
        Notification::assertSentOnDemand(DailyDigestNotice::class, function (DailyDigestNotice $n, array $channels, object $notifiable): bool {
            $mail = $n->toMail($notifiable);

            return $n->numbers['orders']['placed'] === 1 && $mail instanceof TrikMail && str_contains($mail->plainText(), '/unsubscribe?');
        });
    });

    it('unsubscribes from the signed link only, without signing in', function (): void {
        $query = Digest::unsubscribeQuery($this->ws, $this->owner['user']->id);
        test()->flushHeaders()->postJson('/v1/analytics/digest/unsubscribe?'.$query)->assertOk()->assertJsonPath('data.enabled', false);
        inboxAs($this->owner['headers'])->getJson('/v1/analytics/digest')->assertOk()->assertJsonPath('data.enabled', false);

        // forged: another user in the same signed query, a missing or broken signature
        $other = teammate($this->ws, WorkspaceRole::Admin);
        $forged = str_replace($this->owner['user']->id, $other['user']->id, $query);
        test()->flushHeaders()->postJson('/v1/analytics/digest/unsubscribe?'.$forged)->assertForbidden();
        test()->flushHeaders()->postJson("/v1/analytics/digest/unsubscribe?u={$other['user']->id}&w={$this->ws}")->assertForbidden();
        inboxAs($other['headers'])->getJson('/v1/analytics/digest')->assertOk()->assertJsonPath('data.enabled', true);
    });
});

describe('weekly digest (ui-refresh A12)', function (): void {
    it('switches to weekly from the signed link or the settings, and sends the week on Saturday only', function (): void {
        Notification::fake();
        $admin = teammate($this->ws, WorkspaceRole::Admin);
        $query = Digest::unsubscribeQuery($this->ws, $this->owner['user']->id);
        test()->flushHeaders()->postJson('/v1/analytics/digest/unsubscribe?'.$query, ['frequency' => 'weekly'])->assertOk()
            ->assertJsonPath('data.enabled', true)->assertJsonPath('data.frequency', 'weekly');
        inboxAs($this->owner['headers'])->getJson('/v1/analytics/digest')->assertOk()->assertJsonPath('data.frequency', 'weekly')->assertJsonPath('data.enabled', true);
        test()->flushHeaders()->postJson('/v1/analytics/digest/unsubscribe?'.$query, ['frequency' => 'daily'])->assertUnprocessable(); // the link only offers weekly
        inboxAs($admin['headers'])->putJson('/v1/analytics/digest', ['enabled' => true, 'frequency' => 'monthly'])->assertUnprocessable();
        inboxAs($admin['headers'])->putJson('/v1/analytics/digest', ['enabled' => true])->assertOk()->assertJsonPath('data.frequency', 'daily');

        dgOrder($this->ws, 8520); // Wednesday 9 December
        dgOrder($this->ws, 6900); // Thursday 10 December

        // Thursday's digest: the daily member only
        expect(inWs($this->ws, fn () => app(Digest::class)->send($this->ws, '2026-12-10')))->toBe(1);
        Notification::assertSentOnDemandTimes(DailyDigestNotice::class, 1);
        // Friday (sent on Saturday): nothing happened that day, but the weekly member gets Saturday to Friday
        expect(inWs($this->ws, fn () => app(Digest::class)->send($this->ws, '2026-12-11')))->toBe(1);
        Notification::assertSentOnDemand(DailyDigestNotice::class, function (DailyDigestNotice $n, array $channels, object $notifiable): bool {
            return $n->weekly && $n->numbers['from'] === '2026-12-05' && $n->numbers['day'] === '2026-12-11' && $n->numbers['orders']['placed'] === 2
                && str_contains((string) $n->toMail($notifiable)->subject, 'Weekly summary, 5 to 11 December 2026');
        });

        // the one-click header's body has no frequency: it turns the digest off
        test()->flushHeaders()->post('/v1/analytics/digest/unsubscribe?'.$query, ['List-Unsubscribe' => 'One-Click'])->assertOk()->assertJsonPath('data.enabled', false);
    });
});

describe('scheduled reports', function (): void {
    it('are managed by owners and admins, for members who may see reports', function (): void {
        $admin = teammate($this->ws, WorkspaceRole::Admin);
        $agent = teammate($this->ws, WorkspaceRole::Agent);
        $stranger = ownerWithWorkspace('Other');

        $s = inboxAs($this->owner['headers'])->postJson('/v1/analytics/schedules', ['report' => 'costs', 'frequency' => 'weekly', 'recipients' => [$this->owner['user']->id, $admin['user']->id]])
            ->assertCreated()->assertJsonPath('data.enabled', true)->assertJsonPath('data.created_by', $this->owner['user']->id)->json('data');
        // Monday 09:00 Cairo after Tuesday 15 Dec
        expect(CarbonImmutable::parse($s['next_run_at'])->setTimezone('Africa/Cairo')->format('Y-m-d H:i D'))->toBe('2026-12-21 09:00 Mon');

        inboxAs($this->owner['headers'])->postJson('/v1/analytics/schedules', ['report' => 'costs', 'frequency' => 'weekly', 'recipients' => [$agent['user']->id]])
            ->assertStatus(422);
        inboxAs($this->owner['headers'])->postJson('/v1/analytics/schedules', ['report' => 'costs', 'frequency' => 'weekly', 'recipients' => [$stranger['user']->id]])
            ->assertStatus(422);
        inboxAs($this->owner['headers'])->postJson('/v1/analytics/schedules', ['report' => 'users', 'frequency' => 'weekly', 'recipients' => [$this->owner['user']->id]])->assertStatus(422);
        inboxAs($this->owner['headers'])->postJson('/v1/analytics/schedules', ['report' => 'costs', 'frequency' => 'hourly', 'recipients' => [$this->owner['user']->id]])->assertStatus(422);

        $m = inboxAs($admin['headers'])->patchJson("/v1/analytics/schedules/{$s['id']}", ['frequency' => 'monthly', 'enabled' => false])->assertOk()->json('data');
        expect($m['enabled'])->toBeFalse()->and(CarbonImmutable::parse($m['next_run_at'])->setTimezone('Africa/Cairo')->format('Y-m-d H:i'))->toBe('2027-01-01 09:00');
        inboxAs($admin['headers'])->getJson('/v1/analytics/schedules')->assertOk()->assertJsonCount(1, 'data');
        inboxAs($agent['headers'])->getJson('/v1/analytics/schedules')->assertForbidden();
        $supervisor = teammate($this->ws, WorkspaceRole::Supervisor);
        inboxAs($supervisor['headers'])->postJson('/v1/analytics/schedules', ['report' => 'costs', 'frequency' => 'weekly', 'recipients' => [$supervisor['user']->id]])->assertForbidden();

        // another workspace can't see, change or delete it (IDOR)
        inboxAs($stranger['headers'])->getJson('/v1/analytics/schedules')->assertOk()->assertJsonCount(0, 'data');
        inboxAs($stranger['headers'])->patchJson("/v1/analytics/schedules/{$s['id']}", ['enabled' => true])->assertNotFound();
        inboxAs($stranger['headers'])->deleteJson("/v1/analytics/schedules/{$s['id']}")->assertNotFound();

        inboxAs($this->owner['headers'])->deleteJson("/v1/analytics/schedules/{$s['id']}")->assertNoContent();
        inboxAs($this->owner['headers'])->getJson('/v1/analytics/schedules')->assertOk()->assertJsonCount(0, 'data');
    });

    it('stops at the limit', function (): void {
        config(['analytics.max_schedules' => 1]);
        $body = ['report' => 'dashboard', 'frequency' => 'weekly', 'recipients' => [$this->owner['user']->id]];
        inboxAs($this->owner['headers'])->postJson('/v1/analytics/schedules', $body)->assertCreated();
        inboxAs($this->owner['headers'])->postJson('/v1/analytics/schedules', $body)->assertStatus(409)->assertJsonPath('code', 'report-schedule-limit');
    });

    it('emails the CSV when due, once, to recipients who may still see reports', function (): void {
        Notification::fake();
        $admin = teammate($this->ws, WorkspaceRole::Admin);
        $id = inboxAs($this->owner['headers'])->postJson('/v1/analytics/schedules', ['report' => 'funnel', 'frequency' => 'weekly', 'recipients' => [$this->owner['user']->id, $admin['user']->id]])->json('data.id');
        Catalog::table('workspaces_members')->where('workspace_id', $this->ws)->where('user_id', $admin['user']->id)->update(['role' => 'agent']); // members live in the catalog

        expect(inWs($this->ws, fn () => app(ReportSchedules::class)->run($id)))->toBeNull(); // not due yet
        $this->travelTo(CarbonImmutable::parse('2026-12-21 09:05', 'Africa/Cairo'));
        expect(inWs($this->ws, fn () => app(ReportSchedules::class)->run($id)))->toBe(1)
            ->and(inWs($this->ws, fn () => app(ReportSchedules::class)->run($id)))->toBeNull();
        Notification::assertSentOnDemandTimes(ScheduledReportNotice::class, 1);
        Notification::assertSentOnDemand(ScheduledReportNotice::class, fn (ScheduledReportNotice $n): bool => $n->from === '2026-12-14' && $n->to === '2026-12-20'
            && str_starts_with($n->csv, "\xEF\xBB\xBF"));
    });
});

it('runs the tick on every database (the owner connection sees no test data: a smoke run)', function (): void {
    Queue::fake();
    $this->artisan('analytics:tick')->assertSuccessful();
});

describe('review follow-ups (2026-12-22)', function (): void {
    it('never emails a System Lab workspace\'s scheduled report, as it never sends its digest', function (): void {
        Notification::fake();
        $id = inboxAs($this->owner['headers'])->postJson('/v1/analytics/schedules', ['report' => 'funnel', 'frequency' => 'weekly', 'recipients' => [$this->owner['user']->id]])->json('data.id');
        Catalog::table('workspaces')->where('id', $this->ws)->update(['sandbox' => true]);

        $this->travelTo(CarbonImmutable::parse('2026-12-21 09:05', 'Africa/Cairo'));
        expect(inWs($this->ws, fn () => app(ReportSchedules::class)->run($id)))->toBeNull();
        Notification::assertNothingSent();
    });

    it('prunes old digest rows on a shard\'s first tick of the day only', function (): void {
        expect(ReportsTickCommand::firstTickToday(1))->toBeTrue()
            ->and(ReportsTickCommand::firstTickToday(1))->toBeFalse()
            ->and(ReportsTickCommand::firstTickToday(2))->toBeTrue();
        $this->travel(1)->days();
        expect(ReportsTickCommand::firstTickToday(1))->toBeTrue();
    });
});
