<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Application;

use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The campaign messages a customer was sent, for the contact timeline (#77): one query per page, newest first, on
 * whatsapp_broadcast_sends_contact_idx (every monthly partition has it).
 */
final class ContactBroadcasts
{
    public function __construct(private readonly TenantContext $tenant) {}

    /**
     * @param  array{0: CarbonImmutable, 1: string}|null  $before  (at, id) of the last event already shown
     * @return list<array{id: string, type: string, at: CarbonImmutable, actor_id: null, data: array<string, mixed>}>
     */
    public function forPhone(string $phone, ?array $before, int $limit): array
    {
        $rows = DB::select(
            'select id, broadcast_id, status, created_at from whatsapp_broadcast_sends where workspace_id = ?::uuid and contact_phone = ?'
            .($before !== null ? ' and (created_at, id) < (?::timestamptz, ?::uuid)' : '')
            .' order by created_at desc, id desc limit ?',
            [$this->tenant->require(), $phone, ...($before !== null ? [$before[0]->format('Y-m-d H:i:s.uP'), $before[1]] : []), $limit],
        );

        return array_values(array_map(function (object $row): array {
            $r = get_object_vars($row);

            return [
                'id' => (string) $r['id'],
                'type' => 'campaign_message',
                'at' => CarbonImmutable::parse((string) $r['created_at'])->utc(),
                'actor_id' => null,
                'data' => ['broadcast_id' => (string) $r['broadcast_id'], 'status' => (string) $r['status']], ];
        }, $rows));
    }

    /**
     * The newest broadcast message (a campaign's: its broadcast id is the campaign's id) WhatsApp accepted for this phone
     * between the two times, for attribution (#129); queued, cancelled and failed ones don't count.
     *
     * @return array{broadcast_id: string, at: CarbonImmutable}|null
     */
    public function lastSentTo(string $phone, CarbonImmutable $from, CarbonImmutable $to): ?array
    {
        // the moment it went out, as the campaign results report (#144) counts it: coalesce(sent_at, created_at)
        $row = DB::selectOne(
            "select broadcast_id, coalesce(sent_at, created_at) as at from whatsapp_broadcast_sends where workspace_id = ?::uuid and contact_phone = ? and status in ('sent', 'delivered', 'read')"
            // created_at bounds the partitions and the contact index (a send is queued at most hours before it goes)
            .' and created_at between ?::timestamptz and ?::timestamptz and coalesce(sent_at, created_at) between ?::timestamptz and ?::timestamptz order by 2 desc limit 1',
            [$this->tenant->require(), $phone, $from->subDay()->format('Y-m-d H:i:s.uP'), $to->format('Y-m-d H:i:s.uP'), $from->format('Y-m-d H:i:s.uP'), $to->format('Y-m-d H:i:s.uP')],
        );

        return $row === null ? null : ['broadcast_id' => (string) $row->broadcast_id, 'at' => CarbonImmutable::parse((string) $row->at)->utc()];
    }
}
