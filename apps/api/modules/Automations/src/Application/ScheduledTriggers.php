<?php

declare(strict_types=1);

namespace Modules\Automations\Application;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Str;
use Modules\Automations\Domain\TriggerType;
use Modules\Automations\Infrastructure\Models\Automation;
use Modules\Commerce\Application\AbandonedCartPages;
use Modules\Contacts\Application\ContactDirectory;
use Modules\Orders\Application\OrderReader;
use Modules\WhatsApp\Domain\PhoneNumber;
use Modules\Workspaces\Application\WorkspaceLocale;
use Throwable;

/**
 * The triggers the minute tick finds (queued per automation inside the workspace: Jobs\RunScheduledTrigger), each
 * automation from where it got to (`cursor_at`):
 *  - cart abandoned (#246): open carts with a phone, last updated `after_minutes` ago, read once in (update time, id)
 *    order from `cursor_key` (a first run looks back one hour past the delay, never at old carts); one run per cart; a
 *    batch a tick;
 *  - no order for N days (#240, win-back): once a day (the workspace's day, claimed by the first page), customers whose
 *    newest order was placed on the day N days ago, a page (`automations.scheduled_batch`) a job, each page queueing
 *    the next; one run per customer and day.
 */
final class ScheduledTriggers
{
    public function __construct(
        private readonly Enrollment $enrollment,
        private readonly AbandonedCartPages $carts,
        private readonly ContactDirectory $contacts,
        private readonly OrderReader $orders,
        private readonly WorkspaceLocale $locale,
    ) {}

    /** @return string|null where the next page starts (a win-back day with more customers), or null when done */
    public function run(Automation $automation, ?string $after = null): ?string
    {
        $index = null;
        foreach (AutomationIndex::active($automation->workspace_id) as $a) {
            if ($a['id'] === $automation->id) {
                $index = $a;
            }
        }
        if ($index === null) {
            return null;
        }

        return match ($index['trigger']) {
            TriggerType::CartAbandoned->value => $this->carts($automation, (int) ($index['params']['after_minutes'] ?? 60)),
            TriggerType::CustomerInactive->value => $this->inactive($automation, (int) ($index['params']['days'] ?? 30), $after),
            default => null,
        };
    }

    private static function batch(): int
    {
        return max(1, min(1000, (int) config('automations.scheduled_batch', 500)));
    }

    private function carts(Automation $automation, int $afterMinutes): null
    {
        $until = CarbonImmutable::now()->subMinutes($afterMinutes);
        $after = $automation->cursor_at === null ? $until->subHour() : CarbonImmutable::instance($automation->cursor_at);
        // keyset on (update time, id): carts sharing an update time at a batch boundary are never skipped
        $cursor = self::cursor($automation->cursor_key, $automation->cursor_at);
        $carts = $this->carts->page($cursor, $after, $until, self::batch());
        if ($carts === []) {
            return null;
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
        foreach ($carts as $cart) {
            $contact = isset($byPhone[$cart['id']]) ? ($ids[$byPhone[$cart['id']]] ?? null) : null;
            if ($contact !== null) {
                $this->enrollment->enter($automation->id, $contact, TriggerType::CartAbandoned, 'cart:'.$cart['id'], ['cart_id' => $cart['id']]);
            }
        }
        $last = end($carts);
        $automation->update(['cursor_at' => CarbonImmutable::parse($last['updated_at']), 'cursor_key' => $last['updated_at'].'|'.$last['id']]);

        return null; // the next batch on the next tick
    }

    /**
     * The cart cursor (`time|id`), or null without a valid one: then `cursor_at` alone. The release before moves (or
     * clears) only `cursor_at`, during a rolling deploy or after a rollback: a key that no longer matches it is stale and
     * never read, so old carts are not gone through again.
     *
     * @return array{updated_at: string, id: string}|null
     */
    private static function cursor(?string $key, ?DateTimeInterface $at): ?array
    {
        $parts = $key === null ? [] : explode('|', $key, 2);
        if ($at === null || count($parts) !== 2 || ! Str::isUuid($parts[1]) || strtotime($parts[0]) !== $at->getTimestamp()) {
            return null;
        }

        return ['updated_at' => $parts[0], 'id' => $parts[1]];
    }

    private function inactive(Automation $automation, int $days, ?string $after): ?string
    {
        $zone = $this->locale->timezone($automation->workspace_id);
        $today = CarbonImmutable::now($zone)->startOfDay();
        if ($after === null) {
            if ($automation->cursor_at !== null && CarbonImmutable::instance($automation->cursor_at)->setTimezone($zone)->gte($today)) {
                return null; // done (or going) today
            }
            $automation->update(['cursor_at' => now()]); // the day is claimed: later ticks start nothing; the pages go on
        }
        $from = $today->subDays($days)->startOfDay();
        $batch = self::batch();
        $contacts = $this->orders->contactsLastOrderedBetween($from->utc(), $from->addDay()->startOfDay()->utc(), $batch, $after);
        foreach ($contacts as $contact) {
            // the key names the customer: the run key is unique per automation, across its customers
            $this->enrollment->enter($automation->id, $contact, TriggerType::CustomerInactive, 'inactive:'.$contact.':'.$today->format('Y-m-d'), []);
        }

        return count($contacts) === $batch ? $contacts[$batch - 1] : null;
    }
}
