<?php

declare(strict_types=1);

namespace Modules\Selling\Infrastructure\Models;

use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * The workspace's selling settings (one row, created on first save; the defaults until then).
 *
 * @property string $workspace_id
 * @property bool $receipts_enabled
 * @property string $language ar | en: the words Trik adds to carts, receipts and alerts
 * @property int $default_weight_grams for products without a weight (the shipping calculator)
 * @property string|null $back_in_stock_template an approved template for alerts outside the 24-hour window
 * @property string|null $back_in_stock_template_language
 * @property int $stock_alert_days how long a back-in-stock request waits
 * @property bool $checkout_links_enabled
 * @property string|null $updated_by
 * @property Carbon $updated_at
 */
final class SellingSettings extends Model
{
    use BelongsToWorkspace;

    protected $table = 'selling_settings';

    protected $primaryKey = 'workspace_id';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['receipts_enabled', 'language', 'default_weight_grams', 'back_in_stock_template', 'back_in_stock_template_language', 'stock_alert_days', 'checkout_links_enabled', 'updated_by'];

    /** @var array<string, mixed> */
    protected $attributes = [
        'receipts_enabled' => true, 'language' => 'ar', 'default_weight_grams' => 500, 'stock_alert_days' => 30, 'checkout_links_enabled' => true,
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['receipts_enabled' => 'boolean', 'checkout_links_enabled' => 'boolean', 'default_weight_grams' => 'integer', 'stock_alert_days' => 'integer'];
    }

    /** The active workspace's settings (not saved: the defaults when there is no row yet). */
    public static function current(): self
    {
        /** @var self|null $row */
        $row = self::query()->first();

        return $row ?? new self;
    }
}
