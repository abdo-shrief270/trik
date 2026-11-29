<?php

declare(strict_types=1);

namespace Modules\Platform\Application\Lab;

use App\Support\Tenancy\TenantContext;
use Modules\Commerce\Application\LabStores;
use Modules\Inbox\Application\ConversationReader;
use Modules\Orders\Application\OrderReader;
use Modules\Platform\Domain\LabRunStatus;
use Modules\Platform\Domain\LabScenario;
use Modules\Platform\Infrastructure\Models\LabRun;
use Modules\WhatsApp\Application\LabNumbers;

/**
 * Follows a run through the pipeline (ADR 0014 §3): delivery accepted → stored → processed → what it became. Each step
 * is done, waiting or failed, with when it happened. A run passes when every step is done, and fails on a failed step
 * or when it is still waiting after the timeout; the verdict is saved once reached.
 */
final class LabTracer
{
    public const int TIMEOUT_SECONDS = 60;

    public function __construct(
        private readonly TenantContext $tenant,
        private readonly LabNumbers $numbers,
        private readonly LabStores $stores,
        private readonly OrderReader $orders,
        private readonly ConversationReader $conversations,
    ) {}

    /** @return list<array{key: string, label: string, state: string, at: string|null, detail: string|null}> */
    public function trace(LabRun $run): array
    {
        $accepted = self::step('accepted', 'The intake accepted the delivery', match (true) {
            $run->response === null => $run->status === LabRunStatus::Failed ? 'failed' : 'waiting',
            $run->response['status'] >= 200 && $run->response['status'] < 300 => 'done',
            default => 'failed',
        }, $run->sent_at?->toIso8601String(), $run->response !== null ? "HTTP {$run->response['status']} in {$run->response['ms']} ms" : $run->error);

        $steps = [$accepted];
        if ($accepted['state'] === 'done') {
            $kind = $run->scenario->kind();
            $steps = [...$steps, ...$this->tenant->run($run->workspace_id, fn (): array => match ($kind) {
                'message', 'status' => $this->whatsapp($run, $kind),
                'order' => $this->order($run),
                default => [],
            })];
        }

        $this->verdict($run, $steps);

        return $steps;
    }

    /** @return list<array{key: string, label: string, state: string, at: string|null, detail: string|null}> */
    private function whatsapp(LabRun $run, string $kind): array
    {
        $refs = $run->refs;
        $t = $this->numbers->trace($refs['number_id'], $refs['message_id'], $kind, $run->created_at->copy()->subMinute());
        $failedProcessing = $t['processed_at'] === null && $t['last_error'] !== null && $t['attempts'] >= 3;

        $steps = [
            self::step('stored', 'Stored in the webhook log', $t['stored_at'] !== null ? 'done' : 'waiting', $t['stored_at']),
            self::step('processed', 'Processed by the queue', $t['processed_at'] !== null ? 'done' : ($failedProcessing ? 'failed' : 'waiting'), $t['processed_at'], $t['last_error']),
        ];

        $message = $t['message'];
        if ($kind === 'status') {
            $expected = $refs['expect_status'] ?? '';
            $reached = $message !== null && ($message['status'] === $expected || ($expected === 'delivered' && $message['status'] === 'read'));
            $steps[] = self::step('status', "The message is marked {$expected}", $reached ? 'done' : 'waiting', null, $message !== null ? "now: {$message['status']}" : null);

            return $steps;
        }

        $steps[] = self::step('message', 'Recorded as a message', $message !== null ? 'done' : 'waiting', null, $message !== null ? "type {$message['type']}" : null);
        $conversation = $message !== null ? $this->conversations->forPhone($refs['contact'] ?? '') : null;
        $steps[] = self::step('conversation', 'In the inbox', $conversation !== null ? 'done' : 'waiting', $conversation['last_message_at'] ?? null,
            $conversation !== null ? "{$conversation['status']}, {$conversation['unread_count']} unread" : null);

        return $steps;
    }

    /** @return list<array{key: string, label: string, state: string, at: string|null, detail: string|null}> */
    private function order(LabRun $run): array
    {
        $refs = $run->refs;
        $d = $this->stores->delivery($refs['store_id'], $refs['delivery_id']);
        $failedProcessing = $d !== null && $d['processed_at'] === null && $d['last_error'] !== null && $d['attempts'] >= 3;
        // skipped (unmappable), or an update dropped as stale: what was sent never reached the order
        $skipped = $d !== null && is_string($d['outcome']) && (str_starts_with($d['outcome'], 'skipped')
            || ($d['outcome'] === 'stale' && $run->scenario !== LabScenario::ShopifyOrderCreated && $run->scenario !== LabScenario::EasyOrdersOrderCreated));

        $steps = [
            self::step('stored', 'Stored in the store webhook log', $d !== null ? 'done' : 'waiting', $d['stored_at'] ?? null),
            self::step('processed', 'Processed by the queue', match (true) {
                $d === null || ($d['processed_at'] === null && ! $failedProcessing) => 'waiting',
                $failedProcessing || $skipped => 'failed',
                default => 'done',
            }, $d['processed_at'] ?? null, $d['last_error'] ?? $d['outcome'] ?? null),
        ];

        $order = $this->orders->findByExternal($refs['source'], $refs['external_id']);
        $expected = $refs['expect_status'] ?? '';
        $steps[] = self::step('order', $expected !== '' ? "The order is {$expected} in Trik" : 'The order is in Trik',
            $order !== null && ($expected === '' || $order->status->value === $expected) ? 'done' : 'waiting',
            null, $order !== null ? "{$order->number}: {$order->status->value}, ".number_format($order->total / 100, 2)." {$order->currency}" : null);

        return $steps;
    }

    /** @param list<array{key: string, label: string, state: string, at: string|null, detail: string|null}> $steps */
    private function verdict(LabRun $run, array $steps): void
    {
        if ($run->status->finished() || $run->status === LabRunStatus::Queued) {
            return;
        }

        $states = array_column($steps, 'state');
        $status = match (true) {
            in_array('failed', $states, true) => LabRunStatus::Failed,
            ! in_array('waiting', $states, true) => LabRunStatus::Passed,
            $run->sent_at !== null && $run->sent_at->lt(now()->subSeconds(self::TIMEOUT_SECONDS)) => LabRunStatus::Failed,
            default => null,
        };
        if ($status === null) {
            return;
        }

        $run->forceFill([
            'status' => $status,
            'finished_at' => now(),
            'error' => $status === LabRunStatus::Failed && ! in_array('failed', $states, true) ? 'Timed out after '.self::TIMEOUT_SECONDS.' s waiting for: '.implode(', ', array_column(array_filter($steps, fn (array $s): bool => $s['state'] === 'waiting'), 'label')) : $run->error,
        ])->save();
    }

    /** @return array{key: string, label: string, state: string, at: string|null, detail: string|null} */
    private static function step(string $key, string $label, string $state, ?string $at = null, ?string $detail = null): array
    {
        return ['key' => $key, 'label' => $label, 'state' => $state, 'at' => $at, 'detail' => $detail];
    }
}
