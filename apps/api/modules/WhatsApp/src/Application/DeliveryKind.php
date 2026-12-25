<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Application;

/**
 * Whether a webhook delivery holds nothing but statuses (sent, delivered, read, failed): three of four do. They only move
 * forward, so they need no order and must not make customers' messages wait (ProcessWebhookEvents). Stored with the
 * delivery (`whatsapp_webhook_events.only_statuses`); anything else is applied in order. The Go intake decides the same way
 * (services/internal/deliveries, `onlyStatuses`): packages/contracts/fixtures/meta-webhook.json, `kinds`, holds both to it.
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
                if (($change['field'] ?? 'messages') !== 'messages' || ($value['messages'] ?? []) !== [] || ($value['statuses'] ?? []) === []) {
                    return false;
                }
                $found = true;
            }
        }

        return $found;
    }
}
