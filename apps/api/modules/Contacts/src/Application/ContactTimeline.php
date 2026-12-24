<?php

declare(strict_types=1);

namespace Modules\Contacts\Application;

use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Pagination\Cursor;
use Illuminate\Support\Facades\DB;
use Modules\Contacts\Infrastructure\Models\Contact;
use Modules\Inbox\Application\ConversationReader;
use Modules\Orders\Application\OrderActivity;
use Modules\WhatsApp\Application\ContactBroadcasts;

/**
 * A contact's activity across modules (#77), newest first. Each source answers its own next page below the cursor
 * (one indexed query each: conversations, order milestones, consent, campaign messages, the contact's own events,
 * inbox notes for those who see the inbox), and the pages are merged: a page costs six queries whatever the history, never one per item. Keyset on (at, id).
 */
final class ContactTimeline
{
    public function __construct(
        private readonly TenantContext $tenant,
        private readonly ConversationReader $conversations,
        private readonly OrderActivity $orders,
        private readonly ContactBroadcasts $broadcasts,
        private readonly ContactActivity $activity,
    ) {}

    /**
     * @return array{items: list<array{id: string, type: string, at: string, actor_id: string|null, data: array<string, mixed>}>, next: string|null}
     */
    public function page(Contact $contact, ?Cursor $cursor, int $perPage, bool $withNotes): array
    {
        $before = null;
        if ($cursor !== null) {
            $before = [CarbonImmutable::parse((string) $cursor->parameter('at'))->utc(), (string) $cursor->parameter('id')];
        }
        $take = $perPage + 1;

        $events = [
            ...$this->conversations->activityForContact($contact->id, $before, $take),
            ...$this->orders->forContact($contact->id, $before, $take),
            ...$this->consents($contact->id, $before, $take),
            ...$this->broadcasts->forPhone($contact->phone, $before, $take),
            ...$this->activity->forContact($contact->id, $before, $take),
            ...($withNotes ? $this->conversations->notesForContact($contact->id, $before, $take) : []),
        ];
        usort($events, fn (array $a, array $b): int => [$b['at'], $b['id']] <=> [$a['at'], $a['id']]);

        $more = count($events) > $perPage;
        $events = array_slice($events, 0, $perPage);
        $last = $events[count($events) - 1] ?? null;

        return [
            'items' => array_map(fn (array $e): array => [
                'id' => $e['id'],
                'type' => $e['type'],
                'at' => $e['at']->toIso8601ZuluString('microsecond'),
                'actor_id' => $e['actor_id'],
                'data' => (object) $e['data'],
            ], $events),
            'next' => $more && $last !== null ? (new Cursor(['at' => $last['at']->format('Y-m-d\TH:i:s.uP'), 'id' => $last['id']]))->encode() : null,
        ];
    }

    /**
     * @param  array{0: CarbonImmutable, 1: string}|null  $before
     * @return list<array{id: string, type: string, at: CarbonImmutable, actor_id: string|null, data: array<string, mixed>}>
     */
    private function consents(string $contactId, ?array $before, int $limit): array
    {
        $rows = DB::select(
            'select id, purpose, status, source, actor_id, created_at from contacts_consents where workspace_id = ?::uuid and contact_id = ?::uuid'
            .($before !== null ? ' and (created_at, id) < (?::timestamptz, ?::uuid)' : '')
            .' order by created_at desc, id desc limit ?',
            [$this->tenant->require(), $contactId, ...($before !== null ? [$before[0]->format('Y-m-d H:i:s.uP'), $before[1]] : []), $limit],
        );

        return array_values(array_map(function (object $row): array {
            $r = get_object_vars($row);

            return [
                'id' => (string) $r['id'],
                'type' => $r['status'] === 'granted' ? 'consent_granted' : 'consent_revoked',
                'at' => CarbonImmutable::parse((string) $r['created_at'])->utc(),
                'actor_id' => $r['actor_id'] !== null ? (string) $r['actor_id'] : null,
                'data' => ['purpose' => (string) $r['purpose'], 'source' => (string) $r['source']], ];
        }, $rows));
    }
}
