<?php

declare(strict_types=1);

namespace Modules\Developer\Domain;

/**
 * What a developer key may do (#286): a resource and read or write, plus `contacts.pii` (customers' phones and emails
 * in clear; masked otherwise, as for members without contacts.pii.view). A member grants only scopes whose workspace
 * permission they hold themselves (the grant ceiling), listed here.
 */
final class Scope
{
    public const string PII = 'contacts.pii';

    /** scope => the member permission needed to grant it */
    public const array ALL = [
        'contacts:read' => 'contacts.contacts.view',
        'contacts:write' => 'contacts.contacts.update',
        self::PII => 'contacts.pii.view',
        'conversations:read' => 'inbox.conversations.view',
        'conversations:write' => 'inbox.conversations.assign',
        'messages:read' => 'inbox.conversations.view',
        'messages:write' => 'whatsapp.messages.send',
        'orders:read' => 'orders.orders.view',
        'orders:write' => 'orders.orders.update',
        'templates:read' => 'whatsapp.templates.view',
        'campaigns:read' => 'campaigns.campaigns.view',
        'campaigns:write' => 'campaigns.campaigns.send',
        'reports:read' => 'analytics.reports.view',
        'webhooks:read' => 'developer.api.manage',
        'webhooks:write' => 'developer.api.manage',
        'otp:write' => 'whatsapp.messages.send',
    ];

    /**
     * Writes that do more than one thing a member needs separate permissions for: the key may only do what its
     * maker could do by hand (orders:write creates, changes and cancels; cancelling is `orders.orders.confirm` in the
     * app, creating `orders.orders.create`).
     */
    public const array ALSO_NEEDS = [
        'orders:write' => ['orders.orders.create', 'orders.orders.confirm'],
    ];

    /** @return list<string> */
    public static function names(): array
    {
        return array_keys(self::ALL);
    }

    public static function permissionFor(string $scope): ?string
    {
        return self::ALL[$scope] ?? null;
    }

    /**
     * Every workspace permission a member needs to grant (and a key to keep, see KeyCeiling) this scope.
     *
     * @return list<string>
     */
    public static function permissionsFor(string $scope): array
    {
        return isset(self::ALL[$scope]) ? [self::ALL[$scope], ...(self::ALSO_NEEDS[$scope] ?? [])] : [];
    }

    /**
     * The scopes, among these, that a member with this check may grant.
     *
     * @param  list<string>  $scopes
     * @param  \Closure(string): bool  $may
     * @return list<string>
     */
    public static function within(array $scopes, \Closure $may): array
    {
        return array_values(array_filter(self::normalise($scopes), function (string $s) use ($may): bool {
            foreach (self::permissionsFor($s) as $permission) {
                if (! $may($permission)) {
                    return false;
                }
            }

            return true;
        }));
    }

    /**
     * Known scopes only, de-duplicated, in the catalogue's order.
     *
     * @param  list<string>  $scopes
     * @return list<string>
     */
    public static function normalise(array $scopes): array
    {
        return array_values(array_intersect(self::names(), $scopes));
    }
}
