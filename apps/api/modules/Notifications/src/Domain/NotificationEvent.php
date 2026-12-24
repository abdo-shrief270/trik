<?php

declare(strict_types=1);

namespace Modules\Notifications\Domain;

/**
 * What a person can be told about (S1's "Tell me when" list), the feed kind each one shows under (W64: mentions,
 * assigned, orders, system) and the channels a person can choose. Defaults: in the app and with a sound for what is
 * addressed to the person; email and phone off. Only `in_app` and `sound` are delivered today (`DELIVERED`): email and
 * the phone app are kept as choices for when they ship.
 */
final class NotificationEvent
{
    public const string ASSIGNED = 'assigned';

    public const string MENTIONED = 'mentioned';

    public const string CUSTOMER_REPLIED = 'customer_replied';

    public const string ORDER_NEEDS_CALL = 'order_needs_call';

    public const string DELIVERY_FAILED = 'delivery_failed';

    public const string DEPOSIT_PAID = 'deposit_paid';

    public const string ORDER_REFUSED = 'order_refused';

    public const string TEMPLATE_APPROVED = 'template_approved';

    public const string CAMPAIGN_FINISHED = 'campaign_finished';

    public const string TASK_DUE = 'task_due';

    public const string DAILY_SUMMARY = 'daily_summary';

    /** event => feed kind */
    public const array KINDS = [
        self::ASSIGNED => 'assignment',
        self::MENTIONED => 'mention',
        self::CUSTOMER_REPLIED => 'assignment',
        self::ORDER_NEEDS_CALL => 'order',
        self::DELIVERY_FAILED => 'order',
        self::DEPOSIT_PAID => 'order',
        self::ORDER_REFUSED => 'order',
        self::CAMPAIGN_FINISHED => 'system',
        self::TEMPLATE_APPROVED => 'system',
        self::TASK_DUE => 'system',
        self::DAILY_SUMMARY => 'system',
    ];

    public const array FEED_KINDS = ['mention', 'assignment', 'order', 'system'];

    public const array CHANNELS = ['in_app', 'sound', 'email', 'push'];

    /** The channels Trik delivers today; the others are stored choices. */
    public const array DELIVERED = ['in_app', 'sound'];

    /** @return array<string, bool> the channels' defaults for an event */
    public static function defaults(string $event): array
    {
        $direct = in_array($event, [self::ASSIGNED, self::MENTIONED, self::TASK_DUE], true);

        return [
            'in_app' => $event !== self::DAILY_SUMMARY,
            'sound' => $direct,
            'email' => false,
            'push' => false,
        ];
    }

    /**
     * A person's stored choices over the defaults, every event and channel present.
     *
     * @param  array<string, mixed>  $stored
     * @return array<string, array<string, bool>>
     */
    public static function resolve(array $stored): array
    {
        $out = [];
        foreach (array_keys(self::KINDS) as $event) {
            $mine = is_array($stored[$event] ?? null) ? $stored[$event] : [];
            foreach (self::defaults($event) as $channel => $default) {
                $out[$event][$channel] = is_bool($mine[$channel] ?? null) ? $mine[$channel] : $default;
            }
        }

        return $out;
    }
}
