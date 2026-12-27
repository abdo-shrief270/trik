<?php

declare(strict_types=1);

use App\Support\Queue\StoredJobs;
use App\Support\Realtime\Realtime;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Modules\Channels\Application\MetaInbound;
use Modules\Channels\Infrastructure\Models\MetaEvent;
use Modules\Inbox\Application\Events\AssignedCustomersWrote;
use Tests\Fixtures\RealProcesses;

require_once dirname(__DIR__).'/ChannelsHelpers.php';

/*
 * What a message or a comment on Messenger, Instagram or the website chat sets off is stored with it, as on WhatsApp (StoredJobs): nothing is in the
 * inbox without its work, whatever happens to the process.
 */

/** A comment on a Page's post. */
function chComment(string $id, string $text): array
{
    return ['object' => 'page', 'entry' => [['id' => '1001', 'time' => now()->getTimestamp(), 'changes' => [['field' => 'feed', 'value' => [
        'item' => 'comment', 'verb' => 'add', 'comment_id' => $id, 'post_id' => '1001_55', 'parent_id' => '1001_55', 'from' => ['id' => '880', 'name' => 'Sara'], 'message' => $text, 'created_time' => now()->getTimestamp()]]]]]];
}

describe('in one process', function (): void {
    beforeEach(function (): void {
        config(['channels.meta.app_secret' => WP26_SECRET, 'channels.meta.client' => 'fake', 'trik.features.notifications' => 'all']);
        app()->instance(Realtime::class, new RecordingRealtime);
        $this->owner = ownerWithWorkspace();
        $this->ws = $this->owner['workspace'];
        wp26Account($this->ws, 'messenger', '1001');
        useRedisQueue();
        $this->left = fn (): int => inWs($this->ws, fn () => DB::table('queue_stored_jobs')->count());
        // the process dies right after the commit in which $sql is written
        $this->diesAfter = function (string $sql): void {
            $dying = true;
            DB::listen(function (QueryExecuted $q) use (&$dying, $sql): void {
                if ($dying && str_contains($q->sql, $sql)) {
                    $dying = false;
                    DB::afterCommit(fn () => throw new RuntimeException('killed'));
                }
            });
        };
        $this->resume = fn (): int => inWs($this->ws, function (): int {
            DB::table('queue_stored_jobs')->update(['created_at' => DB::raw("now() - interval '11 seconds'")]);

            return app(StoredJobs::class)->queueLeft();
        });
        $this->comments = fn (): array => inWs($this->ws, fn () => DB::table('channels_comments')->orderBy('comment_id')->pluck('rule_outcome', 'comment_id')->all());
        $this->told = fn (): int => inWs($this->ws, fn () => DB::table('notifications_items')->count());
    });

    it('processes a delivery whose request died right after storing it', function (): void {
        ($this->diesAfter)('insert into "channels_meta_events"');
        wp26Deliver(wp26Message('1001', '7001', 'hello', 'm_1'))->assertServerError(); // Meta sends it again
        wp26Deliver(wp26Message('1001', '7001', 'hello', 'm_1'))->assertOk();
        expect(($this->left)())->toBe(1)->and(($this->resume)())->toBe(1);
        queueWork();
        expect(inWs($this->ws, fn () => DB::table('channels_messages')->count()))->toBe(1)
            ->and(inWs($this->ws, fn () => MetaEvent::query()->pluck('status')->all()))->toBe(['done', 'done']);
    });

    it('answers a comment whose worker died right after storing it, once', function (): void {
        inboxAs($this->owner['headers'])->postJson('/v1/channels/comment-rules', ['name' => 'Price', 'keywords' => ['price'], 'private_reply' => '450 EGP'])->assertCreated();
        wp26Deliver(chComment('1001_55_1', 'price?'))->assertOk();
        ($this->diesAfter)('insert into channels_comments');
        queueWork(1); // its worker
        expect(($this->comments)())->toBe(['1001_55_1' => null])->and(($this->left)())->toBe(1)
            ->and(inWs($this->ws, fn () => MetaEvent::query()->value('status')))->toBe('done');
        ($this->resume)();
        $this->travel(6)->seconds(); // the delivery's own job comes back, too
        queueWork();
        expect(($this->comments)())->toBe(['1001_55_1' => 'private-sent'])->and(($this->left)())->toBe(0);
    });

    it('does a delivery again whole when its worker died before the commit', function (): void {
        inboxAs($this->owner['headers'])->postJson('/v1/channels/comment-rules', ['name' => 'Price', 'keywords' => ['price'], 'private_reply' => '450 EGP'])->assertCreated();
        wp26Deliver(chComment('1001_55_1', 'price?'))->assertOk();
        $event = inWs($this->ws, fn () => MetaEvent::query()->firstOrFail());
        inWs($this->ws, function () use ($event): void { // PostgreSQL forgets what a killed worker did
            DB::unprepared('savepoint killed');
            app(MetaInbound::class)->process($event);
            DB::unprepared('rollback to savepoint killed');
        });
        while (queueTake()?->delete() !== null); // whatever that try queued is only in this test
        expect(($this->comments)())->toBe([]);
        inWs($this->ws, fn () => app(MetaInbound::class)->process($event->refresh()));
        queueWork();
        expect(($this->comments)())->toBe(['1001_55_1' => 'private-sent']);
    });

    it('tells the teammate of a conversation about a message whose process died, also on the website chat', function (string $channel): void {
        if ($channel === 'messenger') {
            wp26Deliver(wp26Message('1001', '7001', 'hello', 'm_1'))->assertOk();
            $write = function (): void {
                wp26Deliver(wp26Message('1001', '7001', 'are you there?', 'm_2'))->assertOk();
            };
        } else {
            $key = (string) inboxAs($this->owner['headers'])->postJson('/v1/channels/web-widgets', ['name' => 'Shop', 'allowed_origins' => ['https://shop.example']])->assertCreated()->json('data.webchat.key');
            $visitor = function (string $path, array $body, ?string $token = null) use ($key): TestResponse {
                app('auth')->forgetGuards();

                return test()->flushHeaders()->withHeaders(array_filter(['Origin' => 'https://shop.example', 'X-Visitor-Token' => $token]))->postJson("/webchat/{$key}/{$path}", $body);
            };
            $token = (string) $visitor('session', [])->assertCreated()->json('data.visitor_token');
            $visitor('messages', ['text' => 'hello'], $token)->assertCreated();
            $write = function () use ($visitor, $token): void {
                $visitor('messages', ['text' => 'are you there?'], $token);
            };
        }
        queueWork();
        inWs($this->ws, fn () => DB::table('inbox_conversations')->update(['assignee_id' => $this->owner['user']->id]));
        $before = ($this->told)();
        if ($channel === 'messenger') {
            $write();
        }
        ($this->diesAfter)('insert into inbox_conversations');
        $channel === 'messenger' ? queueWork(1) : $write();
        expect(($this->told)())->toBe($before)->and(($this->left)())->toBe(1);
        ($this->resume)();
        queueWork();
        expect(($this->told)())->toBe($before + 1);
    })->with(['messenger', 'webchat']);

    it('keeps the message when a listener fails', function (): void {
        Exceptions::fake();
        Event::listen(AssignedCustomersWrote::class, fn () => throw new RuntimeException('broken listener'));
        wp26Deliver(wp26Message('1001', '7001', 'hello', 'm_1'))->assertOk();
        queueWork();
        inWs($this->ws, fn () => DB::table('inbox_conversations')->update(['assignee_id' => $this->owner['user']->id]));
        wp26Deliver(wp26Message('1001', '7001', 'again', 'm_2'))->assertOk();
        queueWork();
        expect(inWs($this->ws, fn () => DB::table('channels_messages')->count()))->toBe(2)->and(($this->told)())->toBe(1);
        Exceptions::assertReportedCount(1);
    });
});

describe('a worker that is killed', function (): void {
    beforeEach(function (): void {
        $this->real = new RealProcesses;
    });
    afterEach(fn () => $this->real->end());

    it('between the commit and the queue: the comment\'s rule runs, once', function (): void {
        [$account, $event, $db, $ws] = [(string) Str::uuid7(), (string) Str::uuid7(), $this->real->db(), $this->real->ws];
        $db->table('channels_accounts')->insert(['id' => $account, 'workspace_id' => $ws, 'kind' => 'messenger', 'external_id' => '1001', 'page_id' => '1001', 'name' => 'Shop', 'status' => 'active', 'created_at' => now()]);
        $db->table('channels_comment_rules')->insert(['id' => (string) Str::uuid7(), 'workspace_id' => $ws, 'name' => 'Price', 'keywords' => '["price"]', 'private_reply' => '450 EGP', 'created_at' => now()]);
        $db->table('channels_meta_events')->insert(['id' => $event, 'workspace_id' => $ws, 'account_id' => $account, 'created_at' => now(),
            'payload' => json_encode(['object' => 'page', 'entry' => chComment('1001_55_1', 'nice colour')['entry'][0]])]);
        [$dying, $says] = $this->real->start(<<<'PHP'
            [, $ws, $event] = $argv;
            Illuminate\Support\Facades\DB::listen(function (object $q): void {
                if (str_contains($q->sql, 'insert into channels_comments')) {
                    Illuminate\Support\Facades\DB::afterCommit(function (): void {
                        echo "stored\n";
                        sleep(60);
                    });
                }
            });
            app(App\Support\Tenancy\TenantContext::class)->run($ws, function () use ($event): void {
                app(Modules\Channels\Application\MetaInbound::class)->process(Modules\Channels\Infrastructure\Models\MetaEvent::query()->findOrFail($event));
            });
            PHP, $ws, $event);
        expect(fgets($says))->toBe("stored\n");
        RealProcesses::kill($dying);
        $this->real->worker();
        $outcome = fn (): ?string => $db->table('channels_comments')->where('workspace_id', $ws)->value('rule_outcome');
        expect($db->table('channels_meta_events')->where('id', $event)->value('status'))->toBe('done')->and($outcome())->toBeNull();

        $db->table('queue_stored_jobs')->where('workspace_id', $ws)->update(['created_at' => DB::raw("now() - interval '11 seconds'")]);
        expect($this->real->artisan('queue:resume-stored'))->toContain('1 stored jobs queued');
        for ($until = microtime(true) + 15; $outcome() === null && microtime(true) < $until; usleep(50_000));
        expect($outcome())->toBe('no-match');
    });

    it('two deliveries that wait for each other: PostgreSQL ends one, which is done again, and nothing is lost or doubled', function (): void {
        [$account, $db, $ws] = [(string) Str::uuid7(), $this->real->db(), $this->real->ws];
        $db->table('channels_accounts')->insert(['id' => $account, 'workspace_id' => $ws, 'kind' => 'messenger', 'external_id' => '1001', 'page_id' => '1001', 'name' => 'Shop', 'status' => 'active', 'created_at' => now()]);
        $db->table('channels_comment_rules')->insert(['id' => (string) Str::uuid7(), 'workspace_id' => $ws, 'name' => 'Price', 'keywords' => '["price"]', 'private_reply' => '450 EGP', 'created_at' => now()]);
        // the first delivery marks the comment's post first and the second's after it; the other the other way round
        $events = [];
        foreach ([['a', 'b'], ['b', 'a']] as $n => $posts) {
            $entry = ['id' => '1001', 'time' => now()->getTimestamp(), 'changes' => []];
            foreach ($posts as $post) {
                $entry['changes'][] = ['field' => 'feed', 'value' => ['item' => 'comment', 'verb' => 'add', 'comment_id' => "1001_{$post}_{$n}", 'post_id' => "1001_{$post}", 'parent_id' => "1001_{$post}", 'from' => ['id' => '880', 'name' => 'Sara'],
                    'message' => 'nice', 'created_time' => now()->getTimestamp(), 'post' => ['permalink_url' => "https://facebook.com/{$n}/{$post}"]]];
            }
            $db->table('channels_meta_events')->insert(['id' => $events[] = (string) Str::uuid7(), 'workspace_id' => $ws, 'account_id' => $account, 'created_at' => now(), 'payload' => json_encode(['object' => 'page', 'entry' => $entry])]);
        }
        $workers = array_map(fn (string $event): mixed => $this->real->start(<<<'PHP'
            [, $ws, $event] = $argv;
            [$posts, $tries] = [0, 0];
            Illuminate\Support\Facades\DB::listen(function (object $q) use (&$posts, &$tries): void {
                if (str_contains($q->sql, 'insert into channels_posts') && ++$posts === 1) {
                    sleep(2); // the other one has its first post, too
                }
                $tries += (int) str_contains($q->sql, 'from "channels_meta_events"');
            });
            app(App\Support\Tenancy\TenantContext::class)->run($ws, function () use ($event): void {
                app(Modules\Channels\Application\MetaInbound::class)->process(Modules\Channels\Infrastructure\Models\MetaEvent::query()->findOrFail($event));
            });
            echo $posts;
            PHP, $ws, $event)[1], $events);
        $posts = array_map(fn (mixed $says): int => (int) stream_get_contents($says), $workers);
        expect(array_sum($posts))->toBeGreaterThan(4) // one was ended and began again
            ->and($db->table('channels_meta_events')->where('workspace_id', $ws)->pluck('status')->all())->toBe(['done', 'done'])
            ->and($db->table('channels_comments')->where('workspace_id', $ws)->count())->toBe(4)
            ->and($db->table('queue_stored_jobs')->where('workspace_id', $ws)->count())->toBe(0)
            ->and(Queue::connection('redis')->size($this->real->queue))->toBe(4);
    });

    it('a delivery that two workers have at the same moment is written once', function (): void {
        [$account, $event, $db, $ws] = [(string) Str::uuid7(), (string) Str::uuid7(), $this->real->db(), $this->real->ws];
        $db->table('channels_accounts')->insert(['id' => $account, 'workspace_id' => $ws, 'kind' => 'messenger', 'external_id' => '1001', 'page_id' => '1001', 'name' => 'Shop', 'status' => 'active', 'created_at' => now()]);
        $db->table('channels_comment_rules')->insert(['id' => (string) Str::uuid7(), 'workspace_id' => $ws, 'name' => 'Price', 'keywords' => '["price"]', 'private_reply' => '450 EGP', 'created_at' => now()]);
        $db->table('channels_meta_events')->insert(['id' => $event, 'workspace_id' => $ws, 'account_id' => $account, 'created_at' => now(), 'payload' => json_encode(['object' => 'page', 'entry' => chComment('1001_55_1', 'nice colour')['entry'][0]])]);
        $workers = array_map(fn (): mixed => $this->real->start(<<<'PHP'
            [, $ws, $event] = $argv;
            Illuminate\Support\Facades\DB::listen(function (object $q): void {
                if (str_contains($q->sql, 'insert into channels_comments')) {
                    echo "written\n";
                    sleep(2);
                }
            });
            app(App\Support\Tenancy\TenantContext::class)->run($ws, function () use ($event): void {
                $event = Modules\Channels\Infrastructure\Models\MetaEvent::query()->findOrFail($event);
                sleep(1);
                app(Modules\Channels\Application\MetaInbound::class)->process($event);
            });
            PHP, $ws, $event)[1], [1, 2]);
        expect(implode('', array_map(stream_get_contents(...), $workers)))->toBe("written\n")
            ->and($db->table('channels_comments')->where('workspace_id', $ws)->count())->toBe(1)
            ->and(Queue::connection('redis')->size($this->real->queue))->toBe(1);
    });
});
