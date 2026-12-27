<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\WhatsApp\Application\Jobs\ProcessWebhookEvents;
use Modules\WhatsApp\Domain\Provider;
use Modules\WhatsApp\Infrastructure\Models\Message;
use Modules\WhatsApp\Infrastructure\Models\WebhookEvent;
use Modules\WhatsApp\Tests\Fixtures\CloudApi;

/*
 * The drain's statements keep their plans (App\Support\Database\Kept), and a worker serves every shop. PostgreSQL makes a plan for the workspace that is
 * active at that moment: one made in an empty shop must still be good in a big one.
 */

// so many that reading all of a table is never the cheaper plan, also when the tests before left its indexes large
const KP_ROWS = 12000;

/** @param Closure(): mixed $work */
function kpAsOwner(Closure $work): void
{
    $app = DB::scalar('select current_user');
    DB::statement('set role "'.DB::scalar('select session_user').'"');
    $work();
    DB::statement('set role "'.$app.'"');
}

/** Rows read from tables so far in this transaction, by table. @return array<string, int> */
function kpRead(): array
{
    return array_map(intval(...), array_column(DB::select("select relname, coalesce(seq_tup_read, 0) + coalesce(idx_tup_fetch, 0) as n from pg_stat_xact_user_tables where relname ~ '^(whatsapp|contacts|inbox|confirmation|orders|message_costs)_'"), 'n', 'relname'));
}

beforeEach(function (): void {
    useRedisQueue();
    [$this->small, $this->big] = [inboxWithConversation('Small'), inboxWithConversation('Big')];
    while (queueWork() > 0);
    $this->drain = function (array $shop, array ...$payloads): void {
        inWs($shop['workspace'], function () use ($shop, $payloads): void {
            foreach ($payloads as [$payload, $receipts]) {
                WebhookEvent::query()->create(['number_id' => $shop['number']->id, 'provider' => Provider::Fake, 'payload' => $payload, 'only_statuses' => $receipts]);
            }
            app()->call([new ProcessWebhookEvents($shop['workspace']), 'handle']);
        });
    };
    // a customer's message, and a receipt for one of the shop's own and for one of a campaign's
    $this->news = fn (array $shop, string $n): array => [
        [CloudApi::inboundText($shop['number']->external_id, 'wamid.'.Str::random(12), text: 'hello'), false],
        [CloudApi::status("wamid.big.{$n}", 'delivered'), true],
        [CloudApi::status("wamid.sent.{$n}", 'delivered'), true],
    ];
    inWs($this->big['workspace'], fn () => kpAsOwner(function (): void {
        [$ws, $number] = [$this->big['workspace'], $this->big['number']->id];
        DB::statement("insert into contacts_contacts (id, workspace_id, phone, created_at, updated_at) select gen_random_uuid(), ?, '2015' || i, now(), now() from generate_series(1, ".KP_ROWS.') i', [$ws]);
        DB::statement("insert into inbox_conversations (id, workspace_id, contact_id, number_id, status, unread_count, last_message_at, last_message_direction, last_message_type, created_at, updated_at)
            select gen_random_uuid(), ?, id, ?, 'open', 1, now(), 'in', 'text', now(), now() from contacts_contacts where workspace_id = ? and phone like '2015%'", [$ws, $number, $ws]);
        DB::statement("insert into whatsapp_messages (id, workspace_id, number_id, direction, provider_message_id, contact_phone, type, body, status, created_at, updated_at)
            select gen_random_uuid(), ?, ?, 'out', 'wamid.big.' || i, '2015' || i, 'text', '{}', 'sent', now(), now() from generate_series(1, ".KP_ROWS.') i', [$ws, $number]);
        DB::statement("insert into whatsapp_broadcast_sends (id, workspace_id, number_id, broadcast_id, contact_phone, template, provider_message_id, status, created_at, updated_at)
            select gen_random_uuid(), ?, ?, gen_random_uuid(), '2015' || i, '{}', 'wamid.sent.' || i, 'sent', now(), now() from generate_series(1, ".KP_ROWS.') i', [$ws, $number]);
        DB::statement('insert into whatsapp_broadcast_stats (broadcast_id, workspace_id, number_id, sent) select broadcast_id, workspace_id, number_id, 1 from whatsapp_broadcast_sends where workspace_id = ?', [$ws]);
        DB::statement("insert into whatsapp_webhook_events (id, workspace_id, number_id, provider, payload, processed_at, created_at) select gen_random_uuid(), ?, ?, 'fake', '{}', now(), now() from generate_series(1, ".KP_ROWS.') i', [$ws, $number]);
        // as autovacuum does: PostgreSQL knows how the shops differ
        DB::unprepared('analyze contacts_contacts, inbox_conversations, whatsapp_messages, whatsapp_broadcast_sends, whatsapp_broadcast_stats, whatsapp_webhook_events, whatsapp_inbound_keys, whatsapp_numbers');
    }));
});

it('reads no more of a big shop when its plans were made in an empty one', function (): void {
    // the small shop has a message and a campaign of its own, so each statement of the drain has run there
    inWs($this->small['workspace'], fn () => kpAsOwner(function (): void {
        [$ws, $number, $campaign] = [$this->small['workspace'], $this->small['number']->id, (string) Str::uuid7()];
        DB::statement("insert into whatsapp_messages (id, workspace_id, number_id, direction, provider_message_id, contact_phone, type, body, status) values (gen_random_uuid(), ?, ?, 'out', 'wamid.big.small', '20155', 'text', '{}', 'sent')", [$ws, $number]);
        DB::statement("insert into whatsapp_broadcast_sends (id, workspace_id, number_id, broadcast_id, contact_phone, template, provider_message_id, status) values (gen_random_uuid(), ?, ?, ?, '20155', '{}', 'wamid.sent.small', 'sent')", [$ws, $number, $campaign]);
        DB::statement('insert into whatsapp_broadcast_stats (broadcast_id, workspace_id, number_id, sent) values (?, ?, ?, 1)', [$campaign, $ws, $number]);
    }));
    // the kept plan at once, not after five tries
    inWs($this->small['workspace'], fn () => DB::unprepared('set local plan_cache_mode = force_generic_plan'));
    ($this->drain)($this->small, ...($this->news)($this->small, 'small'));

    $before = inWs($this->big['workspace'], kpRead(...));
    ($this->drain)($this->big, ...($this->news)($this->big, '77'));
    $read = [];
    foreach (inWs($this->big['workspace'], kpRead(...)) as $table => $n) {
        $read[$table] = $n - ($before[$table] ?? 0);
    }

    expect(inWs($this->big['workspace'], fn (): string => Message::query()->where('provider_message_id', 'wamid.big.77')->sole()->status->value))->toBe('delivered')
        ->and(inWs($this->big['workspace'], fn (): int => (int) DB::table('whatsapp_broadcast_stats')->sum('delivered')))->toBe(1)
        ->and(inWs($this->small['workspace'], fn (): int => (int) DB::table('whatsapp_broadcast_stats')->sum('delivered')))->toBe(1)
        ->and(array_filter($read, fn (int $n): bool => $n > 300))->toBe([]); // one message and two receipts, not 12,000 rows of anything
});
