<?php

declare(strict_types=1);

namespace Modules\Channels\Domain\Meta;

/**
 * Reads one entry of a Meta webhook (Messenger: `object: page`, Instagram: `object: instagram`) for one account into
 * messages, receipts and comments. Unknown shapes are skipped, never fatal: Meta adds fields and event types.
 *
 * `accountIds` are the account's own ids (the Page id, the Instagram account id): a message from one of them is an
 * echo, and a comment by one of them is the business's own reply (never queued, never answered automatically).
 */
final class MetaWebhook
{
    private const int MAX_TEXT = 8000;

    /**
     * @param  array<mixed>  $entry
     * @param  list<string>  $accountIds
     * @return array{messages: list<InboundMessage>, receipts: list<Receipt>, comments: list<InboundComment>, posts: list<InboundPost>}
     */
    public static function parse(string $kind, array $entry, array $accountIds): array
    {
        $out = ['messages' => [], 'receipts' => [], 'comments' => [], 'posts' => []];

        foreach (self::list($entry['messaging'] ?? []) as $event) {
            $sender = self::id($event['sender'] ?? null);
            $recipient = self::id($event['recipient'] ?? null);
            if ($sender === null || $recipient === null) {
                continue;
            }
            $ts = self::millis($event['timestamp'] ?? null);

            if (is_array($event['message'] ?? null)) {
                $m = $event['message'];
                $echo = ($m['is_echo'] ?? false) === true || in_array($sender, $accountIds, true);
                $message = self::message($m, $echo ? $recipient : $sender, $echo, $ts);
                if ($message !== null) {
                    $out['messages'][] = $message;
                }
            } elseif (is_array($event['postback'] ?? null)) {
                $p = $event['postback'];
                $mid = self::str($p['mid'] ?? null, 200) ?? 'postback.'.$sender.'.'.$ts;
                $out['messages'][] = new InboundMessage($mid, $sender, false, 'postback', array_filter([
                    'text' => self::str($p['title'] ?? null, 1000),
                    'payload' => self::str($p['payload'] ?? null, 1000),
                ], fn ($v) => $v !== null), $ts);
            } elseif (is_array($event['read'] ?? null)) {
                $out['receipts'][] = new Receipt($sender, 'read', self::int($event['read']['watermark'] ?? null), self::str($event['read']['mid'] ?? null, 200));
            } elseif (is_array($event['delivery'] ?? null)) {
                $out['receipts'][] = new Receipt($sender, 'delivered', self::int($event['delivery']['watermark'] ?? null), null);
            } elseif (is_array($event['reaction'] ?? null)) {
                $r = $event['reaction'];
                $target = self::str($r['mid'] ?? null, 200);
                if ($target !== null && ($r['action'] ?? 'react') === 'react') {
                    $out['messages'][] = new InboundMessage('reaction.'.$target.'.'.$sender.'.'.$ts, $sender, false, 'reaction', array_filter([
                        'emoji' => self::str($r['emoji'] ?? $r['reaction'] ?? null, 40),
                        'reply_to' => $target,
                    ], fn ($v) => $v !== null), $ts);
                }
            }
        }

        foreach (self::list($entry['changes'] ?? []) as $change) {
            $value = is_array($change['value'] ?? null) ? $change['value'] : [];
            $comment = match ($change['field'] ?? null) {
                'feed' => $kind === 'messenger' ? self::pageComment($value) : null,
                'comments' => $kind === 'instagram' ? self::instagramComment($value) : null,
                default => null,
            };
            if ($comment !== null && ! in_array($comment->authorId, $accountIds, true)) {
                $out['comments'][] = $comment;
            }
            $post = ($change['field'] ?? null) === 'feed' && $kind === 'messenger' ? self::pagePost($value, $accountIds) : null;
            if ($post !== null) {
                $out['posts'][] = $post;
            }
        }

        return $out;
    }

    /** @param array<mixed> $m */
    private static function message(array $m, string $customer, bool $echo, int $ts): ?InboundMessage
    {
        $mid = self::str($m['mid'] ?? null, 200);
        if ($mid === null || ($m['is_deleted'] ?? false) === true) {
            return null;
        }
        $body = [];
        $type = 'text';
        $text = self::str($m['text'] ?? null, self::MAX_TEXT);
        if ($text !== null) {
            $body['text'] = $text;
        }
        $attachments = [];
        foreach (self::list($m['attachments'] ?? []) as $a) {
            $kind = self::str($a['type'] ?? null, 30) ?? 'file';
            $attachments[] = array_filter(['type' => $kind, 'url' => self::url($a['payload']['url'] ?? null)], fn ($v) => $v !== null);
        }
        if ($attachments !== []) {
            $body['attachments'] = array_slice($attachments, 0, 10);
            $first = $attachments[0]['type'];
            $type = match ($first) {
                'story_mention' => 'story_mention',
                'image', 'video', 'audio', 'file' => $first,
                default => 'share', // reels, posts, links, templates
            };
        }
        $story = $m['reply_to']['story'] ?? null;
        if (is_array($story)) {
            $type = 'story_reply';
            $body['story'] = array_filter(['id' => self::str($story['id'] ?? null, 100), 'url' => self::url($story['url'] ?? null)], fn ($v) => $v !== null);
        } elseif (is_string($m['reply_to']['mid'] ?? null)) {
            $body['reply_to'] = self::str($m['reply_to']['mid'], 200);
        }
        if (is_string($m['quick_reply']['payload'] ?? null)) {
            $body['payload'] = self::str($m['quick_reply']['payload'], 1000);
        }
        if (($m['is_unsupported'] ?? false) === true && $body === []) {
            $type = 'unsupported';
        }
        if ($body === [] && $type === 'text') {
            $type = 'unsupported';
        }

        return new InboundMessage($mid, $customer, $echo, $type, $body, $ts);
    }

    /** @param array<mixed> $v a Page's `feed` change: only new comments */
    private static function pageComment(array $v): ?InboundComment
    {
        if (($v['item'] ?? null) !== 'comment' || ($v['verb'] ?? null) !== 'add') {
            return null;
        }
        $id = self::str($v['comment_id'] ?? null, 100);
        if ($id === null) {
            return null;
        }
        $post = self::str($v['post_id'] ?? null, 100);
        $parent = self::str($v['parent_id'] ?? null, 100);

        return new InboundComment($id, $post, $parent === $post ? null : $parent, self::id($v['from'] ?? null), self::str($v['from']['name'] ?? null, 120),
            self::str($v['message'] ?? null, self::MAX_TEXT) ?? '', self::int($v['created_time'] ?? null) ?? time());
    }

    /**
     * What a Page's `feed` change says about one of its own posts (W16): a new or edited post carries its text and
     * picture, a comment the post's address. A visitor's post on the Page is not the business's: skipped.
     *
     * @param  array<mixed>  $v
     * @param  list<string>  $accountIds
     */
    private static function pagePost(array $v, array $accountIds): ?InboundPost
    {
        $id = self::str($v['post_id'] ?? null, 100);
        if ($id === null) {
            return null;
        }
        if (($v['item'] ?? null) === 'comment') {
            $permalink = self::url($v['post']['permalink_url'] ?? null);

            return $permalink === null ? null : new InboundPost($id, null, null, $permalink, null);
        }
        if (! in_array($v['item'] ?? null, ['status', 'post', 'photo', 'video', 'share'], true) || ! in_array($v['verb'] ?? null, ['add', 'edit', 'edited'], true)
            || ! in_array(self::id($v['from'] ?? null), $accountIds, true)) {
            return null;
        }
        // `link` is the photo itself on a photo post, a web page on the others; albums list their photos
        $photos = is_array($v['photos'] ?? null) ? array_values($v['photos']) : [];

        return new InboundPost($id, self::str($v['message'] ?? null, 2000), self::url($v['item'] === 'photo' ? ($v['link'] ?? null) : ($photos[0] ?? null)),
            self::url($v['permalink_url'] ?? null), self::int($v['created_time'] ?? null));
    }

    /** @param array<mixed> $v an Instagram `comments` change */
    private static function instagramComment(array $v): ?InboundComment
    {
        $id = self::str($v['id'] ?? null, 100);
        if ($id === null) {
            return null;
        }

        return new InboundComment($id, self::str($v['media']['id'] ?? null, 100), self::str($v['parent_id'] ?? null, 100), self::id($v['from'] ?? null),
            self::str($v['from']['username'] ?? null, 120), self::str($v['text'] ?? null, self::MAX_TEXT) ?? '', time());
    }

    /** @return list<array<mixed>> */
    private static function list(mixed $value): array
    {
        return is_array($value) ? array_values(array_filter($value, 'is_array')) : [];
    }

    private static function id(mixed $party): ?string
    {
        $id = is_array($party) ? ($party['id'] ?? null) : null;

        return is_scalar($id) && preg_match('/^[0-9A-Za-z_.:-]{1,100}$/', (string) $id) === 1 ? (string) $id : null;
    }

    private static function str(mixed $value, int $max): ?string
    {
        return is_scalar($value) && trim((string) $value) !== '' ? mb_substr((string) $value, 0, $max) : null;
    }

    private static function int(mixed $value): ?int
    {
        return is_int($value) || (is_string($value) && ctype_digit($value)) ? (int) $value : null;
    }

    /** Meta's timestamps are in milliseconds (messaging); seconds come back as they are. */
    private static function millis(mixed $value): int
    {
        $n = self::int($value) ?? 0;

        return $n > 100_000_000_000 ? intdiv($n, 1000) : ($n > 0 ? $n : time());
    }

    private static function url(mixed $value): ?string
    {
        return is_string($value) && strlen($value) <= 2000 && str_starts_with($value, 'https://') ? $value : null;
    }
}
