<?php

declare(strict_types=1);

namespace Modules\Confirmation\Infrastructure\Models;

use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property string $workspace_id
 * @property bool $enabled
 * @property Carbon|null $enabled_at since when it is on; null while off, and for one turned on before the column
 * @property string|null $number_id
 * @property string|null $template_name
 * @property string $template_language
 * @property string|null $reminder_template_name
 * @property int $reminder_after_minutes
 * @property int $max_reminders
 * @property int $escalate_after_minutes
 * @property string|null $confirmed_reply
 * @property string|null $cancelled_reply
 * @property string|null $change_reply
 * @property bool $address_capture
 * @property string|null $address_template_name
 * @property bool $change_options
 * @property array<string, mixed>|null $ladder
 * @property array<string, mixed>|null $risk_actions
 * @property array<string, mixed>|null $deposits
 * @property array<string, mixed>|null $checks
 * @property array<string, mixed>|null $upsell
 * @property array<string, mixed>|null $calls
 */
final class ConfirmationSettings extends Model
{
    use BelongsToWorkspace;

    public const CREATED_AT = null;

    public const DEFAULT_REPLIES = [
        'confirmed_reply' => 'تم تأكيد طلبك ✅ هنبلغك أول ما يتشحن.',
        'cancelled_reply' => 'تم إلغاء الطلب. لو حابب تطلب تاني إحنا موجودين.',
        'change_reply' => 'تمام، حد من فريقنا هيكلمك دلوقتي يعدّل الطلب.',
    ];

    /**
     * The power-ups' settings (WP19), one jsonb object each; what a workspace never set comes from here (`section()`).
     * Each only acts where its feature flag is on.
     */
    public const array DEFAULTS = [
        'ladder' => ['quiet_hours' => null, 'stop_on_reply' => true],
        'risk_actions' => ['deposit_at' => null, 'call_at' => null, 'hold_at' => null],
        'deposits' => ['mode' => 'percent', 'value' => 20, 'methods' => ['manual'], 'instructions' => null, 'expiry_hours' => 24],
        'checks' => ['enabled' => false, 'duplicate_window_hours' => 24, 'duplicate_action' => 'flag', 'sms_fallback' => false, 'stock' => true],
        'upsell' => ['enabled' => false, 'offers' => []],
        'calls' => ['retry_minutes' => 30, 'max_attempts' => 3, 'team_id' => null],
    ];

    public $incrementing = false;

    protected $primaryKey = 'workspace_id';

    protected $keyType = 'string';

    protected $table = 'confirmation_settings';

    protected $guarded = ['workspace_id'];

    protected $attributes = [
        'enabled' => false,
        'template_language' => 'ar',
        'reminder_after_minutes' => 120,
        'max_reminders' => 1,
        'escalate_after_minutes' => 120,
        'address_capture' => false, // off until the seller turns it on (decided 2026-12-14)
        'change_options' => true,
        ...self::DEFAULT_REPLIES,
    ];

    protected static function booted(): void
    {
        self::saving(static function (self $settings): void {
            if ($settings->isDirty('enabled') || (! $settings->exists && $settings->enabled)) {
                $settings->enabled_at = $settings->enabled ? now() : null;
            }
        });
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['ladder' => 'array', 'risk_actions' => 'array', 'deposits' => 'array', 'checks' => 'array', 'upsell' => 'array', 'calls' => 'array',
            'enabled' => 'boolean', 'enabled_at' => 'datetime', 'address_capture' => 'boolean', 'change_options' => 'boolean', 'reminder_after_minutes' => 'integer', 'max_reminders' => 'integer', 'escalate_after_minutes' => 'integer'];
    }

    /** The workspace's settings, or the defaults (not saved) when none were set. */
    public static function current(): self
    {
        return self::query()->first() ?? new self;
    }

    public function isActive(): bool
    {
        return $this->enabled && $this->template_name !== null;
    }

    /** @return array<string, mixed> */
    public function toApi(): array
    {
        return [
            'enabled' => $this->enabled,
            'number_id' => $this->number_id,
            'template_name' => $this->template_name,
            'template_language' => $this->template_language,
            'reminder_template_name' => $this->reminder_template_name,
            'reminder_after_minutes' => $this->reminder_after_minutes,
            'max_reminders' => $this->max_reminders,
            'escalate_after_minutes' => $this->escalate_after_minutes,
            'confirmed_reply' => $this->confirmed_reply,
            'cancelled_reply' => $this->cancelled_reply,
            'change_reply' => $this->change_reply,
            'address_capture' => $this->address_capture,
            'address_template_name' => $this->address_template_name,
            'change_options' => $this->change_options,
            ...array_combine(array_keys(self::DEFAULTS), array_map(fn (string $k): array => $this->section($k), array_keys(self::DEFAULTS))),
        ];
    }

    /**
     * One power-up's settings: what was saved over the defaults (unknown keys dropped).
     *
     * @param  key-of<self::DEFAULTS>  $name
     * @return array<string, mixed>
     */
    public function section(string $name): array
    {
        $saved = $this->getAttribute($name);
        $defaults = self::DEFAULTS[$name];

        return array_replace($defaults, array_intersect_key(is_array($saved) ? $saved : [], $defaults));
    }

    /** A score threshold of the risk actions, or null when that action is off. */
    public function riskThreshold(string $action): ?int
    {
        $v = $this->section('risk_actions')[$action.'_at'] ?? null;

        return is_int($v) ? $v : null;
    }

    /** The language of what Trik writes to customers: the template's (ar unless it is English). */
    public function customerLanguage(): string
    {
        return str_starts_with($this->template_language, 'en') ? 'en' : 'ar';
    }
}
