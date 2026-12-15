<?php

declare(strict_types=1);

namespace Modules\Confirmation\Application;

use Illuminate\Support\Facades\DB;
use Modules\Confirmation\Infrastructure\Models\Attempt;
use Modules\MessageCosts\Application\LocalEstimate;
use Modules\MessageCosts\Application\RateCatalog;
use Modules\MessageCosts\Domain\Market;
use Modules\MessageCosts\Domain\PricingCategory;

/**
 * The confirmation ladder's log (#194): every message, call and SMS for an order, with its estimated cost. A template is
 * priced at Meta's utility rate for the customer's market on the day (MessageCosts' rate catalogue, #560); a session
 * message inside the 24-hour window is free; a call or an SMS has no Meta cost (null). What Meta finally bills stays
 * in the cost meter, from the delivery's pricing.
 */
final class Attempts
{
    public function __construct(private readonly RateCatalog $rates) {}

    /**
     * @param  'whatsapp'|'call'|'sms'  $channel
     * @param  array{run_id?: string|null, call_id?: string|null, outcome?: string|null, message_id?: string|null, cost_micros?: int|null, agent_id?: string|null, note?: string|null, callback_at?: \DateTimeInterface|null}  $extra
     */
    public function log(string $orderId, string $channel, string $step, array $extra = []): Attempt
    {
        return Attempt::query()->create(['order_id' => $orderId, 'channel' => $channel, 'step' => $step, 'created_at' => now(), ...$extra]);
    }

    /** What a utility template to this number is estimated to cost today, in micros of USD. */
    public function templateCost(string $phone): int
    {
        return $this->rates->forCategory(PricingCategory::Utility, now())[Market::fromPhone($phone)->value] ?? 0;
    }

    /**
     * An order's ladder, oldest first, and its estimated cost.
     *
     * @return array{attempts: list<array<string, mixed>>, cost_micros: int, cost_egp: array<string, mixed>}
     */
    public function forOrder(string $orderId): array
    {
        $rows = Attempt::query()->where('order_id', $orderId)->orderBy('created_at')->orderBy('id')->limit(200)->get();
        $cost = (int) $rows->sum(fn (Attempt $a): int => (int) $a->cost_micros);

        return ['attempts' => array_values($rows->map(fn (Attempt $a): array => $a->toApi())->all()), 'cost_micros' => $cost, 'cost_egp' => LocalEstimate::egp($cost)];
    }

    /**
     * For reports (#560's analytics): the ladder's steps between two moments, per channel and step, with their cost.
     *
     * @return list<array{channel: string, step: string, outcome: string|null, count: int, cost_micros: int}>
     */
    public function summary(\DateTimeInterface $from, \DateTimeInterface $to): array
    {
        $rows = DB::select(
            'select channel, step, outcome, count(*) as n, coalesce(sum(cost_micros), 0) as cost from confirmation_attempts'
            .' where created_at >= ? and created_at < ? group by channel, step, outcome order by channel, step, outcome',
            [$from, $to],
        );

        return array_values(array_map(function (object $row): array {
            $r = array_map(fn (mixed $v): ?string => is_scalar($v) ? (string) $v : null, get_object_vars($row));

            return ['channel' => (string) $r['channel'], 'step' => (string) $r['step'], 'outcome' => $r['outcome'] ?? null, 'count' => (int) $r['n'], 'cost_micros' => (int) $r['cost']];
        }, $rows));
    }
}
