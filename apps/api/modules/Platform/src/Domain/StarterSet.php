<?php

declare(strict_types=1);

namespace Modules\Platform\Domain;

/**
 * The features a new shop starts with, turned on in one go from Trik HQ › a workspace › Start: the one place that says which.
 * Every one of them works with nothing from outside Trik (docs/runbooks/feature-rollout.md, "Start a shop"). A feature comes
 * after the ones it needs (StarterSetTest), and each needs its line in HQ's `start.what` texts, in both languages.
 */
final class StarterSet
{
    /** Where a shop sells. */
    public const array STORES = ['easyorders', 'woocommerce', 'custom', 'none'];

    /** The groups HQ shows, in order. */
    public const array GROUPS = [
        'connect' => ['commerce', 'commerce_woocommerce', 'commerce_custom', 'own_meta_app'],
        'confirm' => ['confirmation_ladder', 'order_checks', 'risk', 'risk_actions', 'deposits', 'call_queue'],
        'chat' => ['interactive_messages', 'chat_commerce', 'notifications'],
        'grow' => ['campaigns', 'reports'],
    ];

    /** Features only some kinds of shop start with; every other one is for all of them. */
    private const array ONLY = [
        'commerce' => ['easyorders', 'woocommerce', 'custom'],
        'commerce_woocommerce' => ['woocommerce'],
        'commerce_custom' => ['custom'],
    ];

    /** @return array<string, string> every feature of any kind of shop, in order => its group */
    public static function all(): array
    {
        $all = [];
        foreach (self::GROUPS as $group => $features) {
            foreach ($features as $feature) {
                $all[$feature] = $group;
            }
        }

        return $all;
    }

    /** @return list<string> the kinds of shop that start with it */
    public static function stores(string $feature): array
    {
        return self::ONLY[$feature] ?? self::STORES;
    }

    /** @return list<string> what a shop that sells there starts with, in order */
    public static function of(string $store): array
    {
        return array_values(array_filter(array_keys(self::all()), static fn (string $feature): bool => in_array($store, self::stores($feature), true)));
    }
}
