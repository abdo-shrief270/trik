<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Application;

use App\Support\Tenancy\TenantContext;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;

/**
 * Which customers got a campaign message lately (Automations' "campaign reply" trigger, WP21): the newest broadcast
 * send (sent, delivered or read) to each phone since a moment. One query for a batch of phones, on
 * `whatsapp_broadcast_sends_contact_idx`, the monthly partitions pruned by the time bound.
 */
final class CampaignRecipients
{
    public function __construct(private readonly TenantContext $tenant) {}

    /**
     * @param  list<string>  $phones
     * @return array<string, array{campaign_id: string, at: string}> phone => the newest campaign message
     */
    public function recent(array $phones, DateTimeInterface $since): array
    {
        $phones = array_values(array_unique($phones));
        if ($phones === []) {
            return [];
        }
        $marks = implode(',', array_fill(0, count($phones), '?'));
        $rows = DB::select(
            'select distinct on (contact_phone) contact_phone, broadcast_id, created_at from whatsapp_broadcast_sends'
            ." where workspace_id = ? and contact_phone in ({$marks}) and created_at >= ? and status in ('sent', 'delivered', 'read')"
            .' order by contact_phone, created_at desc',
            [$this->tenant->require(), ...$phones, $since],
        );
        $out = [];
        foreach ($rows as $r) {
            $out[(string) $r->contact_phone] = ['campaign_id' => (string) $r->broadcast_id, 'at' => (string) $r->created_at];
        }

        return $out;
    }
}
