<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Application;

use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Pagination\Cursor;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Modules\WhatsApp\Domain\Direction;
use Modules\WhatsApp\Domain\MessageStatus;
use Modules\WhatsApp\Infrastructure\Models\Message;

/** A customer's conversation messages across the workspace's numbers, newest first (for the inbox). */
final class MessageHistory
{
    /** Cursor columns and their types, for CursorPage::cursor(). */
    public const CURSOR = ['created_at' => 'datetime', 'id' => 'uuid'];

    /**
     * @param  string|list<string>  $contactPhone  one phone, or every phone of a merged customer (#236)
     * @return CursorPaginator<int, array<string, mixed>>
     */
    public function forContact(string|array $contactPhone, int $perPage, ?Cursor $cursor = null): CursorPaginator
    {
        $phones = array_values(array_unique((array) $contactPhone));
        $page = Message::query()
            ->when(count($phones) === 1, fn ($q) => $q->where('contact_phone', $phones[0]), fn ($q) => $q->whereIn('contact_phone', $phones))
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->cursorPaginate($perPage, cursor: $cursor);
        // the page's files and quoted messages in two queries (#65)
        $shaped = app(MessagePresenter::class)->present($page->items());
        $i = 0;

        /** @var CursorPaginator<int, array<string, mixed>> */
        return $page->through(function () use ($shaped, &$i): array {
            return $shaped[$i++];
        });
    }

    /**
     * Customers whose messages contain the text (#69), newest conversation first: whatsapp_search_message_phones, a
     * narrow definer function on the trigram index (row-level security keeps `like` away from indexes), over the last
     * $days days (partitions outside are pruned). Arabic letter forms, diacritics and digits are normalised.
     *
     * @return list<string> contact phones, at most $limit
     */
    public function searchContactPhones(string $text, int $days = 180, int $limit = 200): array
    {
        $phones = DB::table(DB::raw('whatsapp_search_message_phones(?, ?::timestamptz, ?) as phone'))
            ->addBinding([$text, now()->subDays($days)->format(DATE_ATOM), $limit], 'from')
            ->pluck('phone');

        return array_values($phones->map(fn (mixed $phone): string => (string) $phone)->all());
    }

    /**
     * For an inbox search's page of customers (#548): each one's newest message whose text contains the search, in the
     * last $days days (whatsapp_search_message_matches, the same narrow definer function's rules as the search itself).
     *
     * @param  list<string>  $phones  at most 200
     * @return array<string, array{message_id: string, at: string, text: string}> contact phone => the match
     */
    public function latestMatches(string $text, array $phones, int $days = 180): array
    {
        if ($phones === [] || mb_strlen(trim($text)) < 3) {
            return [];
        }
        $rows = DB::select('select * from whatsapp_search_message_matches(?, ?::timestamptz, ?::varchar[])',
            [$text, now()->subDays($days)->format(DATE_ATOM), '{'.implode(',', array_map(fn (string $p): string => '"'.addcslashes($p, '"\\').'"', array_slice($phones, 0, 200))).'}']);

        $out = [];
        foreach ($rows as $row) {
            $r = (array) $row;
            $out[(string) $r['contact_phone']] = ['message_id' => (string) $r['message_id'], 'at' => Carbon::parse((string) $r['created_at'])->utc()->toIso8601String(), 'text' => (string) $r['body_text']];
        }

        return $out;
    }

    /**
     * The collision guard (#63): the newest message to this customer sent after the one the agent last saw, by anyone
     * but them (a teammate, an automation). Null when there is none.
     *
     * @param  string|list<string>  $contactPhone  one phone, or every phone of a merged customer (#236)
     * @return array<string, mixed>|null
     *
     * @throws InvalidArgumentException when $lastSeenId is not a message of this customer
     */
    public function newerReplyByOthers(string|array $contactPhone, string $lastSeenId, ?string $userId): ?array
    {
        $phones = array_values(array_unique((array) $contactPhone));
        $seen = Message::query()->whereIn('contact_phone', $phones)->where('id', $lastSeenId)->first(['id', 'created_at']);
        if ($seen === null || $seen->created_at === null) {
            throw new InvalidArgumentException('That message is not part of this conversation.');
        }

        $newer = Message::query()
            ->whereIn('contact_phone', $phones)
            ->where('direction', Direction::Outbound->value)
            ->where(fn ($q) => $q->where('created_at', '>', $seen->created_at)
                ->orWhere(fn ($q) => $q->where('created_at', $seen->created_at)->where('id', '>', $seen->id)))
            ->where(fn ($q) => $q->whereNull('sent_by')->when($userId !== null, fn ($q) => $q->orWhere('sent_by', '!=', $userId)))
            ->orderByDesc('created_at')->orderByDesc('id')
            ->first();

        return $newer === null ? null : app(MessagePresenter::class)->one($newer);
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

    /**
     * A customer's file message for other modules (voice note transcripts, AI, WP22): its type, the stored file (null
     * while it downloads, or when it couldn't be stored) and the customer's phone. Null for an outbound message or an
     * unknown id.
     *
     * @return array{type: string, media_id: string|null, attachment_status: string|null, contact_phone: string}|null
     */
    public function inboundMedia(string $messageId): ?array
    {
        $m = Message::query()->where('id', $messageId)->where('direction', 'in')->first(['id', 'type', 'body', 'contact_phone']);
        if ($m === null) {
            return null;
        }
        $status = $m->body['attachment_status'] ?? null;

        return ['type' => $m->type, 'media_id' => $m->attachmentId(), 'attachment_status' => is_string($status) ? $status : null, 'contact_phone' => $m->contact_phone];
    }

    /**
     * Why an outgoing message failed, as the provider's error code (`131026`: not on WhatsApp), for other modules (#198).
     * The send's own error, or the first of the status webhook's errors; null when there is none.
     */
    public function failureCode(string $messageId): ?string
    {
        $error = Message::query()->where('id', $messageId)->where('direction', 'out')->value('error');
        $error = is_string($error) ? json_decode($error, true) : $error;
        if (! is_array($error)) {
            return null;
        }
        $code = $error['code'] ?? ($error['provider_errors'][0]['code'] ?? null);

        return is_scalar($code) && (string) $code !== '' ? (string) $code : null;
    }

    /** failureCode() as a cause (BroadcastFailures::CAUSES); `other` when the code is unknown or there is none. */
    public function failureCause(string $messageId): string
    {
        $code = $this->failureCode($messageId);
        foreach ($code === null ? [] : BroadcastFailures::CAUSES as $cause => $codes) {
            if (in_array($code, $codes, true)) {
                return $cause;
            }
        }

        return 'other';
    }

    /**
     * Where an outgoing message is on its way (the confirmation ladder waits for one that is still being tried): when it
     * was logged, whether it is still queued, and when WhatsApp took it. Null for an unknown id or one that failed.
     *
     * @return array{at: Carbon, queued: bool, sent_at: Carbon|null}|null
     */
    public function sending(string $messageId): ?array
    {
        $m = Message::query()->where('id', $messageId)->where('direction', Direction::Outbound->value)->first(['id', 'status', 'created_at', 'sent_at']);

        return $m?->created_at === null || $m->status === MessageStatus::Failed ? null : ['at' => Carbon::instance($m->created_at), 'queued' => $m->status === MessageStatus::Queued,
            'sent_at' => $m->sent_at === null ? null : Carbon::instance($m->sent_at)];
    }

    /**
     * True when WhatsApp took at least one of these outgoing messages (neither failed nor still queued).
     *
     * @param  list<string>  $messageIds
     */
    public function anySent(array $messageIds): bool
    {
        return Message::query()->whereIn('id', $messageIds)->where('direction', Direction::Outbound->value)
            ->whereNotIn('status', [MessageStatus::Queued->value, MessageStatus::Failed->value])->exists();
    }

    /**
     * Of a merged customer's phones (#236), the one they last wrote from (replies go there: its 24-hour window is the
     * open one); null when none of them wrote. One indexed lookup per phone.
     *
     * @param  list<string>  $phones
     */
    public function lastInboundPhone(array $phones): ?string
    {
        $latest = null;
        $phone = null;
        foreach (array_values(array_unique($phones)) as $p) {
            $at = Message::query()->where('contact_phone', $p)->where('direction', Direction::Inbound->value)->max('created_at');
            if ($at !== null && ($latest === null || (string) $at > $latest)) {
                [$latest, $phone] = [(string) $at, $p];
            }
        }

        return $phone;
    }

    /**
     * When this phone last wrote to the workspace, within the last `$days` (a privacy request made in the customer's
     * own WhatsApp chat, #293). The contact index; partitions older than the window are pruned.
     */
    public function lastInboundAt(string $contactPhone, int $days = 30): ?Carbon
    {
        $at = Message::query()->where('contact_phone', $contactPhone)->where('direction', Direction::Inbound->value)
            ->where('created_at', '>=', now()->subDays($days))->max('created_at');

        return $at === null ? null : Carbon::parse((string) $at);
    }

    /**
     * The message a customer's reply quotes (WhatsApp's `context`), for other modules that sent several questions to the
     * same customer (the delivery rescue's address reply, #196): its id in this workspace, when it was sent from the
     * same number to the same customer within the last $days; null for an unquoted reply or an unknown message.
     */
    public function quotedMessageId(string $messageId, int $days = 7): ?string
    {
        $m = Message::query()->where('id', $messageId)->where('direction', Direction::Inbound->value)->first(['id', 'number_id', 'contact_phone', 'direction', 'type', 'body']);
        $target = $m?->quotedProviderId();
        if ($m === null || $target === null) {
            return null;
        }
        $id = Message::query()->where('number_id', $m->number_id)->where('provider_message_id', $target)
            ->where('contact_phone', $m->contact_phone)->where('created_at', '>=', now()->subDays($days))->value('id');

        return is_string($id) ? $id : null;
    }
}
