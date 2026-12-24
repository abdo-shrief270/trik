<?php

declare(strict_types=1);

namespace App\Support\Encryption;

/**
 * Every column encrypted with APP_KEY (#362): what `trik:keys:reencrypt` rewrites after a key rotation. A model that
 * gains an `encrypted*` cast must be listed here (tests/Feature/Encryption/EncryptedColumnsTest.php fails otherwise).
 *
 * Every Eloquent encrypted cast stores `encrypt(<string>, serialize: false)` (the JSON of the value for the
 * `encrypted:array|collection|object` casts), so re-encrypting the decrypted bytes keeps any cast's value as it was:
 * the cast type is listed for readers and the test, not used by the command. Each table's home (catalog or the
 * workspaces' shards) comes from config/shards.php. Every listed table's primary key is the uuid `id`.
 */
final class EncryptedColumns
{
    /** @var array<string, array<string, string>> table => [column => cast] */
    private const TABLES = [
        // catalog
        'users' => ['two_factor_secret' => 'encrypted', 'two_factor_recovery_codes' => 'encrypted:array'],
        'platform_lab_environments' => ['secrets' => 'encrypted:array'],
        // shards
        'whatsapp_numbers' => ['credentials' => 'encrypted:array'],
        'whatsapp_meta_apps' => ['credentials' => 'encrypted:array'],
        'commerce_stores' => ['access_token' => 'encrypted', 'refresh_token' => 'encrypted', 'webhook_secret' => 'encrypted'],
        'commerce_webhook_endpoints' => ['secret' => 'encrypted'],
        'developer_webhook_subscriptions' => ['secret' => 'encrypted'],
        'compliance_requests' => ['subject' => 'encrypted:array', 'export' => 'encrypted:array', 'verification' => 'encrypted:array'],
        'billing_payment_methods' => ['token' => 'encrypted'],
        'couriers_accounts' => ['credentials' => 'encrypted:array', 'webhook_secret' => 'encrypted'],
        'payments_accounts' => ['credentials' => 'encrypted:array', 'webhook_secret' => 'encrypted'],
        'channels_accounts' => ['credentials' => 'encrypted:array'],
        'channels_connect_sessions' => ['user_token' => 'encrypted'],
        'profit_ad_accounts' => ['access_token' => 'encrypted', 'refresh_token' => 'encrypted'],
    ];

    /** @return array<string, array<string, string>> table => [column => cast] */
    public static function all(): array
    {
        return self::TABLES;
    }

    /** @return list<string> */
    public static function tables(): array
    {
        return array_keys(self::TABLES);
    }

    /** @return list<string> */
    public static function columns(string $table): array
    {
        return array_keys(self::TABLES[$table] ?? []);
    }

    public static function primaryKey(string $table): string
    {
        return 'id';
    }

    /** 'catalog' or 'shard' (config/shards.php), or null when the table is not placed. */
    public static function home(string $table): ?string
    {
        return match (true) {
            in_array($table, (array) config('shards.catalog_tables', []), true) => 'catalog',
            in_array($table, (array) config('shards.shard_tables', []), true) => 'shard',
            default => null,
        };
    }
}
