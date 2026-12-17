<?php

declare(strict_types=1);

namespace Modules\Automations\Application;

use Carbon\CarbonImmutable;
use Modules\Automations\Domain\TriggerType;
use Modules\Automations\Infrastructure\Models\Automation;
use Modules\Commerce\Application\AbandonedCarts;
use Modules\Contacts\Application\ContactDirectory;
use Modules\Orders\Application\OrderReader;
use Modules\WhatsApp\Domain\PhoneNumber;
use Modules\Workspaces\Application\WorkspaceLocale;
use Throwable;

/**
 * The triggers the minute tick finds (inside the workspace), each automation from where it got to (`cursor_at`):
 *  - cart abandoned (#246): open carts with a phone, last updated `after_minutes` ago, read once in update order (a
 *    first run looks back one hour past the delay, never at old carts); one run per cart;
 *  - no order for N days (#240, win-back): once a day (the workspace's day), customers whose newest order was placed on
 *    the day N days ago; one run per customer and day.
 */
final class ScheduledTriggers
{
    private const int BATCH = 500;

    public function __construct(
        private readonly Enrollment $enrollment,
        private readonly AbandonedCarts $carts,
        private readonly ContactDirectory $contacts,
        private readonly OrderReader $orders,
        private readonly WorkspaceLocale $locale,
    ) {}

    /** @return int runs started */
    public function run(Automation $automation): int
    {
        $index = null;
        foreach (AutomationIndex::active($automation->workspace_id) as $a) {
            if ($a['id'] === $automation->id) {
                $index = $a;
            }
        }
        if ($index === null) {
            return 0;
        }

        return match ($index['trigger']) {
            TriggerType::CartAbandoned->value => $this->carts($automation, (int) ($index['params']['after_minutes'] ?? 60)),
            TriggerType::CustomerInactive->value => $this->inactive($automation, (int) ($index['params']['days'] ?? 30)),
            default => 0,
        };
    }

    private function carts(Automation $automation, int $afterMinutes): int
    {
        $until = CarbonImmutable::now()->subMinutes($afterMinutes);
        $after = $automation->cursor_at === null ? $until->subHour() : CarbonImmutable::instance($automation->cursor_at);
        $carts = $this->carts->between($after, $until, self::BATCH);
        if ($carts === []) {
            return 0;
        }
        $byPhone = [];
        foreach ($carts as $cart) {
            try {
                $byPhone[$cart['id']] = PhoneNumber::fromString($cart['phone'])->digits;
            } catch (Throwable) {
                // a phone that isn't one: no customer to remind
            }
        }
        $names = []; // a new customer takes the cart's name (an existing one keeps theirs)
        foreach ($carts as $cart) {
            if (isset($byPhone[$cart['id']])) {
                $names[$byPhone[$cart['id']]] ??= is_string($cart['name']) && trim($cart['name']) !== '' ? trim($cart['name']) : null;
            }
        }
        $ids = $this->contacts->resolve($names);
        $started = 0;
        foreach ($carts as $cart) {
            $contact = isset($byPhone[$cart['id']]) ? ($ids[$byPhone[$cart['id']]] ?? null) : null;
            if ($contact !== null && $this->enrollment->enter($automation->id, $contact, TriggerType::CartAbandoned, 'cart:'.$cart['id'], ['cart_id' => $cart['id']]) === 'started') {
                $started++;
            }
        }
        $automation->update(['cursor_at' => CarbonImmutable::parse(end($carts)['updated_at'])]);

        return $started;
    }

    private function inactive(Automation $automation, int $days): int
    {
        $zone = $this->locale->timezone($automation->workspace_id);
        $today = CarbonImmutable::now($zone)->startOfDay();
        if ($automation->cursor_at !== null && CarbonImmutable::instance($automation->cursor_at)->setTimezone($zone)->gte($today)) {
            return 0; // done today
        }
        $from = $today->subDays($days);
        $started = 0;
        foreach ($this->orders->contactsLastOrderedBetween($from->utc(), $from->addDay()->utc(), 5000) as $contact) {
            if ($this->enrollment->enter($automation->id, $contact, TriggerType::CustomerInactive, 'inactive:'.$today->format('Y-m-d'), []) === 'started') {
                $started++;
            }
        }
        $automation->update(['cursor_at' => now()]);

        return $started;
    }
}
