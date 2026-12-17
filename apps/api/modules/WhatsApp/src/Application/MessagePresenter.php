<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Application;

use Modules\Media\Application\MediaLibrary;
use Modules\WhatsApp\Infrastructure\Models\Message;

/**
 * Messages in the API shape with what they point at (#65): their stored files and the messages they quote or react to,
 * read for a whole page at once (two queries, whatever its size).
 */
final class MessagePresenter
{
    public function __construct(private readonly MediaLibrary $media) {}

    /**
     * @param  iterable<Message>  $messages
     * @return list<array<string, mixed>>
     */
    public function present(iterable $messages): array
    {
        $list = is_array($messages) ? array_values($messages) : iterator_to_array($messages, false);
        $files = array_values(array_filter(array_map(fn (Message $m): ?string => $m->attachmentId(), $list)));
        $attachments = $files === [] ? [] : $this->media->summaries($files);

        $byPhone = [];
        foreach ($list as $m) {
            if (($target = $m->quotedProviderId()) !== null) {
                $byPhone[$m->contact_phone][] = $target;
            }
        }
        $quoted = [];
        foreach ($byPhone as $phone => $ids) {
            $rows = Message::query()->where('contact_phone', (string) $phone)->whereIn('provider_message_id', array_values(array_unique($ids)))
                ->limit(200)->get(['id', 'provider_message_id', 'direction', 'type', 'body', 'created_at']);
            foreach ($rows as $row) {
                $quoted[(string) $row->provider_message_id] = [
                    'id' => $row->id, 'provider_message_id' => $row->provider_message_id, 'direction' => $row->direction->value,
                    'type' => $row->type, 'preview' => self::preview($row),
                ];
            }
        }

        return array_map(fn (Message $m): array => $m->toApi($attachments, $quoted), $list);
    }

    /** @return array<string, mixed> */
    public function one(Message $message): array
    {
        return $this->present([$message])[0];
    }

    private static function preview(Message $m): ?string
    {
        $body = $m->body;
        $text = $body['text'] ?? null;
        $text = match (true) {
            is_string($text) => $text,
            is_array($text) && is_string($text['body'] ?? null) => $text['body'],
            is_string(data_get($body, 'interactive.body.text')) => data_get($body, 'interactive.body.text'),
            is_string(data_get($body, $m->type.'.caption')) => data_get($body, $m->type.'.caption'),
            is_string(data_get($body, 'template.name')) => data_get($body, 'template.name'),
            default => null,
        };

        return is_string($text) ? mb_substr($text, 0, 200) : null;
    }
}
