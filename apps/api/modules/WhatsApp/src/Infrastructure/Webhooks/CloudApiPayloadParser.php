<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Infrastructure\Webhooks;

use Modules\WhatsApp\Domain\Inbound\InboundEvent;
use Modules\WhatsApp\Domain\Inbound\InboundMessage;
use Modules\WhatsApp\Domain\Inbound\NumberHealthUpdate;
use Modules\WhatsApp\Domain\Inbound\StatusUpdate;
use Modules\WhatsApp\Domain\Inbound\TemplateStatusUpdate;
use Modules\WhatsApp\Domain\MessageStatus;
use Modules\WhatsApp\Domain\SendTag;

/**
 * Parses the Cloud API webhook shape (object → entry[] → changes[] → value), which both
 * Meta and 360dialog deliver. Unknown fields and event types are skipped, never fatal.
 * Account-level fields (#52, #54: template statuses, quality, account and name updates) name the WABA (entry id).
 */
final class CloudApiPayloadParser
{
    /**
     * @param  array<mixed>  $payload
     * @return list<InboundEvent>
     */
    public function parse(array $payload): array
    {
        $events = [];

        foreach ($this->list($payload['entry'] ?? null) as $entry) {
            $waba = is_scalar($entry['id'] ?? null) ? (string) $entry['id'] : '';
            foreach ($this->list($entry['changes'] ?? null) as $change) {
                if (! is_array($change['value'] ?? null)) {
                    continue;
                }
                $field = (string) ($change['field'] ?? 'messages');
                if ($field === 'messages') {
                    array_push($events, ...$this->value($change['value']));
                } elseif (($account = $this->account($field, $waba, $change['value'])) !== null) {
                    $events[] = $account;
                }
            }
        }

        return $events;
    }

    /**
     * @param  array<mixed>  $value
     * @return list<InboundEvent>
     */
    private function value(array $value): array
    {
        $numberId = (string) data_get($value, 'metadata.phone_number_id', '');
        $names = [];

        foreach ($this->list($value['contacts'] ?? null) as $contact) {
            $names[(string) ($contact['wa_id'] ?? '')] = data_get($contact, 'profile.name');
        }

        $events = [];

        foreach ($this->list($value['messages'] ?? null) as $m) {
            $type = (string) ($m['type'] ?? 'unsupported');
            $from = (string) ($m['from'] ?? '');
            $body = is_array($m[$type] ?? null) ? $m[$type] : [];
            $name = $names[$from] ?? null;

            $events[] = new InboundMessage(
                businessPhoneNumberId: $numberId,
                messageId: (string) ($m['id'] ?? ''),
                from: $from,
                type: $type,
                timestamp: (int) ($m['timestamp'] ?? 0),
                contactName: is_string($name) ? $name : null,
                text: $this->text($type, $body),
                mediaId: isset($body['id']) && in_array($type, ['image', 'video', 'audio', 'document', 'sticker'], true) ? (string) $body['id'] : null,
                mimeType: isset($body['mime_type']) ? (string) $body['mime_type'] : null,
                replyId: $this->replyId($type, $body),
                contextMessageId: is_string(data_get($m, 'context.id')) ? data_get($m, 'context.id') : null,
                raw: $m,
            );
        }

        foreach ($this->list($value['statuses'] ?? null) as $s) {
            $status = MessageStatus::tryFrom((string) ($s['status'] ?? ''));

            if ($status === null || $status === MessageStatus::Queued || $status === MessageStatus::Received || $status === MessageStatus::Cancelled) {
                continue;
            }

            $errors = $this->list($s['errors'] ?? null);
            $category = data_get($s, 'pricing.category');
            $billable = data_get($s, 'pricing.billable');
            $type = data_get($s, 'pricing.type');
            $subtype = data_get($s, 'pricing.subtype');

            $events[] = new StatusUpdate(
                businessPhoneNumberId: $numberId,
                messageId: (string) ($s['id'] ?? ''),
                status: $status,
                recipient: (string) ($s['recipient_id'] ?? ''),
                timestamp: (int) ($s['timestamp'] ?? 0),
                errors: $errors,
                pricingCategory: is_string($category) ? $category : null,
                pricingBillable: is_bool($billable) ? $billable : null,
                pricingType: is_string($type) ? $type : null,
                pricingSubtype: is_string($subtype) ? $subtype : null,
                freeUntil: self::freeUntil($s),
                rowId: SendTag::read($s['biz_opaque_callback_data'] ?? null),
            );
        }

        return array_values(array_filter($events, fn (InboundEvent $e): bool => $e instanceof InboundMessage ? $e->messageId !== '' && $e->from !== '' : $e->messageId !== ''));
    }

    /**
     * `conversation.expiration_timestamp`, which Meta puts in the `sent` status of a message inside a free entry point window: `pricing.type` is
     * `free_entry_point`, or, in a status without pricing, `conversation.origin.type` is `referral_conversion`. (Up to v23.0 other conversations have
     * an end as well, of their 24 hours.) Null when it isn't after the message, or later than the 7 days Meta allows and one more.
     *
     * @param  array<mixed>  $status
     */
    private static function freeUntil(array $status): ?int
    {
        $free = data_get($status, 'pricing.type') === 'free_entry_point'
            || (! isset($status['pricing']) && data_get($status, 'conversation.origin.type') === 'referral_conversion');
        $end = $free ? data_get($status, 'conversation.expiration_timestamp') : null;
        $sent = $status['timestamp'] ?? null;
        if (! is_numeric($end) || ! is_numeric($sent) || (int) $sent <= 0) {
            return null;
        }

        return (int) $end > (int) $sent && (int) $end <= (int) $sent + 8 * 86_400 ? (int) $end : null;
    }

    /** @param array<mixed> $v */
    private function account(string $field, string $waba, array $v): TemplateStatusUpdate|NumberHealthUpdate|null
    {
        $str = fn (mixed $x): ?string => is_scalar($x) && (string) $x !== '' ? (string) $x : null;
        $event = (string) ($str($v['event'] ?? null) ?? $str($v['decision'] ?? null) ?? '');

        return match ($field) {
            'message_template_status_update' => ($name = $str($v['message_template_name'] ?? null)) === null || $event === '' ? null
                : new TemplateStatusUpdate($waba, $str($v['message_template_id'] ?? null), $name, $str($v['message_template_language'] ?? null), $event, $str($v['reason'] ?? null)),
            'phone_number_quality_update' => $event === '' ? null : new NumberHealthUpdate(
                $waba, $field, $str($v['display_phone_number'] ?? null), $event,
                messagingTier: $str($v['current_limit'] ?? null),
                // FLAGGED: quality fell to low; UNFLAGGED: it recovered (the hourly check reads the exact rating)
                qualityRating: match (strtoupper($event)) {
                    'FLAGGED' => 'RED', 'UNFLAGGED' => 'GREEN', default => null
                },
            ),
            'account_update' => $event === '' ? null : new NumberHealthUpdate(
                $waba, $field, $str($v['phone_number'] ?? null), $event,
                policyFlags: array_values(array_filter([
                    strtoupper($event),
                    $str(data_get($v, 'violation_info.violation_type')),
                    $str(data_get($v, 'ban_info.waba_ban_state')),
                    ...array_map(fn (array $r): ?string => $str($r['restriction_type'] ?? null), $this->list($v['restriction_info'] ?? null)),
                ])),
            ),
            'phone_number_name_update' => $event === '' ? null : new NumberHealthUpdate(
                $waba, $field, $str($v['display_phone_number'] ?? null), $event, nameStatus: strtoupper($event),
            ),
            default => null,
        };
    }

    /** @param array<mixed> $body */
    private function text(string $type, array $body): ?string
    {
        $text = match ($type) {
            'text' => $body['body'] ?? null,
            'image', 'video', 'document' => $body['caption'] ?? null,
            'button' => $body['text'] ?? null,
            'interactive' => data_get($body, 'button_reply.title') ?? data_get($body, 'list_reply.title'),
            'reaction' => $body['emoji'] ?? null,
            default => null,
        };

        return is_string($text) ? $text : null;
    }

    /** @param array<mixed> $body */
    private function replyId(string $type, array $body): ?string
    {
        $id = match ($type) {
            'interactive' => data_get($body, 'button_reply.id') ?? data_get($body, 'list_reply.id'),
            'button' => $body['payload'] ?? null,
            default => null,
        };

        return is_string($id) ? $id : null;
    }

    /** @return list<array<mixed>> */
    private function list(mixed $value): array
    {
        return is_array($value) ? array_values(array_filter($value, 'is_array')) : [];
    }
}
