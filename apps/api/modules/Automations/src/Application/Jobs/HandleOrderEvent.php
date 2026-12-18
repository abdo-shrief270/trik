<?php

declare(strict_types=1);

namespace Modules\Automations\Application\Jobs;

use App\Support\Tenancy\TenantContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\DB;
use Modules\Automations\Application\AutomationIndex;
use Modules\Automations\Application\Enrollment;
use Modules\Automations\Domain\TriggerType;
use Modules\Orders\Application\OrderReader;

/**
 * An order event (#246): a new order ends the customer's runs whose journey exits when they order (#240), in one
 * statement; then the automations the event starts (a refused order is one returned without ever being delivered).
 * The trigger key is the order and the event: a redelivered store webhook starts nothing twice.
 */
final class HandleOrderEvent implements ShouldQueue
{
    use Dispatchable;
    use Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [10, 60];

    /** @param string $keySuffix  set for events that may repeat on one order (each failed delivery attempt) */
    public function __construct(public readonly string $orderId, public readonly ?string $trigger, public readonly bool $exits, public readonly string $keySuffix = '') {}

    public function handle(OrderReader $orders, Enrollment $enrollment, TenantContext $tenant): void
    {
        $order = $orders->find($this->orderId);
        if ($order === null) {
            return;
        }
        if ($this->exits) {
            DB::update(<<<'SQL'
                update automations_runs r set status = 'exited', exit_reason = 'ordered', next_at = null, finished_at = now(), updated_at = now()
                from automations_versions v
                where v.id = r.version_id and r.workspace_id = ? and r.contact_id = ? and r.status in ('running', 'waiting')
                  and coalesce((v.definition -> 'exit' ->> 'on_order')::boolean, false)
                  and coalesce(r.context ->> 'order_id', '') <> ?
                SQL, [$tenant->require(), $order->contactId, $order->id]);
        }
        $trigger = $this->trigger === null ? null : TriggerType::from($this->trigger);
        if ($trigger === null || ($trigger === TriggerType::OrderRefused && $order->deliveredAt !== null)) {
            return;
        }
        foreach (AutomationIndex::forTriggers($tenant->require(), [$trigger]) as $a) {
            $enrollment->enter($a['id'], $order->contactId, $trigger, 'order:'.$order->id.':'.$trigger->value.$this->keySuffix, ['order_id' => $order->id]);
        }
    }
}
