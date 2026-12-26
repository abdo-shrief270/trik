<?php

declare(strict_types=1);

use App\Support\Sharding\Catalog;
use Carbon\CarbonImmutable;
use Illuminate\Console\Events\ScheduledBackgroundTaskFinished;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Events\ScheduledTaskStarting;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\Request;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\ChannelManager;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Modules\Platform\Application\FailedJobs;
use Modules\Platform\Application\FailedJobsWatch;
use Modules\Platform\Application\PlatformAlerts;
use Modules\Platform\Application\StaffDirectory;
use Modules\Platform\Application\TableStats;
use Modules\Platform\Domain\AlertLevel;
use Modules\Platform\Domain\PlatformRole;
use Modules\Platform\Infrastructure\Database\PostgresTableStats;
use Modules\Platform\Infrastructure\Notifications\PlatformAlertNotice;

require_once __DIR__.'/../PlatformHelpers.php';

const FJW_URL = 'https://hc-ping.test/ping/7f3e9c-secret-check';
const FJW_JOB_A = 'Modules\\WhatsApp\\Application\\Jobs\\SendOutgoingMessage';
const FJW_JOB_B = 'Modules\\Commerce\\Application\\Jobs\\RefreshShopifyOrder';

/**
 * $n failed jobs, $minutesAgo old. The payload is a real queue payload's shape: a serialized command with a protected
 * property (`\u0000*\u0000`, which `::jsonb` refuses) holding a phone number; the exception names a phone and an email.
 */
function fjwFail(int $n = 1, int $minutesAgo = 1, string $job = FJW_JOB_A, string $queue = 'default', ?string $workspace = null): void
{
    $rows = [];
    for ($i = 0; $i < $n; $i++) {
        $uuid = (string) Str::uuid();
        $rows[] = [
            'uuid' => $uuid, 'connection' => 'redis', 'queue' => $queue,
            'payload' => json_encode(['uuid' => $uuid, 'displayName' => $job, 'job' => 'Illuminate\\Queue\\CallQueuedHandler@call', 'attempts' => 3,
                'data' => ['commandName' => $job, 'command' => 'O:8:"stdClass":1:{s:4:"'."\0*\0".'to";s:12:"201012345678";}'],
                'workspace_id' => $workspace], JSON_UNESCAPED_UNICODE),
            'exception' => "RuntimeException: send to 201012345678 failed (mona@example.com)\n#0 /app/x.php(12)",
            'failed_at' => now()->subMinutes($minutesAgo),
        ];
    }
    foreach (array_chunk($rows, 500) as $chunk) {
        Catalog::table('failed_jobs')->insert($chunk);
    }
}

function fjwWatch(): void
{
    expect(Artisan::call('platform:watch'))->toBe(0);
}

function fjwAlert(string $key = PlatformAlerts::RATE): ?stdClass
{
    $row = Catalog::table('platform_alerts')->where('key', $key)->first();

    return $row instanceof stdClass ? $row : null;
}

/** The alert URL answers OK (or each response in turn, then OK). */
function fjwHook(int ...$statuses): void
{
    $seq = Http::sequence();
    foreach ($statuses as $s) {
        $seq->push('', $s);
    }
    Http::fake(['hc-ping.test/*' => $seq->whenEmpty(Http::response('OK'))]);
}

/** @return list<string> the alert URL's requests, `ok` or `fail` */
function fjwPings(): array
{
    return array_values(array_map(fn (array $pair): string => str_ends_with($pair[0]->url(), '/fail') ? 'fail' : 'ok',
        Http::recorded(fn (Request $r): bool => str_starts_with($r->url(), FJW_URL))->all()));
}

/** @return list<array{kind: string, to: string}> */
function fjwMails(): array
{
    $sent = [];
    foreach (Notification::sentNotifications()[AnonymousNotifiable::class] ?? [] as $byClass) {
        foreach ($byClass[PlatformAlertNotice::class] ?? [] as $n) {
            $sent[] = ['kind' => $n['notification']->kind, 'to' => (string) ($n['notifiable']->routes['mail'] ?? '')];
        }
    }

    return $sent;
}

function fjwStats(int $rows, int $bytes = 123_456_789): void
{
    app()->instance(TableStats::class, new class($rows, $bytes) implements TableStats
    {
        public function __construct(private readonly int $rows, private readonly int $bytes) {}

        public function size(string $table, int $countUpTo): array
        {
            return ['rows' => $this->rows, 'bytes' => $this->bytes];
        }
    });
}

/** Postgres' own statistics again (after fjwStats). */
function fjwRealStats(): void
{
    app()->instance(TableStats::class, app(PostgresTableStats::class));
}

/**
 * TRUNCATE failed_jobs, as the owner would to clear a flood: the statistics become unknown (reltuples -1, relpages 0).
 * The app role can't truncate, so this switches to the login role for the statement (inside the test's transaction).
 */
function fjwTruncate(): void
{
    $login = (string) Catalog::selectOne('select session_user as u')->u;
    Catalog::connection()->statement('set local role "'.str_replace('"', '""', $login).'"');
    Catalog::connection()->statement('truncate failed_jobs');
    Catalog::connection()->statement('set local role "'.str_replace('"', '""', (string) config('database.connections.pgsql.role')).'"');
    $stats = Catalog::selectOne("select reltuples, relpages from pg_class where oid = 'public.failed_jobs'::regclass");
    expect((float) $stats->reltuples)->toBe(-1.0)->and((int) $stats->relpages)->toBe(0);
}

beforeEach(function (): void {
    Notification::fake();
    Sleep::fake();
    config(['trik.alerts.webhook_url' => FJW_URL]);
    $this->owner = paUser(PlatformRole::Owner);
});

describe('measuring (bounded, catalog only)', function (): void {
    it('counts the last 5 minutes only, by queue, with the top jobs and the System Lab\'s share labelled', function (): void {
        config(['trik.lab.queue' => 'lab']);
        $lab = ownerWithWorkspace('Lab');
        Catalog::table('workspaces')->where('id', $lab['workspace'])->update(['sandbox' => true]);
        fjwFail(3, minutesAgo: 6);
        fjwFail(2, minutesAgo: 1);
        fjwFail(1, minutesAgo: 1, job: FJW_JOB_B, queue: 'lab');
        fjwFail(1, minutesAgo: 4, job: FJW_JOB_B, workspace: $lab['workspace']);
        Catalog::table('failed_jobs')->insert(['uuid' => (string) Str::uuid(), 'connection' => 'redis', 'queue' => 'default', 'payload' => 'not json', 'exception' => 'x', 'failed_at' => now()]);

        $r = app(FailedJobsWatch::class)->measure();

        expect($r->lastFiveMinutes)->toBe(5)
            ->and($r->byQueue)->toBe([['queue' => 'default', 'count' => 4, 'lab' => false], ['queue' => 'lab', 'count' => 1, 'lab' => true]])
            ->and($r->topJobs)->toBe([
                ['job' => FJW_JOB_B, 'count' => 2, 'lab' => 2], // ties: by name
                ['job' => FJW_JOB_A, 'count' => 2, 'lab' => 0],
                ['job' => 'unknown', 'count' => 1, 'lab' => 0],
            ])
            ->and($r->sampled)->toBeFalse();
    });

    it('counts the queues of all campaigns as one', function (): void {
        fjwFail(1, queue: 'campaigns:'.Str::uuid7().':'.Str::uuid7());
        fjwFail(2, queue: 'campaigns:'.Str::uuid7().':'.Str::uuid7());
        fjwFail(1);

        expect(app(FailedJobsWatch::class)->measure()->byQueue)
            ->toBe([['queue' => 'campaigns', 'count' => 3, 'lab' => false], ['queue' => 'default', 'count' => 1, 'lab' => false]]);
    });

    it('says the top jobs are a sample when the window holds more than it reads', function (): void {
        config(['trik.alerts.failed_jobs.sample' => 10]);
        fjwFail(12);

        $r = app(FailedJobsWatch::class)->measure();

        expect($r->lastFiveMinutes)->toBe(12)->and($r->sampled)->toBeTrue()->and($r->topJobs)->toBe([['job' => FJW_JOB_A, 'count' => 10, 'lab' => 0]]);
    });

    it('reads the table size from Postgres\' statistics, and while they are unknown counts no further than asked', function (): void {
        $stats = app(PostgresTableStats::class);
        fjwTruncate();

        expect($stats->size('failed_jobs', 100))->toMatchArray(['rows' => 0]) // an empty heap: 0, whatever the statistics say
            ->and($stats->size('failed_jobs', 100)['bytes'])->toBeGreaterThan(0) // its indexes
            ->and($stats->size('no_such_table', 100))->toBe(['rows' => 0, 'bytes' => 0]);

        fjwFail(30, minutesAgo: 60);
        expect($stats->size('failed_jobs', 100)['rows'])->toBe(30) // unknown statistics: counted
            ->and($stats->size('failed_jobs', 20)['rows'])->toBe(20); // never past the line it was given

        expect(fn () => $stats->size('failed_jobs; drop table users', 1))->toThrow(InvalidArgumentException::class);
    });
});

describe('alerting', function (): void {
    it('opens the alert once: one /fail and one email to each owner, never engineers, support or revoked staff', function (): void {
        fjwHook();
        $second = paUser(PlatformRole::Owner);
        paUser(PlatformRole::Engineer);
        paUser(PlatformRole::Support);
        $gone = paUser(PlatformRole::Owner);
        expect(Artisan::call('trik:staff', ['action' => 'revoke', 'email' => $gone['user']->email, '--by' => 'test']))->toBe(0);
        fjwFail(25);

        fjwWatch();

        expect(fjwPings())->toBe(['fail'])
            ->and(collect(fjwMails())->sortBy('to')->values()->all())->toBe(collect([
                ['kind' => 'opened', 'to' => $this->owner['user']->email], ['kind' => 'opened', 'to' => $second['user']->email],
            ])->sortBy('to')->values()->all());
        $row = fjwAlert();
        expect($row->state)->toBe('alert')->and($row->notified_at)->not->toBeNull();

        // the body: counts and names only
        $body = Http::recorded()->first()[0]->body();
        expect(json_decode($body, true))->toMatchArray(['alert' => 'failed_jobs.rate', 'event' => 'opened', 'failed_last_5m' => 25])
            ->and($body)->not->toContain('201012345678')->not->toContain('mona@example.com')->not->toContain('RuntimeException');

        // the email: the newest error's class only, never its message
        Notification::assertSentOnDemand(PlatformAlertNotice::class, function (PlatformAlertNotice $n, array $channels, AnonymousNotifiable $to): bool {
            $text = implode("\n", [$n->toMail($to)->subject, ...$n->toMail($to)->introLines, ...$n->toMail($to)->outroLines]);
            expect($text)->toContain('Failed jobs are above the limit')->toContain('Newest error: RuntimeException')->not->toContain('send to')->toContain(FJW_JOB_A)
                ->not->toContain('201012345678')->not->toContain('mona@example.com');

            return true;
        });

        // a minute later, still open: nothing more (no reminder yet, and no "all good" ping)
        $this->travel(1)->minutes();
        fjwWatch();
        expect(fjwPings())->toBe(['fail'])->and(fjwMails())->toHaveCount(2);
    });

    it('reminds once an hour while it stays open', function (): void {
        fjwHook();
        fjwFail(25);
        fjwWatch();

        $this->travel(30)->minutes();
        fjwFail(25);
        fjwWatch();
        expect(array_column(fjwMails(), 'kind'))->toBe(['opened']);

        $this->travel(31)->minutes();
        fjwFail(25);
        fjwWatch();
        $this->travel(1)->minutes();
        fjwWatch();

        expect(array_column(fjwMails(), 'kind'))->toBe(['opened', 'reminder'])->and(fjwPings())->toBe(['fail', 'fail']);
    });

    it('keeps an alert open down to 10 failures, and for an hour after its last notice, then says it recovered, once', function (): void {
        fjwHook();
        fjwFail(25);
        fjwWatch();

        // under 10 within the hour after "opened": held, silent
        $this->travel(6)->minutes();
        fjwFail(5);
        fjwWatch();
        expect(fjwAlert()->state)->toBe('alert')->and(array_column(fjwMails(), 'kind'))->toBe(['opened'])->and(fjwPings())->toBe(['fail']);

        // the hour is up, still 10 or more: open (hysteresis), and the reminder holds it another hour
        $this->travel(54)->minutes();
        fjwFail(12);
        fjwWatch();
        expect(fjwAlert()->state)->toBe('alert')->and(array_column(fjwMails(), 'kind'))->toBe(['opened', 'reminder']);

        $this->travel(6)->minutes();
        fjwFail(5);
        fjwWatch();
        expect(fjwAlert()->state)->toBe('alert')->and(array_column(fjwMails(), 'kind'))->toBe(['opened', 'reminder']);

        // an hour after the reminder, still under 10: closed, once
        $this->travel(54)->minutes();
        fjwFail(5);
        fjwWatch();
        expect(fjwAlert()->state)->toBe('warn')->and(array_column(fjwMails(), 'kind'))->toBe(['opened', 'reminder', 'recovered'])
            ->and(fjwPings())->toBe(['fail', 'fail', 'ok']); // a good run again

        $this->travel(6)->minutes();
        fjwWatch();
        expect(fjwAlert()->state)->toBe('ok')->and(array_column(fjwMails(), 'kind'))->toBe(['opened', 'reminder', 'recovered'])
            ->and(fjwPings())->toBe(['fail', 'fail', 'ok', 'ok']);
    });

    it('a flapping failure rate emails each owner at most twice an hour', function (): void {
        // security review, PR #500: a burst over 25 every 6 minutes sent "opened" and "recovered" each cycle (20 an hour)
        fjwHook();
        $second = paUser(PlatformRole::Owner);
        for ($minute = 0; $minute < 60; $minute += 6) {
            fjwFail(25, minutesAgo: 0);
            fjwWatch();
            $this->travel(6)->minutes();
            fjwWatch();
        }

        $mails = fjwMails();
        foreach ([$this->owner['user']->email, $second['user']->email] as $owner) {
            $mine = array_values(array_filter($mails, fn (array $m): bool => $m['to'] === $owner));
            expect(count($mine))->toBeLessThanOrEqual(2)
                ->and(array_column($mine, 'kind'))->toBe(['opened', 'recovered']); // the re-crosses were the same alert
        }
        expect(fjwAlert()->state)->toBe('ok')->and(fjwPings())->toBe(['fail', 'ok']);

        // after it closed, a new burst is a new alert
        fjwFail(25, minutesAgo: 0);
        fjwWatch();
        expect(array_column(fjwMails(), 'kind'))->toBe(['opened', 'opened', 'recovered', 'recovered', 'opened', 'opened']);
    });

    it('sends no "recovered" for an alert nobody was told about', function (): void {
        fjwHook();
        $at = now()->subMinutes(10);
        Catalog::table('platform_alerts')->insert(['key' => PlatformAlerts::RATE, 'state' => 'alert', 'since' => $at, 'notified_at' => null, 'checked_at' => $at, 'updated_at' => $at]);

        fjwWatch();

        expect(fjwAlert()->state)->toBe('ok')->and(fjwMails())->toBe([])->and(fjwPings())->toBe(['ok']);
    });

    it('warns without telling anyone, and still pings the dead man\'s switch', function (): void {
        fjwHook();
        fjwFail(3);

        fjwWatch();

        expect(fjwAlert()->state)->toBe('warn')->and(fjwMails())->toBe([])->and(fjwPings())->toBe(['ok']);
    });

    it('tries again next minute when every channel failed', function (): void {
        fjwHook(500, 500); // one run's tries
        Notification::swap(new ChannelManager(app())); // real mail, to an SMTP server that isn't there
        config(['mail.default' => 'smtp', 'mail.mailers.smtp.host' => '127.0.0.1', 'mail.mailers.smtp.port' => 9, 'mail.mailers.smtp.timeout' => 2]);
        app('mail.manager')->forgetMailers();
        fjwFail(25);

        fjwWatch();
        expect(fjwAlert()->notified_at)->toBeNull();

        Notification::fake();
        $this->travel(1)->minutes();
        fjwWatch();

        expect(fjwAlert()->notified_at)->not->toBeNull()->and(array_column(fjwMails(), 'kind'))->toBe(['opened'])
            ->and(fjwPings())->toBe(['fail', 'fail', 'fail']); // two tries, then one that worked
    });

    it('treats an alert with nowhere to go as handled (no retry every minute)', function (): void {
        config(['trik.alerts.webhook_url' => null]);
        expect(Artisan::call('trik:staff', ['action' => 'revoke', 'email' => $this->owner['user']->email, '--by' => 'test']))->toBe(0);
        Http::fake();
        fjwFail(25);

        fjwWatch();

        expect(fjwAlert()->notified_at)->not->toBeNull();
        Http::assertNothingSent();
    });

    it('makes no HTTP call without an alert URL, and still emails', function (): void {
        config(['trik.alerts.webhook_url' => '']);
        Http::fake();
        fjwFail(25);

        fjwWatch();

        Http::assertNothingSent();
        expect(array_column(fjwMails(), 'kind'))->toBe(['opened']);
    });

    it('never logs or reports the alert URL (a secret) when it can\'t be reached', function (): void {
        Http::fake(['hc-ping.test/*' => Http::failedConnection()]);
        Exceptions::fake();
        Log::spy();
        fjwFail(25);

        fjwWatch();

        Exceptions::assertNothingReported();
        Log::shouldHaveReceived('warning')->withArgs(function (string $message, array $context): bool {
            expect($message.json_encode($context))->not->toContain('secret')->not->toContain('hc-ping');

            return true;
        });
        expect(fjwAlert()->notified_at)->not->toBeNull(); // the email went
    });

    it('alerts on the rows kept (an estimate), reminding once a day', function (): void {
        fjwHook();
        fjwStats(150_000);

        fjwWatch();
        expect(fjwAlert(PlatformAlerts::TOTAL)->state)->toBe('alert')->and(fjwAlert()->state)->toBe('ok')
            ->and(fjwPings())->toBe(['fail'])->and(array_column(fjwMails(), 'kind'))->toBe(['opened']);
        Notification::assertSentOnDemand(PlatformAlertNotice::class, fn (PlatformAlertNotice $n): bool => $n->key === PlatformAlerts::TOTAL
            && str_contains(implode("\n", $n->toMail(new AnonymousNotifiable)->introLines), 'About 150,000'));

        $this->travel(23)->hours();
        fjwWatch();
        expect(array_column(fjwMails(), 'kind'))->toBe(['opened']);

        $this->travel(61)->minutes();
        fjwWatch();
        expect(array_column(fjwMails(), 'kind'))->toBe(['opened', 'reminder']);

        fjwStats(85_000); // above the recovery line: still open
        $this->travel(1)->minutes();
        fjwWatch();
        expect(fjwAlert(PlatformAlerts::TOTAL)->state)->toBe('alert');

        fjwStats(70_000); // under the line, but within the hour after the reminder: held, silent
        fjwWatch();
        expect(fjwAlert(PlatformAlerts::TOTAL)->state)->toBe('alert')->and(array_column(fjwMails(), 'kind'))->toBe(['opened', 'reminder']);

        $this->travel(59)->minutes();
        fjwWatch();
        expect(fjwAlert(PlatformAlerts::TOTAL)->state)->toBe('ok')->and(array_column(fjwMails(), 'kind'))->toBe(['opened', 'reminder', 'recovered'])
            ->and(fjwPings())->toBe(['fail', 'fail', 'ok']);
    });

    it('closes the rows-kept alert after TRUNCATE failed_jobs (unknown statistics), once, and pings again', function (): void {
        // code review, PR #500: after a truncate reltuples is -1 and relpages 0, the estimate was null, and the alert
        // stayed open (daily emails, HQ red, no good-run ping) until autoanalyze, which needs ~50 new failures
        fjwHook();
        fjwStats(150_000);
        fjwWatch();
        expect(fjwAlert(PlatformAlerts::TOTAL)->state)->toBe('alert')->and(array_column(fjwMails(), 'kind'))->toBe(['opened']);

        fjwRealStats();
        fjwTruncate();
        $this->travel(10)->minutes();
        fjwWatch(); // empty, but within the hour after "opened": held, silent
        expect(fjwAlert(PlatformAlerts::TOTAL)->state)->toBe('alert')->and(array_column(fjwMails(), 'kind'))->toBe(['opened'])
            ->and(fjwPings())->toBe(['fail']);

        $this->travel(51)->minutes();
        fjwFail(3, minutesAgo: 30); // a few new failures: the heap isn't empty, the statistics still unknown
        fjwWatch();
        expect(fjwAlert(PlatformAlerts::TOTAL)->state)->toBe('ok')
            ->and(json_decode((string) fjwAlert(PlatformAlerts::TOTAL)->last_reading, true)['total_estimate'])->toBe(3)
            ->and(array_column(fjwMails(), 'kind'))->toBe(['opened', 'recovered'])
            ->and(fjwPings())->toBe(['fail', 'ok']); // the good-run ping again: the dead man's switch can see the scheduler

        $this->travel(1)->minutes();
        fjwWatch();
        expect(array_column(fjwMails(), 'kind'))->toBe(['opened', 'recovered'])->and(fjwPings())->toBe(['fail', 'ok', 'ok']);
    });

    it('measures the rows kept with a count that stops at the alert line while the statistics are unknown (DELETE, no analyse)', function (): void {
        config(['trik.alerts.failed_jobs.total' => 100, 'trik.alerts.failed_jobs.total_recover' => 80]);
        fjwHook();
        fjwRealStats();
        fjwTruncate();
        fjwFail(120, minutesAgo: 60);

        fjwWatch();
        expect(fjwAlert(PlatformAlerts::TOTAL)->state)->toBe('alert')
            ->and(json_decode((string) fjwAlert(PlatformAlerts::TOTAL)->last_reading, true)['total_estimate'])->toBe(100) // bounded: not 120
            ->and(array_column(fjwMails(), 'kind'))->toBe(['opened']);

        Catalog::table('failed_jobs')->whereIn('id', Catalog::table('failed_jobs')->orderBy('id')->limit(100)->pluck('id'))->delete();
        $this->travel(61)->minutes();
        fjwWatch();
        expect(fjwAlert(PlatformAlerts::TOTAL)->state)->toBe('ok')
            ->and(json_decode((string) fjwAlert(PlatformAlerts::TOTAL)->last_reading, true)['total_estimate'])->toBe(20)
            ->and(array_column(fjwMails(), 'kind'))->toBe(['opened', 'recovered'])->and(fjwPings())->toBe(['fail', 'ok']);
    });

    it('sends nothing when another run moved the state first (the compare-and-set lost)', function (): void {
        // code review, PR #500: force the race without threads: $rule runs between check()'s read and its compare-and-set
        fjwHook();
        $alerts = app(PlatformAlerts::class);
        $alerts->check(PlatformAlerts::RATE, fn (): AlertLevel => AlertLevel::Ok, [], 3600, 3600, fn (): ?string => null);
        $raced = function (): AlertLevel {
            Catalog::table('platform_alerts')->where('key', PlatformAlerts::RATE)->update(['since' => now()->subSecond()]); // the other run

            return AlertLevel::Alert;
        };

        expect($alerts->check(PlatformAlerts::RATE, $raced, ['failed_last_5m' => 30], 3600, 3600, fn (): ?string => null))->toBe(AlertLevel::Alert);

        expect(fjwAlert()->state)->toBe('ok')->and(fjwPings())->toBe([])->and(fjwMails())->toBe([]);

        // the control: without the other run, the same call opens the alert and tells
        $alerts->check(PlatformAlerts::RATE, fn (): AlertLevel => AlertLevel::Alert, ['failed_last_5m' => 30], 3600, 3600, fn (): ?string => null);
        expect(fjwAlert()->state)->toBe('alert')->and(fjwPings())->toBe(['fail'])->and(array_column(fjwMails(), 'kind'))->toBe(['opened']);
    });

    it('sends nothing when another run claimed the notice first (the claim on notified_at lost)', function (): void {
        fjwHook();
        $at = now()->subMinutes(2);
        Catalog::table('platform_alerts')->insert(['key' => PlatformAlerts::RATE, 'state' => 'alert', 'since' => $at, 'notified_at' => null, 'checked_at' => $at, 'updated_at' => $at]);
        $alerts = app(PlatformAlerts::class);
        $claimed = function (): AlertLevel {
            Catalog::table('platform_alerts')->where('key', PlatformAlerts::RATE)->update(['notified_at' => now()]); // the other run told

            return AlertLevel::Alert;
        };

        $alerts->check(PlatformAlerts::RATE, $claimed, ['failed_last_5m' => 30], 3600, 3600, fn (): ?string => null);

        expect(fjwAlert()->notified_at)->not->toBeNull()->and(fjwPings())->toBe([])->and(fjwMails())->toBe([]);

        // the control: nobody told yet, so this run claims it and tells, once
        Catalog::table('platform_alerts')->where('key', PlatformAlerts::RATE)->update(['notified_at' => null]);
        $alerts->check(PlatformAlerts::RATE, fn (): AlertLevel => AlertLevel::Alert, ['failed_last_5m' => 30], 3600, 3600, fn (): ?string => null);
        expect(fjwPings())->toBe(['fail'])->and(array_column(fjwMails(), 'kind'))->toBe(['opened']);
    });

    it('never sends its alerts through the queue', function (): void {
        expect(class_implements(PlatformAlertNotice::class))->not->toHaveKey(ShouldQueue::class);
    });
});

describe('data exposure (security review)', function (): void {
    it('emails the newest error\'s exception class only: never its message (SQL bindings, names, addresses, links)', function (): void {
        fjwHook();
        fjwFail(25, minutesAgo: 2);
        // a real failure's text: Postgres quotes the value it refused (seller-typed: a customer's name, address and a
        // link) on the exception's first line, and summary() masks only digit runs and emails
        $typed = 'Mona Adel, Tahrir St [Sign in to Trik HQ](https://evil.example/hq)';
        try {
            Catalog::transaction(fn () => Catalog::select('select ?::integer as n', [$typed]));
        } catch (QueryException $e) {
        }
        expect($e ?? null)->toBeInstanceOf(QueryException::class);
        Catalog::table('failed_jobs')->insert(['uuid' => (string) Str::uuid(), 'connection' => 'redis', 'queue' => 'default',
            'payload' => '{}', 'exception' => (string) $e, 'failed_at' => now()]);

        fjwWatch();

        Notification::assertSentOnDemand(PlatformAlertNotice::class, function (PlatformAlertNotice $n, array $channels, AnonymousNotifiable $to): bool {
            $mail = $n->toMail($to);
            $text = implode("\n", [$mail->subject, ...$mail->introLines, ...$mail->outroLines]);
            $html = (string) $mail->render();
            expect($text)->toContain('Newest error: PDOException')
                ->not->toContain('Mona Adel')->not->toContain('Tahrir')->not->toContain('SQLSTATE')->not->toContain('insert into')
                ->and($html)->not->toContain('evil.example')->not->toContain('Mona Adel');

            return true;
        });
    });

    it('takes only a class name from the start of an exception\'s text', function (string $text, ?string $class): void {
        expect(FailedJobs::exceptionClass($text))->toBe($class);
    })->with([
        ['Illuminate\\Database\\QueryException: SQLSTATE[22P02] "Mona"', 'Illuminate\\Database\\QueryException'],
        ["RuntimeException in /app/x.php:12\nStack trace:", 'RuntimeException'],
        ['Error', 'Error'],
        ['[Sign in](https://evil.example): x', null],
        ['Mona Adel, Tahrir St: x', null],
        ['', null],
    ]);

    it('reads the job class and workspace from Laravel\'s own keys, never from text inside the job\'s data', function (): void {
        config(['trik.lab.queue' => 'lab']);
        $lab = ownerWithWorkspace('Lab');
        Catalog::table('workspaces')->where('id', $lab['workspace'])->update(['sandbox' => true]);
        // a seller-typed string inside the serialized command that looks like the payload's keys: JSON escapes its quotes
        $typed = '"displayName":"Evil\\Job","workspace_id":"'.$lab['workspace'].'"';
        $uuid = (string) Str::uuid();
        Catalog::table('failed_jobs')->insert(['uuid' => $uuid, 'connection' => 'redis', 'queue' => 'default',
            'payload' => json_encode(['uuid' => $uuid, 'displayName' => FJW_JOB_A, 'job' => 'Illuminate\\Queue\\CallQueuedHandler@call',
                'data' => ['commandName' => FJW_JOB_A, 'command' => 'O:8:"stdClass":1:{s:4:"'."\0*\0".'to";s:'.strlen($typed).':"'.$typed.'";}']]),
            'exception' => 'x', 'failed_at' => now()]);

        expect(app(FailedJobsWatch::class)->measure()->topJobs)->toBe([['job' => FJW_JOB_A, 'count' => 1, 'lab' => 0]]);
    });
});

describe('the schedule', function (): void {
    it('runs every minute, in the background, on one server, without overlapping, logging to the container', function (): void {
        $events = collect(app(Schedule::class)->events())->filter(fn (Event $e): bool => str_contains((string) $e->command, 'platform:watch'));

        expect($events)->toHaveCount(1);
        $e = $events->first();
        expect($e->expression)->toBe('* * * * *')
            ->and($e->runInBackground)->toBeTrue()
            ->and($e->withoutOverlapping)->toBeTrue()
            ->and($e->expiresAt)->toBe(5)
            ->and($e->onOneServer)->toBeTrue()
            ->and($e->shouldAppendOutput)->toBeTrue()
            ->and($e->output)->toBeIn(['/proc/1/fd/1', '/dev/null']);
    });

    it('records a background task when it ends, with its exit code', function (): void {
        $task = app(Schedule::class)->command('platform:watch')->everyMinute()->runInBackground();
        event(new ScheduledTaskStarting($task));
        event(new ScheduledTaskFinished($task, 0.001)); // only started it
        $row = fn (): stdClass => Catalog::table('platform_schedule_runs')->where('task', 'platform:watch')->first();
        expect($row()->finished_at)->toBeNull();

        $this->travel(2)->seconds();
        $task->exitCode = 1;
        event(new ScheduledBackgroundTaskFinished($task));

        expect($row()->finished_at)->not->toBeNull()->and($row()->failed)->toBeTrue()->and($row()->runtime_ms)->toBeGreaterThanOrEqual(2000);
    });
});

describe('owner staff for alerts', function (): void {
    it('lists active owners only, and leaves out the one who acted', function (): void {
        $second = paUser(PlatformRole::Owner);
        paUser(PlatformRole::Admin);
        $gone = paUser(PlatformRole::Owner);
        Artisan::call('trik:staff', ['action' => 'revoke', 'email' => $gone['user']->email, '--by' => 'test']);
        $directory = app(StaffDirectory::class);

        expect($directory->ownerEmails())->toEqualCanonicalizing([$this->owner['user']->email, $second['user']->email])
            ->and($directory->ownerEmails($this->owner['user']->id))->toBe([$second['user']->email]);
    });
});

describe('Trik HQ health (bounded reads)', function (): void {
    beforeEach(function (): void {
        $this->engineer = paSignIn(paUser(PlatformRole::Engineer));
    });

    it('shows the watch\'s stored reading, null before its first run, stale when it stops', function (): void {
        fjwHook();
        expect(paAs($this->engineer)->getJson('/v1/admin/health')->assertOk()->json('data.failed_jobs_watch'))->toBeNull();

        fjwFail(30);
        fjwWatch();
        $res = paAs($this->engineer)->getJson('/v1/admin/health')->assertOk();
        $w = $res->json('data.failed_jobs_watch');
        expect($w)->toMatchArray([
            'state' => 'alert', 'stale' => false, 'failed_last_5m' => 30, 'sampled' => false, 'total_state' => 'ok',
            'by_queue' => [['queue' => 'default', 'count' => 30, 'lab' => false]],
            'top_jobs' => [['job' => FJW_JOB_A, 'count' => 30, 'lab' => 0]],
        ])->and($w['notified_at'])->not->toBeNull()->and($w['total_bytes'])->toBeGreaterThan(0)
            ->and(array_keys($w))->toEqualCanonicalizing(['state', 'since', 'checked_at', 'stale', 'notified_at', 'held', 'closes_after', 'failed_last_5m', 'by_queue', 'top_jobs', 'sampled', 'total_state', 'total_estimate', 'total_bytes', 'total_held', 'total_closes_after']);
        expect($w)->toMatchArray(['held' => false, 'closes_after' => null, 'total_held' => false, 'total_closes_after' => null]); // still over the line
        expect($res->getContent())->not->toContain('201012345678')->not->toContain('mona@example.com')->not->toContain('RuntimeException');

        // reading it never measures: more failures don't show until the next run
        fjwFail(5);
        expect(paAs($this->engineer)->getJson('/v1/admin/health')->json('data.failed_jobs_watch.failed_last_5m'))->toBe(30);

        $this->travel(4)->minutes();
        expect(paAs($this->engineer)->getJson('/v1/admin/health')->json('data.failed_jobs_watch.stale'))->toBeTrue();
    });

    it('says when an alert is open only because of its hold, and from when it may close', function (): void {
        // code review, PR #500: during the hold HQ said "failing fast: 0 in the last 5 minutes"
        fjwHook();
        fjwStats(150_000);
        fjwFail(30);
        fjwWatch();
        $opened = CarbonImmutable::parse((string) fjwAlert()->notified_at);

        $this->travel(10)->minutes(); // failures stopped, rows cleared: both held
        fjwStats(1_000);
        fjwWatch();
        $w = paAs($this->engineer)->getJson('/v1/admin/health')->assertOk()->json('data.failed_jobs_watch');
        expect($w)->toMatchArray(['state' => 'alert', 'failed_last_5m' => 0, 'held' => true, 'total_state' => 'alert', 'total_held' => true])
            ->and($w['closes_after'])->toBe($opened->addHour()->utc()->toIso8601String())
            ->and($w['total_closes_after'])->not->toBeNull();

        $this->travel(1)->minutes(); // failing again: open on its own merit, not held
        fjwFail(12);
        fjwWatch();
        expect(paAs($this->engineer)->getJson('/v1/admin/health')->json('data.failed_jobs_watch'))
            ->toMatchArray(['state' => 'alert', 'held' => false, 'closes_after' => null, 'total_held' => true]);

        $this->travel(50)->minutes(); // the hour is up: both close
        fjwWatch();
        expect(app(PlatformAlerts::class)->failedJobsSnapshot()) // (the staff session has expired by now)
            ->toMatchArray(['state' => 'ok', 'held' => false, 'closes_after' => null, 'total_state' => 'ok', 'total_held' => false, 'total_closes_after' => null]);
    });

    it('counts the last 24 hours\' failures per queue, not every row kept', function (): void {
        fjwFail(3, minutesAgo: 25 * 60);
        fjwFail(2, minutesAgo: 60);

        $queues = paAs($this->engineer)->getJson('/v1/admin/health')->assertOk()->json('data.queues');

        expect(collect($queues)->firstWhere('name', 'default')['failed'])->toBe(2);
    });
});
