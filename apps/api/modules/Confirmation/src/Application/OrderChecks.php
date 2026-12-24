<?php

declare(strict_types=1);

namespace Modules\Confirmation\Application;

use App\Http\Middleware\EnsureFeatureEnabled;
use App\Support\Messaging\SmsSender;
use App\Support\Tenancy\TenantContext;
use Modules\Confirmation\Domain\PhoneRules;
use Modules\Confirmation\Infrastructure\Models\ConfirmationSettings;
use Modules\Orders\Application\DuplicateOrders;
use Modules\Orders\Application\ManageOrder;
use Modules\Orders\Application\OrderSnapshot;
use Throwable;

/**
 * Duplicate and fake order checks (#198), when the order's confirmation starts:
 *  - an invalid number (`PhoneRules`): no WhatsApp at all, straight to a person;
 *  - the same phone, or the same written address, on another order within the window: flagged, and per the seller's
 *    `duplicate_action` sent to the call queue or held;
 *  - later, a number WhatsApp refuses (error 131026, "not on WhatsApp"): flagged, an SMS when `sms_fallback` is on
 *    (no SMS provider yet: the fake one), and the call queue.
 * Behind `order_checks` and the seller's `checks.enabled`. What was found is on the order (`checks`) and its timeline.
 */
final class OrderChecks
{
    public function __construct(
        private readonly DuplicateOrders $duplicates,
        private readonly ManageOrder $manage,
        private readonly TenantContext $tenant,
        private readonly Attempts $attempts,
    ) {}

    public function enabled(): bool
    {
        return EnsureFeatureEnabled::enabled('order_checks', $this->tenant->require()) && (bool) ConfirmationSettings::current()->section('checks')['enabled'];
    }

    /** @return 'invalid_number'|'duplicate'|null why a person takes the order instead of WhatsApp */
    public function atStart(OrderSnapshot $order): ?string
    {
        if (! $this->enabled()) {
            return null;
        }
        $settings = ConfirmationSettings::current()->section('checks');
        $found = [];
        $invalid = PhoneRules::invalid($order->customerPhone);
        if ($invalid) {
            $found[] = 'invalid_number';
        }
        $dups = $this->duplicates->find($order, (int) $settings['duplicate_window_hours']);
        if ($dups['phone'] !== []) {
            $found[] = 'duplicate_phone';
        }
        if ($dups['address'] !== []) {
            $found[] = 'duplicate_address';
        }
        $this->manage->addChecks($order->id, $found, array_filter([
            'same_phone' => $dups['phone'], 'same_address' => $dups['address'], 'window_hours' => $found === [] ? null : $settings['duplicate_window_hours'],
        ]));

        if ($invalid) {
            return 'invalid_number';
        }
        if ($dups['phone'] === [] && $dups['address'] === []) {
            return null;
        }

        if ($settings['duplicate_action'] === 'hold') {
            $this->manage->hold($order->id, 'duplicate');
        }

        return in_array($settings['duplicate_action'], ['hold', 'call'], true) ? 'duplicate' : null;
    }

    /** WhatsApp refused the number (not on WhatsApp): flag it, and an SMS when the seller wants one. */
    public function notOnWhatsApp(OrderSnapshot $order): void
    {
        if (! $this->enabled()) {
            return;
        }
        $this->manage->addChecks($order->id, ['not_on_whatsapp']);
        $sms = app(SmsSender::class);
        if (! (bool) ConfirmationSettings::current()->section('checks')['sms_fallback'] || ! $sms->usable()) {
            return;
        }
        $language = ConfirmationSettings::current()->customerLanguage();
        $text = trans('confirmation::checks.sms', ['number' => $order->number], $language);
        try {
            $sent = $sms->send($order->customerPhone, $text);
        } catch (Throwable $e) {
            report($e);
            $sent = null;
        }
        $this->attempts->log($order->id, 'sms', 'sms', ['outcome' => $sent === null ? 'failed' : 'sent', 'note' => $sent]);
    }
}
