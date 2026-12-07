<?php

declare(strict_types=1);

namespace Modules\Support\Application;

use App\Support\Http\Problem;
use App\Support\Sharding\Catalog;
use Illuminate\Support\Str;
use Modules\Support\Domain\TicketStatus;
use stdClass;

/**
 * A seller's side of the help desk (D1): open a request from the app, see their own tickets, reply. They never see
 * internal notes, other sellers' tickets, or which staff member's email answered.
 */
final class SellerTickets
{
    /**
     * @param  array<string, string>  $context  diagnostic context from the app: never customer data
     * @return array<string, mixed>
     */
    public function open(string $userId, ?string $workspaceId, string $subject, string $body, array $context): array
    {
        $id = (string) Str::uuid7();
        Catalog::transaction(function () use ($id, $userId, $workspaceId, $subject, $body, $context): void {
            Catalog::table('support_tickets')->insert([
                'id' => $id, 'requester_id' => $userId, 'workspace_id' => $workspaceId, 'channel' => 'app',
                'subject' => trim($subject), 'context' => json_encode($context), 'last_seller_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->event($id, 'message', 'seller', $userId, $body);
        });

        return $this->show($userId, $id);
    }

    /** @return list<array<string, mixed>> newest first */
    public function mine(string $userId): array
    {
        return array_values(Catalog::table('support_tickets')->where('requester_id', $userId)->orderByDesc('updated_at')->limit(50)->get()
            ->map(fn (stdClass $t): array => TicketPresenter::ticket($t))->all());
    }

    /** @return array<string, mixed> */
    public function show(string $userId, string $id): array
    {
        $t = $this->own($userId, $id);

        return [...TicketPresenter::ticket($t), 'events' => TicketPresenter::events($id, staff: false)];
    }

    /** @return array<string, mixed> A reply reopens a waiting or solved ticket; a closed one stays closed. */
    public function reply(string $userId, string $id, string $body): array
    {
        $t = $this->own($userId, $id);
        if ($t->status === TicketStatus::Closed->value) {
            throw Problem::make(409, 'ticket-closed', 'This request is closed. Open a new one.');
        }
        Catalog::transaction(function () use ($t, $userId, $body): void {
            $this->event((string) $t->id, 'message', 'seller', $userId, $body);
            Catalog::table('support_tickets')->where('id', $t->id)->update([
                'status' => $t->status === TicketStatus::New->value ? 'new' : 'open', 'last_seller_at' => now(), 'solved_at' => null, 'updated_at' => now(),
            ]);
        });

        return $this->show($userId, $id);
    }

    private function own(string $userId, string $id): stdClass
    {
        return Catalog::table('support_tickets')->where('id', $id)->where('requester_id', $userId)->first() ?? throw Problem::notFound();
    }

    /** @param array<string, mixed> $data */
    private function event(string $ticketId, string $kind, string $authorType, ?string $authorId, ?string $body, array $data = []): void
    {
        Catalog::table('support_ticket_events')->insert([
            'id' => (string) Str::uuid7(), 'ticket_id' => $ticketId, 'kind' => $kind, 'author_type' => $authorType,
            'author_id' => $authorId, 'body' => $body !== null ? trim($body) : null, 'data' => json_encode($data), 'created_at' => now(),
        ]);
    }
}
