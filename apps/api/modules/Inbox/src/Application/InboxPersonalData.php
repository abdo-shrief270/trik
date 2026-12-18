<?php

declare(strict_types=1);

namespace Modules\Inbox\Application;

use App\Support\Privacy\DataSubject;
use App\Support\Privacy\PersonalDataSource;
use Modules\Contacts\Application\ContactDirectory;
use Modules\Inbox\Infrastructure\Models\Conversation;
use Modules\Inbox\Infrastructure\Models\Note;

/**
 * Inbox conversations in privacy requests (#293): the export lists the person's conversations and the team's internal
 * notes on them (notes are about the person, so they are theirs to see). A direct erasure (`erase`) deletes the
 * conversations, with their notes, mentions and tags (foreign keys cascade; the badge counters follow by trigger); a
 * store's request leaves them (the seller's own WhatsApp conversation).
 */
final class InboxPersonalData implements PersonalDataSource
{
    public function __construct(private readonly ContactDirectory $contacts) {}

    public function name(): string
    {
        return 'conversations';
    }

    public function expand(DataSubject $subject): DataSubject
    {
        return $subject;
    }

    public function export(DataSubject $subject): array
    {
        $contactIds = $this->contactIds($subject);
        if ($contactIds === []) {
            return [];
        }

        $conversations = Conversation::query()->whereIn('contact_id', $contactIds)->orderBy('created_at')->get();
        $notes = Note::query()->whereIn('conversation_id', $conversations->pluck('id'))->orderBy('created_at')->get()->groupBy('conversation_id');

        return array_values($conversations->map(fn (Conversation $c): array => [
            'status' => $c->status->value,
            'started_at' => $c->created_at?->toIso8601String(),
            'last_message_at' => $c->last_message_at->toIso8601String(),
            'closed_at' => $c->closed_at?->toIso8601String(),
            'notes' => ($notes[$c->id] ?? collect())->map(fn (Note $n): array => ['text' => $n->body, 'at' => $n->created_at->toIso8601String()])->values()->all(),
        ])->all());
    }

    public function redact(DataSubject $subject): int
    {
        if (! $subject->erase) {
            return 0;
        }
        $contactIds = $this->contactIds($subject);

        return $contactIds === [] ? 0 : (int) Conversation::query()->whereIn('contact_id', $contactIds)->delete();
    }

    /** @return list<string> */
    private function contactIds(DataSubject $subject): array
    {
        return $subject->phones === [] ? [] : array_values($this->contacts->idsForPhones($subject->phones));
    }
}
