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
