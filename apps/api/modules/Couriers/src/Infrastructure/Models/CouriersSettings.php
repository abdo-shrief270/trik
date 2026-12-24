<?php

declare(strict_types=1);

namespace Modules\Couriers\Infrastructure\Models;

use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;
use Modules\Orders\Domain\DeliveryStatus;

/**
 * @property string $workspace_id
 * @property array<string, bool> $updates delivery status => send the customer an update
 * @property array<string, string|null> $templates delivery status => template outside the 24-hour window
 * @property string $language
 * @property string|null $number_id
 * @property 'courier'|'trik' $tracking_link which page the updates link to
 * @property bool $review_enabled
 * @property int $review_delay_hours
 * @property string|null $review_template_name
 * @property string|null $review_link
 * @property bool $rescue_enabled
 * @property string|null $rescue_template_name
 * @property int $rescue_days
 */
final class CouriersSettings extends Model
{
    use BelongsToWorkspace;

    public const CREATED_AT = null;

    /** On by default: the two moments customers most want to hear about. */
    public const DEFAULT_UPDATES = ['out_for_delivery' => true, 'delivered' => true];

    public $incrementing = false;

    protected $primaryKey = 'workspace_id';

    protected $keyType = 'string';

    protected $table = 'couriers_settings';

    protected $guarded = ['workspace_id'];

    protected $attributes = [
        'updates' => '{"out_for_delivery": true, "delivered": true}',
        'templates' => '{}',
        'language' => 'ar',
        'tracking_link' => 'courier',
        'review_enabled' => false,
        'review_delay_hours' => 24,
        'rescue_enabled' => false,
        'rescue_days' => 3,
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['updates' => 'array', 'templates' => 'array', 'review_enabled' => 'boolean', 'review_delay_hours' => 'integer',
            'rescue_enabled' => 'boolean', 'rescue_days' => 'integer'];
    }

    /** The workspace's settings, or the defaults (not saved) when none were set. */
    public static function current(): self
    {
        return self::query()->first() ?? new self;
    }

    public function notifies(DeliveryStatus $status): bool
    {
        return (bool) ($this->updates[$status->value] ?? false);
    }

    public function templateFor(DeliveryStatus $status): ?string
    {
        $name = $this->templates[$status->value] ?? null;

        return is_string($name) && $name !== '' ? $name : null;
    }

    /** The language of what Trik writes to customers (ar unless the templates are English). */
    public function customerLanguage(): string
    {
        return str_starts_with($this->language, 'en') ? 'en' : 'ar';
    }

    /** @return array<string, mixed> */
    public function toApi(): array
    {
        $updates = [];
        foreach (DeliveryStatus::cases() as $status) {
            $updates[$status->value] = ['enabled' => $this->notifies($status), 'template_name' => $this->templateFor($status)];
        }

        return [
            'updates' => $updates,
            'language' => $this->language,
            'number_id' => $this->number_id,
            'tracking_link' => $this->tracking_link,
            'review' => [
                'enabled' => $this->review_enabled,
                'delay_hours' => $this->review_delay_hours,
                'template_name' => $this->review_template_name,
                'link' => $this->review_link,
            ],
            'rescue' => [
                'enabled' => $this->rescue_enabled,
                'template_name' => $this->rescue_template_name,
                'days' => $this->rescue_days,
            ],
        ];
    }
}
