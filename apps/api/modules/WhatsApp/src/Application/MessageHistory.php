<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Application;

use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Pagination\Cursor;
use Modules\WhatsApp\Infrastructure\Models\Message;

/** A customer's conversation messages across the workspace's numbers, newest first (for the inbox). */
final class MessageHistory
{
    /** Cursor columns and their types, for CursorPage::cursor(). */
    public const CURSOR = ['created_at' => 'datetime', 'id' => 'uuid'];

    /** @return CursorPaginator<int, array<string, mixed>> */
    public function forContact(string $contactPhone, int $perPage, ?Cursor $cursor = null): CursorPaginator
    {
        $page = Message::query()
            ->where('contact_phone', $contactPhone)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->cursorPaginate($perPage, cursor: $cursor);

        /** @var CursorPaginator<int, array<string, mixed>> */
        return $page->through(fn (Message $m): array => $m->toApi());
    }

    /**
     * What a customer wrote in one message, for other modules (the address reply, #108): the text, or the location pin
     * (WhatsApp `location`: latitude, longitude, and the place's name and address when they picked one).
     *
     * @return array{from: string, type: string, text: string|null, location: array{latitude: float, longitude: float, name: string|null, address: string|null}|null}|null
     */
    public function inboundContent(string $messageId): ?array
    {
        $m = Message::query()->where('id', $messageId)->where('direction', 'in')->first();
        if ($m === null) {
            return null;
        }
        $body = $m->body;
        $loc = is_array($body['raw']['location'] ?? null) ? $body['raw']['location'] : null;
        $str = fn (mixed $v): ?string => is_string($v) && trim($v) !== '' ? mb_substr(trim($v), 0, 300) : null;

        return [
            'from' => $m->contact_phone,
            'type' => $m->type,
            'text' => $str($body['text'] ?? null),
            'location' => $loc !== null && is_numeric($loc['latitude'] ?? null) && is_numeric($loc['longitude'] ?? null) ? [
                'latitude' => (float) $loc['latitude'], 'longitude' => (float) $loc['longitude'],
                'name' => $str($loc['name'] ?? null), 'address' => $str($loc['address'] ?? null),
            ] : null,
        ];
    }
}
