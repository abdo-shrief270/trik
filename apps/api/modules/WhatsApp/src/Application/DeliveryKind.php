<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Application;

/**
 * Whether a webhook delivery holds nothing but statuses (sent, delivered, read, failed): three of four do. They only move
 * forward, so they need no order and must not make customers' messages wait (ProcessWebhookEvents). Stored with the
 * delivery (`whatsapp_webhook_events.statuses_only`); anything else, or unknown (null), is applied in order.
 */
final class DeliveryKind
{
    /** @param array<string, mixed> $payload */
    public static function statusesOnly(array $payload): bool
    {
        $found = false;
        foreach (is_array($payload['entry'] ?? null) ? $payload['entry'] : [] as $entry) {
            foreach (is_array($entry['changes'] ?? null) ? $entry['changes'] : [] as $change) {
                $value = is_array($change) && is_array($change['value'] ?? null) ? $change['value'] : [];
                if (($change['field'] ?? null) !== 'messages' || ($value['messages'] ?? []) !== [] || ($value['statuses'] ?? []) === []) {
                    return false;
                }
                $found = true;
            }
        }

        return $found;
    }
}
