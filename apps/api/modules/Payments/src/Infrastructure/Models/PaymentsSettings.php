<?php

declare(strict_types=1);

namespace Modules\Payments\Infrastructure\Models;

use App\Support\Tenancy\BelongsToWorkspace;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A workspace's payment link settings (#189, #215): the prepaid offer and how long links live.
 *
 * @property string $workspace_id
 * @property bool $prepaid_enabled
 * @property bool $prepaid_on_confirm
 * @property string $prepaid_discount_type percent | fixed
 * @property int $prepaid_discount_value basis points of the total (percent: 500 = 5%) or minor units (fixed)
 * @property int $link_hours
 * @property string $language ar | en (the customer messages)
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
final class PaymentsSettings extends Model
{
    use BelongsToWorkspace;

    protected $table = 'payments_settings';

    protected $primaryKey = 'workspace_id';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = ['workspace_id'];

    /** @var array<string, mixed> */
    protected $attributes = [
        'prepaid_enabled' => false, 'prepaid_on_confirm' => false, 'prepaid_discount_type' => 'percent',
        'prepaid_discount_value' => 0, 'link_hours' => 24, 'language' => 'ar',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['prepaid_enabled' => 'boolean', 'prepaid_on_confirm' => 'boolean', 'prepaid_discount_value' => 'integer', 'link_hours' => 'integer'];
    }

    /** The active workspace's settings (defaults until saved). */
    public static function current(): self
    {
        $ws = app(TenantContext::class)->require();

        return self::query()->find($ws) ?? (new self)->forceFill(['workspace_id' => $ws]);
    }

    /** The discount on an amount, in minor units: at most half of it, and never more than the amount less one pound. */
    public function discountOn(int $amount): int
    {
        if (! $this->prepaid_enabled || $this->prepaid_discount_value <= 0) {
            return 0;
        }
        $discount = $this->prepaid_discount_type === 'percent'
            ? intdiv($amount * min(5000, $this->prepaid_discount_value), 10000)
            : $this->prepaid_discount_value;

        return max(0, min($discount, intdiv($amount, 2), $amount - 100));
    }

    /** @return array<string, mixed> */
    public function toApi(): array
    {
        return [
            'prepaid' => [
                'enabled' => $this->prepaid_enabled,
                'on_confirm' => $this->prepaid_on_confirm,
                'discount_type' => $this->prepaid_discount_type,
                'discount_value' => $this->prepaid_discount_value,
            ],
            'link_hours' => $this->link_hours,
            'language' => $this->language,
        ];
    }
}
