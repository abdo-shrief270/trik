<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Application;

/**
 * One delivery of Meta's can carry several numbers: one part for each, stored in that number's workspace. News about an account (template
 * statuses, quality…) names no number: its part is `waba:<the account's id>`. The Go intake splits in the same way
 * (services/internal/deliveries; packages/contracts/fixtures/meta-webhook.json holds both to it).
 */
final class MetaDelivery
{
    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, array<string, mixed>>
     */
    public static function split(array $payload): array
    {
        $parts = [];

        foreach ((array) ($payload['entry'] ?? []) as $entry) {
            foreach ((array) (is_array($entry) ? ($entry['changes'] ?? []) : []) as $change) {
                $id = is_array($change) ? data_get($change, 'value.metadata.phone_number_id') : null;
                $waba = is_array($entry) && is_scalar($entry['id'] ?? null) ? (string) $entry['id'] : '';
                if ((! is_string($id) || $id === '') && is_array($change) && ($change['field'] ?? 'messages') !== 'messages' && preg_match('/^\d{1,25}$/', $waba) === 1) {
                    $id = 'waba:'.$waba;
                }

                if (is_string($id) && $id !== '') {
                    $parts[$id] ??= ['object' => $payload['object'] ?? 'whatsapp_business_account', 'entry' => []];
                    $parts[$id]['entry'][] = ['id' => is_array($entry) ? ($entry['id'] ?? null) : null, 'changes' => [$change]];
                }
            }
        }

        return $parts;
    }
}
