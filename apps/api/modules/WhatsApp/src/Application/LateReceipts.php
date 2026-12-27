<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Application;

use App\Support\Events\EventPublisher;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Modules\WhatsApp\Application\Events\BroadcastProgressed;
use Modules\WhatsApp\Application\Events\MessageStatusChanged;
use Modules\WhatsApp\Application\Jobs\ApplyEarlyStatuses;
use Modules\WhatsApp\Domain\MessageStatus;

/**
 * Messages whose answer never came, and that WhatsApp reports on all the same. A status names Trik's own row (SendTag), so a message that was given up
 * as "may have arrived", and never sent again, gets WhatsApp's id and counts as sent; ApplyEarlyStatuses then moves it on to delivered, read or
 * failed as any other. Such a status waits in `whatsapp_early_statuses` (its `row`), because no message has its id.
 *
 * Only a message that failed without an id, or a single one whose own job asks, is given one: what is on its way keeps waiting for its answer.
 * It runs inside the workspace, so a tag that names a row of another one finds nothing; and the row must be the number's that reported.
 */
final class LateReceipts
{
    /** Statuses looked at in one run. */
    private const int LOOK = 5000;

    /** The id each row was reported under (the first one, when WhatsApp got it twice), and when. */
    private const string REPORTED = <<<'SQL'
        select distinct on (e.statuses ->> 'row') (e.statuses ->> 'row')::uuid as id, e.number_id, e.provider_message_id,
            least((e.statuses ->> 'sent')::timestamptz, (e.statuses ->> 'delivered')::timestamptz, (e.statuses ->> 'read')::timestamptz, (e.statuses ->> 'failed')::timestamptz) as at
        from whatsapp_early_statuses e where e.workspace_id = ? and e.statuses ->> 'row' is not null
        SQL;

    public function __construct(private readonly TenantContext $tenant, private readonly EventPublisher $events) {}

    /** Gives the messages and campaign sends that were given up, and that these statuses name, their id. Returns how many. */
    public function match(): int
    {
        $reported = 'with reported as materialized (select * from ('.self::REPORTED." order by e.statuses ->> 'row', e.id limit ".self::LOOK.') r)';
        $given = " set status = 'sent', provider_message_id = r.provider_message_id, sent_at = coalesce(t.sent_at, r.at), failed_at = null, error = null, updated_at = now() from reported r"
            ." where t.id = r.id and t.number_id = r.number_id and t.status = 'failed' and t.provider_message_id is null and t.created_at >= ?::timestamptz and t.created_at < ?::timestamptz";
        $bindings = [$this->tenant->require(), now()->subDays(WebhookBatchProcessor::STATUS_WINDOW_DAYS)->toIso8601String(), now()->addDay()->toIso8601String()];

        $sends = BroadcastCounters::together(function (BroadcastCounters $counters) use ($reported, $given, $bindings): int {
            $rows = DB::select("{$reported}, moved as (update whatsapp_broadcast_sends t{$given} returning t.broadcast_id) select broadcast_id, count(*) as n from moved group by broadcast_id", $bindings);
            foreach ($rows as $row) {
                $counters->move((string) $row->broadcast_id, 'failed', 'sent', (int) $row->n);
                DB::afterCommit(fn () => $this->events->publish(new BroadcastProgressed($this->tenant->require(), (string) $row->broadcast_id, ['sent' => (int) $row->n])));
            }

            return (int) array_sum(array_column($rows, 'n'));
        });
        $messages = DB::transaction(fn (): array => DB::select("{$reported} update whatsapp_messages t{$given} and t.direction = 'out' returning t.id, t.workspace_id, t.number_id, t.provider_message_id", $bindings), attempts: 3);
        $this->tell($messages);

        return $sends + count($messages);
    }

    /**
     * For the job of a single message that was tried before: has WhatsApp reported on it? Then it is sent, and the job sends nothing. Under the job's lock.
     */
    public function has(string $messageId): bool
    {
        $rows = DB::select('with reported as materialized ('.self::REPORTED." and e.statuses ->> 'row' = ? order by e.statuses ->> 'row', e.id)"
            ." update whatsapp_messages t set status = 'sent', provider_message_id = r.provider_message_id, sent_at = r.at, error = null, updated_at = now() from reported r"
            ." where t.id = r.id and t.number_id = r.number_id and t.status = 'queued' and t.provider_message_id is null returning t.id, t.workspace_id, t.number_id, t.provider_message_id",
            [$this->tenant->require(), $messageId]);
        $this->tell($rows);
        if ($rows !== []) {
            ApplyEarlyStatuses::dispatch($this->tenant->require(), all: true); // delivered, read: now, not at the next minute
        }

        return $rows !== [];
    }

    /** @param array<int, \stdClass> $messages */
    private function tell(array $messages): void
    {
        foreach ($messages as $m) {
            $this->events->publish(new MessageStatusChanged((string) $m->workspace_id, (string) $m->number_id, (string) $m->id, (string) $m->provider_message_id, MessageStatus::Sent));
        }
    }
}
