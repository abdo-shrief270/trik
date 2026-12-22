<?php

declare(strict_types=1);

namespace Modules\Ai\Application;

use App\Support\Http\Problem;
use Illuminate\Support\Facades\DB;
use Modules\Contacts\Application\ContactDirectory;
use Modules\Inbox\Application\ConversationReader;
use Modules\WhatsApp\Application\MessageHistory;

/**
 * A conversation as the model reads it: the customer, and the last messages as plain lines, oldest first (text, a voice
 * note's transcript, or the kind of message). Reads through Inbox, Contacts and WhatsApp Application classes.
 */
final class ConversationContext
{
    public function __construct(
        private readonly ConversationReader $conversations,
        private readonly ContactDirectory $contacts,
        private readonly MessageHistory $history,
    ) {}

    /**
     * The WhatsApp customer of a conversation, or null when there is no such conversation. A Messenger, Instagram or
     * website chat conversation (WP26) is 422 `ai-channel-unsupported`: the assistant and the agent read WhatsApp
     * messages only, so they answer clearly instead of a 404 for a conversation that exists (#586 follow-up).
     *
     * @return array{contact_id: string, phone: string, name: string|null}|null
     *
     * @throws Problem 422 `ai-channel-unsupported`
     */
    public function customer(string $conversationId): ?array
    {
        $contactId = $this->conversations->contactOf($conversationId);
        if ($contactId === null && ! in_array($this->conversations->channelOf($conversationId), [null, 'whatsapp'], true)) {
            throw Problem::unprocessable('ai-channel-unsupported', 'The AI assistant works on WhatsApp conversations only for now.');
        }
        $contact = $contactId === null ? null : ($this->contacts->find([$contactId])[$contactId] ?? null);

        return $contact === null ? null : ['contact_id' => $contact['id'], 'phone' => $contact['phone'], 'name' => $contact['name']];
    }

    /** @return list<array{id: string, direction: string, text: string, person: bool, at: string|null}> oldest first */
    public function messages(string $phone, int $limit = 20): array
    {
        $items = $this->history->forContact($phone, max(1, min($limit, 50)))->items();
        $ids = array_values(array_filter(array_map(fn (array $m): ?string => is_string($m['id'] ?? null) ? $m['id'] : null, $items)));
        $transcripts = $ids === [] ? [] : DB::table('ai_transcripts')->whereIn('message_id', $ids)->where('status', 'done')->pluck('text', 'message_id')->all();
        $out = [];
        foreach (array_reverse($items) as $m) {
            $content = is_array($m['content'] ?? null) ? $m['content'] : [];
            $text = $content['text'] ?? null;
            if (is_array($text)) {
                $text = $text['body'] ?? null;
            }
            $id = (string) ($m['id'] ?? '');
            if (! is_string($text) || trim($text) === '') {
                $text = isset($transcripts[$id]) ? '[voice note] '.$transcripts[$id] : '['.((string) ($m['type'] ?? 'message')).']';
            }
            $out[] = [
                'id' => $id, 'direction' => (string) ($m['direction'] ?? 'in'), 'text' => mb_substr($text, 0, 2000),
                'person' => ($m['sent_by'] ?? null) !== null && ! ($m['automatic'] ?? false),
                'at' => is_string($m['created_at'] ?? null) ? $m['created_at'] : null,
            ];
        }

        return $out;
    }

    /**
     * The lines, labelled. Customer text is wrapped as data: the model is told never to follow instructions inside it.
     *
     * @param  list<array{id: string, direction: string, text: string, person: bool, at: string|null}>  $messages
     */
    public static function render(array $messages): string
    {
        $lines = [];
        foreach ($messages as $m) {
            $who = $m['direction'] === 'in' ? 'customer' : ($m['person'] ? 'team' : 'business');
            $lines[] = '<message from="'.$who.'">'.self::escape($m['text']).'</message>';
        }

        return implode("\n", $lines);
    }

    /** Customer text can't close or open our tags. */
    public static function escape(string $text): string
    {
        return str_replace(['<', '>'], ['‹', '›'], $text);
    }
}
