<?php

declare(strict_types=1);

namespace Modules\Couriers\Application;

use App\Support\Http\Problem;
use Illuminate\Support\Facades\DB;
use Modules\Couriers\Application\Jobs\BookHandoffOrder;
use Modules\Couriers\Infrastructure\Models\Handoff;
use Modules\Orders\Application\OrderReader;
use Modules\Workspaces\Application\AuditLog;

/**
 * Bulk handoff (#195): up to 100 confirmed orders to couriers at once. Each order is booked by its own job (a courier's
 * API can take seconds per parcel), through Shipments::book with the account asked for, or each order's suggested
 * courier (#204) when none is. The handoff keeps each order's result (booked with its tracking number, or the problem
 * code) for the screen to poll. Runs inside the workspace.
 */
final class Handoffs
{
    public const MAX = 100;

    public function __construct(
        private readonly OrderReader $orders,
        private readonly CourierAccounts $accounts,
        private readonly Shipments $shipments,
        private readonly AuditLog $audit,
    ) {}

    /** @param list<string> $orderIds */
    public function start(array $orderIds, ?string $accountId, ?string $actorId): Handoff
    {
        $orderIds = array_values(array_unique($orderIds));
        if ($accountId !== null) {
            $this->accounts->find($accountId); // 404 before anything is queued
        }
        $found = $this->orders->many($orderIds);
        $results = [];
        foreach ($orderIds as $id) {
            $results[$id] = isset($found[$id]) ? ['status' => 'queued'] : ['status' => 'failed', 'error' => 'not-found'];
        }
        $missing = count($orderIds) - count($found);

        $handoff = DB::transaction(function () use ($orderIds, $accountId, $actorId, $results, $missing, $found): Handoff {
            $handoff = Handoff::query()->create([
                'account_id' => $accountId,
                'status' => $missing === count($orderIds) ? 'done' : 'running',
                'total' => count($orderIds),
                'failed' => $missing,
                'results' => $results,
                'requested_by' => $actorId,
                'finished_at' => $missing === count($orderIds) ? now() : null,
            ]);
            foreach ($orderIds as $id) {
                if (isset($found[$id])) {
                    BookHandoffOrder::dispatch($handoff->id, $id)->afterCommit();
                }
            }

            return $handoff;
        });
        $this->audit->workspace($handoff->workspace_id, 'couriers.handoff_started', $actorId, null, ['handoff_id' => $handoff->id, 'orders' => count($orderIds), 'account_id' => $accountId]);

        return $handoff;
    }

    /** One order of a handoff (its job): booked, or the problem that stopped it. */
    public function bookOne(string $handoffId, string $orderId): void
    {
        $handoff = Handoff::query()->find($handoffId);
        if ($handoff === null || ($handoff->results[$orderId]['status'] ?? null) !== 'queued') {
            return;
        }
        try {
            [$shipment, $created] = $this->shipments->book($orderId, $handoff->account_id, null, $handoff->requested_by);
            $result = ['status' => $created ? 'booked' : 'existing', 'tracking_number' => $shipment->tracking_number, 'provider' => $shipment->provider];
        } catch (Problem $e) {
            $result = ['status' => 'failed', 'error' => $e->problemCode];
        } catch (\Throwable $e) {
            report($e); // the handoff must still finish: this order shows as failed, the rest go on
            $result = ['status' => 'failed', 'error' => 'error'];
        }

        DB::transaction(function () use ($handoffId, $orderId, $result): void {
            $handoff = Handoff::query()->lockForUpdate()->findOrFail($handoffId);
            if (($handoff->results[$orderId]['status'] ?? null) !== 'queued') {
                return;
            }
            $results = $handoff->results;
            $results[$orderId] = $result;
            $handoff->results = $results;
            $result['status'] === 'failed' ? $handoff->failed++ : $handoff->booked++;
            if ($handoff->booked + $handoff->failed >= $handoff->total) {
                $handoff->status = 'done';
                $handoff->finished_at = now();
            }
            $handoff->save();
        });
    }

    public function find(string $id): Handoff
    {
        return Handoff::query()->find($id) ?? throw Problem::notFound();
    }
}
