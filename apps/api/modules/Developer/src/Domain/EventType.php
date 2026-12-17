<?php

declare(strict_types=1);

namespace Modules\Developer\Domain;

/** The events webhooks can subscribe to (#285, #208). `ping` is the test delivery only. */
final class EventType
{
    public const array ALL = [
        'order.created', 'order.updated', 'order.status_changed', 'order.address_fixed', 'order.delivery_changed',
        'conversation.opened', 'conversation.assigned', 'conversation.closed',
        'message.received',
        'contact.created', 'contact.updated',
        'campaign.started', 'campaign.completed', 'campaign.failed', 'campaign.cancelled',
        'automation.run_completed', 'automation.run_failed',
    ];

    public static function known(string $event): bool
    {
        return in_array($event, self::ALL, true);
    }

    /**
     * Exact names and wildcards (`order.*`, `*`) as the list of events they cover.
     *
     * @param  list<string>  $patterns
     * @return list<string>
     */
    public static function expand(array $patterns): array
    {
        $out = [];
        foreach ($patterns as $p) {
            foreach (self::ALL as $event) {
                if ($p === '*' || $p === $event || (str_ends_with($p, '.*') && str_starts_with($event, substr($p, 0, -1)))) {
                    $out[$event] = true;
                }
            }
        }

        return array_values(array_intersect(self::ALL, array_keys($out)));
    }

    /** The scope a key needs to subscribe to an event through the REST hooks (it could read the same data). */
    public static function scopeFor(string $event): string
    {
        return match (explode('.', $event)[0]) {
            'order' => 'orders:read',
            'conversation' => 'conversations:read',
            'message' => 'messages:read',
            'contact' => 'contacts:read',
            'campaign' => 'campaigns:read',
            default => 'webhooks:read',
        };
    }
}
