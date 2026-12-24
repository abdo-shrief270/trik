<?php

declare(strict_types=1);

namespace Modules\Support\Application;

use App\Support\Sharding\Catalog;
use Illuminate\Support\Carbon;
use stdClass;

/** How tickets and their events are shown: to the seller (no internal notes, no staff emails) or to staff. */
final class TicketPresenter
{
    /** @return array<string, mixed> */
    public static function ticket(stdClass $t): array
    {
        return [
            'id' => (string) $t->id, 'number' => (int) $t->number, 'subject' => (string) $t->subject, 'status' => (string) $t->status,
            'priority' => (string) $t->priority, 'channel' => (string) $t->channel,
            'workspace_id' => $t->workspace_id !== null ? (string) $t->workspace_id : null,
            'created_at' => self::iso($t->created_at), 'updated_at' => self::iso($t->updated_at),
        ];
    }

    /**
     * The conversation. Sellers see messages only, with staff named by first name ("Mona from Trik support"); staff
     * see everything, with emails.
     *
     * @return list<array<string, mixed>>
     */
    public static function events(string $ticketId, bool $staff): array
    {
        $rows = Catalog::table('support_ticket_events as e')->leftJoin('users as u', 'u.id', '=', 'e.author_id')
            ->where('e.ticket_id', $ticketId)->when(! $staff, fn ($q) => $q->where('e.kind', 'message'))
            ->orderBy('e.created_at')->orderBy('e.id')
            ->get(['e.id', 'e.kind', 'e.author_type', 'e.body', 'e.data', 'e.created_at', 'u.name', 'u.email']);

        return array_values($rows->map(function (stdClass $e) use ($staff): array {
            $name = $e->name !== null ? (string) $e->name : null;
            $out = [
                'id' => (string) $e->id, 'kind' => (string) $e->kind, 'author_type' => (string) $e->author_type,
                'author' => $e->author_type === 'staff' && ! $staff ? self::firstName($name) : $name,
                'body' => $e->body !== null ? (string) $e->body : null, 'at' => self::iso($e->created_at),
            ];
            if ($staff) {
                $out['author_email'] = $e->email !== null ? (string) $e->email : null;
                $out['data'] = (object) json_decode((string) $e->data, true);
            }

            return $out;
        })->all());
    }

    public static function firstName(?string $name): string
    {
        $first = trim(explode(' ', trim((string) $name))[0] ?? '');

        return $first !== '' ? mb_substr($first, 0, 60) : 'Trik support';
    }

    public static function iso(mixed $v): ?string
    {
        return $v !== null ? Carbon::parse((string) $v)->utc()->toIso8601String() : null;
    }
}
