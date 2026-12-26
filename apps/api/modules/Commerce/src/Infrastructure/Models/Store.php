<?php

declare(strict_types=1);

namespace Modules\Commerce\Infrastructure\Models;

use App\Support\Encryption\EncryptedAtRest;
use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Modules\Commerce\Domain\Platform;
use Modules\Commerce\Domain\StoreStatus;

/**
 * A connected store.
 *
 * @property string $id
 * @property string $workspace_id
 * @property Platform $platform
 * @property string $shop_domain
 * @property string|null $name
 * @property string|null $access_token encrypted at rest, never serialised
 * @property string|null $app_client_id Shopify: the app the token came from (null: the primary app, ShopifyApps)
 * @property string|null $refresh_token encrypted; Shopify's expiring tokens (ShopifyTokens), null for one with no expiry
 * @property Carbon|null $token_expires_at
 * @property Carbon|null $refresh_expires_at
 * @property string $scopes comma-separated, as granted
 * @property StoreStatus $status
 * @property string|null $installed_by
 * @property Carbon|null $installed_at
 * @property Carbon|null $uninstalled_at
 * @property array<string, mixed> $backfill status, operation, since, count, skipped, error, started_at, finished_at
 * @property Carbon|null $last_webhook_at
 * @property array<string, bool> $settings see settingDefaults()
 * @property string|null $webhook_token_hash SHA-256 of the token in the store's webhook URL (EasyOrders)
 * @property string|null $webhook_secret encrypted; EasyOrders' `secret` header of a hand-made webhook, WooCommerce's
 *                                       webhook signing secret (Trik generates it)
 * @property array<string, mixed> $config non-secret platform settings: WooCommerce `url`; Sheets `spreadsheet_id`,
 *                                        `title`, `sheet`, `columns`, `cursor`, `account`
 * @property Carbon|null $last_sync_at the last successful call to the store, sync or import page
 * @property string|null $last_error a stable code (see StoreHealth), cleared by the next success
 * @property string|null $last_error_detail
 * @property Carbon|null $last_error_at
 * @property Carbon $created_at
 */
final class Store extends Model
{
    use BelongsToWorkspace;
    use EncryptedAtRest;
    use HasUuids;

    protected $table = 'commerce_stores';

    protected $fillable = ['platform', 'shop_domain', 'name', 'access_token', 'app_client_id', 'refresh_token', 'token_expires_at', 'refresh_expires_at', 'scopes', 'status', 'installed_by', 'installed_at', 'uninstalled_at', 'backfill', 'last_webhook_at', 'settings', 'webhook_token_hash', 'webhook_secret', 'config', 'last_sync_at', 'last_error', 'last_error_detail', 'last_error_at'];

    protected $hidden = ['access_token', 'app_client_id', 'refresh_token', 'token_expires_at', 'refresh_expires_at', 'webhook_token_hash', 'webhook_secret', 'config', 'last_sync_at', 'last_error', 'last_error_detail', 'last_error_at'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'platform' => Platform::class,
            'status' => StoreStatus::class,
            'access_token' => 'encrypted',
            'refresh_token' => 'encrypted',
            'token_expires_at' => 'datetime',
            'refresh_expires_at' => 'datetime',
            'webhook_secret' => 'encrypted',
            'backfill' => 'array',
            'settings' => 'array',
            'config' => 'array',
            'last_sync_at' => 'datetime',
            'last_error_at' => 'datetime',
            'installed_at' => 'datetime',
            'uninstalled_at' => 'datetime',
            'last_webhook_at' => 'datetime',
        ];
    }

    /**
     * What Trik writes back to a store, per platform, and the defaults. Cancelling in Shopify is opt-in:
     * it restocks the items there, which a seller should choose knowingly.
     */
    public const SETTINGS = [
        'shopify' => [
            'tag_orders' => true,       // tag orders trik-confirmed / trik-cancelled
            'write_address' => true,    // send an address fixed in Trik as the shipping address
            'cancel_in_store' => false, // cancel (and restock) the order in Shopify when it's cancelled in Trik
            'write_fulfillment' => false, // create the fulfilment (with tracking) when the order ships in Trik
            'write_items' => true,      // edit the order when its items are changed with the customer (needs write_order_edits)
            'write_payment' => true,    // record what the customer paid through Trik (a payment, or a note and a tag)
        ],
        'easyorders' => [
            'write_status' => true,     // set the order's status to confirmed / canceled
            'write_address' => true,    // add a private note with the fixed address (the API can't edit addresses)
            'write_items' => true,      // a private note with the changed items
            'write_payment' => true,    // a private note with what was paid and what is left to collect
        ],
        'woocommerce' => [
            'write_status' => true,     // confirmed → processing (config), cancelled → cancelled
            'write_address' => true,    // the fixed address on the order, and a private note
            'write_items' => true,      // change the order's items when they are changed with the customer
            'write_payment' => true,    // a private note and custom fields with what was paid and what is left to collect
        ],
        'sheets' => [
            'write_orders' => true,     // add new orders as rows
            'read_status' => true,      // apply statuses typed in the sheet
        ],
        'custom' => [],
    ];

    /**
     * The id Orders keeps for a store order. Shopify and EasyOrders ids are unique across stores; a WooCommerce or
     * custom store's are only unique within it, so they carry a store prefix (a workspace may connect two): the last
     * 12 hex digits of the store id (the random part of a UUIDv7; its first digits are the creation time).
     * 13 + at most 50 characters fits commerce_order_versions.external_id (64).
     */
    public function orderKey(string $externalId): string
    {
        return in_array($this->platform, [Platform::WooCommerce, Platform::Custom], true)
            ? substr(str_replace('-', '', $this->id), -12).':'.$externalId
            : $externalId;
    }

    /** The store's own order id back from orderKey(). */
    public static function storeOrderId(string $orderKey): string
    {
        return preg_match('/^[0-9a-f]{12}:(.+)$/', $orderKey, $m) === 1 ? $m[1] : $orderKey;
    }

    /** @return array<string, bool> */
    public function settingDefaults(): array
    {
        return self::SETTINGS[$this->platform->value] ?? [];
    }

    public function setting(string $key): bool
    {
        return (bool) ($this->settings[$key] ?? $this->settingDefaults()[$key] ?? false);
    }

    /** @return array<string, bool> */
    public function effectiveSettings(): array
    {
        $out = [];
        foreach (array_keys($this->settingDefaults()) as $key) {
            $out[$key] = $this->setting($key);
        }

        return $out;
    }

    /** @return list<string> */
    public function grantedScopes(): array
    {
        return array_values(array_filter(array_map('trim', explode(',', $this->scopes))));
    }

    /** EasyOrders' `secret` header for a hand-made webhook, when known. UnreadableSecret when no key reads it (#362). */
    public function webhookSecret(): ?string
    {
        return $this->webhook_secret;
    }
}
