<?php

declare(strict_types=1);

namespace Modules\Confirmation\Application;

use App\Http\Middleware\EnsureFeatureEnabled;
use App\Support\Contacts\BlockedNumbers;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Modules\Campaigns\Domain\QuietHours;
use Modules\Confirmation\Domain\RunStatus;
use Modules\Confirmation\Infrastructure\Models\ConfirmationRun;
use Modules\Confirmation\Infrastructure\Models\ConfirmationSettings;
use Modules\Orders\Application\OrderTimeline;
use Modules\WhatsApp\Application\NumberDirectory;
use Modules\Workspaces\Application\WorkspaceLocale;

/**
 * Will the customer be asked to confirm, and what comes after: for the order form in a chat (#112), which must not promise a
 * message that doesn't go out. The engine decides; this only reads the same settings.
 */
final class ConfirmationOutlook
{
    public function __construct(private readonly NumberDirectory $numbers, private readonly BlockedNumbers $blocked, private readonly TenantContext $tenant) {}

    /**
     * Before the order exists: would a cash-on-delivery order of this customer get the message?
     *
     * @return array{asks: bool, reason: 'off'|'blocked'|'no-number'|null}
     */
    public function before(string $phone): array
    {
        $settings = ConfirmationSettings::current();
        $reason = match (true) {
            ! $settings->isActive() => 'off',
            $this->blocked->isBlocked($phone) => 'blocked',
            ! ($settings->number_id !== null && $this->numbers->isActive($settings->number_id)) && $this->numbers->defaultNumberId() === null => 'no-number',
            default => null,
        };

        return ['asks' => $reason === null, 'reason' => $reason];
    }

    /**
     * Once the order exists: what the engine did with it, and when it goes on if the customer doesn't answer.
     *
     * @return array{asks: bool, reason: 'off'|'blocked'|'no-number'|'plan-limit'|null, reminder_at: string|null, call_at: string|null}
     */
    public function after(string $orderId, string $phone): array
    {
        $run = ConfirmationRun::query()->where('order_id', $orderId)->first();
        if ($run === null) {
            $reason = $this->before($phone)['reason'] ?? (OrderTimeline::has($orderId, 'confirmation_skipped') ? 'plan-limit' : null);

            return ['asks' => false, 'reason' => $reason, 'reminder_at' => null, 'call_at' => null];
        }
        $before = $this->before($phone);
        if (! $before['asks'] || in_array($run->status, [RunStatus::Escalated, RunStatus::Resolved], true)) {
            return [...$before, 'reminder_at' => null, 'call_at' => null];
        }
        $settings = ConfirmationSettings::current();
        $from = CarbonImmutable::instance($run->created_at ?? now());
        $reminder = $settings->max_reminders > 0 ? $this->afterQuiet($from->addMinutes($settings->reminder_after_minutes), $settings) : null;
        // each reminder waits for the one before it; the call comes after the last
        $last = $reminder?->addMinutes(($settings->max_reminders - 1) * $settings->reminder_after_minutes) ?? $from;

        return ['asks' => true, 'reason' => null, 'reminder_at' => $reminder?->toIso8601String(), 'call_at' => $last->addMinutes($settings->escalate_after_minutes)->toIso8601String()];
    }

    /** A reminder waits for the end of the seller's quiet hours (#194). */
    private function afterQuiet(CarbonImmutable $at, ConfirmationSettings $settings): CarbonImmutable
    {
        $range = $settings->section('ladder')['quiet_hours'] ?? null;
        $workspace = $this->tenant->require();
        if (! is_string($range) || ! EnsureFeatureEnabled::enabled('confirmation_ladder', $workspace)) {
            return $at;
        }
        $quiet = QuietHours::parse($range, app(WorkspaceLocale::class)->timezone($workspace));

        return $quiet->isQuiet($at) ? CarbonImmutable::instance($quiet->nextAllowed($at))->utc() : $at;
    }
}
