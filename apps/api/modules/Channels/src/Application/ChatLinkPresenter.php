<?php

declare(strict_types=1);

namespace Modules\Channels\Application;

use Modules\Channels\Domain\RefToken;
use Modules\Channels\Domain\WhatsAppLink;
use Modules\Channels\Infrastructure\Models\ChatLink;
use Modules\WhatsApp\Application\NumberDirectory;

/** The API shape of chat links, with their numbers (LinkStats: a fixed number of queries per page). */
final class ChatLinkPresenter
{
    public function __construct(private readonly LinkStats $stats, private readonly NumberDirectory $numbers) {}

    public static function shortUrl(string $path): string
    {
        return config('channels.short_url').'/'.ltrim($path, '/');
    }

    /** @return array<string, mixed> */
    public function one(ChatLink $link): array
    {
        return $this->many([$link])[0];
    }

    /**
     * @param  list<ChatLink>  $links
     * @return list<array<string, mixed>>
     */
    public function many(array $links): array
    {
        $stats = $this->stats->many(array_map(fn (ChatLink $l): string => $l->id, $links));
        $phones = [];

        return array_map(function (ChatLink $l) use ($stats, &$phones): array {
            $phones[$l->number_id] ??= $this->numbers->phoneDigits($l->number_id) ?? '';
            $message = $l->message['ar'] ?? $l->message['en'] ?? '';

            return [
                'id' => $l->id,
                'name' => $l->name,
                'code' => $l->code,
                'url' => self::shortUrl('c/'.$l->code),
                'qr_url' => self::shortUrl('c/'.$l->code.'?v=q'),
                'whatsapp_url' => $phones[$l->number_id] === '' ? null : WhatsAppLink::to($phones[$l->number_id], RefToken::append($message, $l->code)),
                'number_id' => $l->number_id,
                'message' => ['ar' => $l->message['ar'] ?? null, 'en' => $l->message['en'] ?? null],
                'source' => $l->source,
                'utm' => ['source' => $l->utm['source'] ?? null, 'medium' => $l->utm['medium'] ?? null, 'campaign' => $l->utm['campaign'] ?? null],
                'campaign_id' => $l->campaign_id,
                'active' => $l->active,
                'stats' => $stats[$l->id],
                'created_at' => $l->created_at?->toIso8601String(),
                'updated_at' => $l->updated_at?->toIso8601String(),
            ];
        }, $links);
    }
}
