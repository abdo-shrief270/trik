<?php

declare(strict_types=1);

namespace Modules\Platform\Application\Lab;

use App\Support\Tenancy\TenantContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Carbon;
use Modules\Commerce\Application\LabStores;
use Modules\Confirmation\Application\LabSetup;
use Modules\Orders\Application\OrderReader;
use Modules\Orders\Application\OrderSnapshot;
use Modules\Platform\Domain\LabJourney;
use Modules\Platform\Domain\LabRunStatus;
use Modules\Platform\Domain\LabScenario;
use Modules\Platform\Infrastructure\Models\LabCheck;
use Modules\Platform\Infrastructure\Models\LabEnvironment;
use Modules\Platform\Infrastructure\Models\LabRun;
use Modules\WhatsApp\Application\LabNumbers;
use Throwable;

/**
 * Advances a System Lab check (#438) as far as it can, then dispatches itself again a second later while it waits for
 * an effect. It never sleeps on a worker: the webhook deliveries it sends are processed by the same workers.
 *
 * A step either is done, is still waiting (until its timeout), or failed. A failed step fails its journey (the rest
 * of that journey is skipped) and the check moves on to the next journey. The check passes when every journey did.
 */
final class AdvanceLabCheck implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 120;

    /** How long one tick may keep going before handing over (seconds). */
    private const int TICK_SECONDS = 20;

    public function __construct(public readonly string $checkId)
    {
        $this->onQueue((string) config('trik.lab.queue', 'default'));
    }

    public function uniqueId(): string
    {
        return $this->checkId;
    }

    public function handle(LabSender $sender, LabTracer $tracer, TenantContext $tenant, OrderReader $orders, LabNumbers $numbers, LabStores $stores, LabSetup $confirmation): void
    {
        $check = LabCheck::query()->find($this->checkId);
        $env = $check === null ? null : LabEnvironment::query()->find($check->environment_id);
        if ($check === null || $env === null || in_array($check->status, [LabCheck::PASSED, LabCheck::FAILED], true)) {
            return;
        }

        $check->ticks++;
        if ($check->status === LabCheck::QUEUED) {
            $this->start($check);
        }

        $started = microtime(true);
        $state = $check->state;
        $results = $check->results;
        $paused = false;

        while (! $paused && microtime(true) - $started < self::TICK_SECONDS) {
            $j = (int) $state['j'];
            if ($j >= count($results)) {
                break;
            }
            $journey = LabJourney::from($results[$j]['journey']);
            $steps = $journey->steps();
            $s = (int) $state['s'];

            if ($results[$j]['status'] === 'pending') {
                $results[$j]['status'] = 'running';
                $results[$j]['started_at'] = now()->toIso8601String();
                $state['ctx'] = ['since' => now()->subSecond()->toIso8601String()];
                $state['step_started_at'] = now()->toIso8601String();
            }

            [$outcome, $detail, $runId] = $this->step($steps[$s], $state, $check, $env, $sender, $tracer, $tenant, $orders, $numbers, $stores, $confirmation);

            if ($outcome === 'wait') {
                $waited = now()->diffInSeconds(Carbon::parse((string) $state['step_started_at']));
                if (abs($waited) < (int) config('trik.lab.step_timeout', 45)) {
                    $results[$j]['steps'][$s] = [...$results[$j]['steps'][$s], 'state' => 'waiting', 'detail' => $detail];
                    $paused = true;

                    continue;
                }
                $outcome = 'failed';
                $detail = 'Timed out after '.(int) config('trik.lab.step_timeout', 45).' s'.($detail !== null ? " ({$detail})" : '');
            }

            $results[$j]['steps'][$s] = [...$results[$j]['steps'][$s], 'state' => $outcome, 'at' => now()->toIso8601String(), 'detail' => $detail, 'run_id' => $runId ?? ($results[$j]['steps'][$s]['run_id'] ?? null)];
            $state['step_started_at'] = now()->toIso8601String();

            if ($outcome === 'failed') {
                foreach (array_keys($results[$j]['steps']) as $k) {
                    if ($k > $s) {
                        $results[$j]['steps'][$k]['state'] = 'skipped';
                    }
                }
                $results[$j] = [...$results[$j], 'status' => 'failed', 'finished_at' => now()->toIso8601String()];
                $state = [...$state, 'j' => $j + 1, 's' => 0];
            } elseif ($s + 1 >= count($steps)) {
                $results[$j] = [...$results[$j], 'status' => 'passed', 'finished_at' => now()->toIso8601String()];
                $state = [...$state, 'j' => $j + 1, 's' => 0];
            } else {
                $state['s'] = $s + 1;
            }
        }

        $done = (int) $state['j'] >= count($results);
        $out = ! $done && $check->ticks >= (int) config('trik.lab.check_max_ticks', 400);
        $check->forceFill([
            'state' => $state,
            'results' => $results,
            'status' => $done || $out ? (! $out && collect($results)->every(fn (array $r): bool => $r['status'] === 'passed') ? LabCheck::PASSED : LabCheck::FAILED) : LabCheck::RUNNING,
            'finished_at' => $done || $out ? now() : null,
            'ticks' => $check->ticks,
        ])->save();

        if (! $done && ! $out) {
            self::dispatch($check->id)->delay(now()->addSecond());
        }
    }

    private function start(LabCheck $check): void
    {
        $check->status = LabCheck::RUNNING;
        $check->started_at = now();
        $check->state = ['j' => 0, 's' => 0, 'ctx' => [], 'step_started_at' => now()->toIso8601String()];
        $check->results = array_map(fn (string $key): array => [
            'journey' => $key,
            'label' => LabJourney::from($key)->label(),
            'status' => 'pending',
            'started_at' => null,
            'finished_at' => null,
            'steps' => array_map(fn (array $step): array => ['label' => LabJourney::describe($step), 'state' => 'pending', 'at' => null, 'detail' => null, 'run_id' => null], LabJourney::from($key)->steps()),
        ], $check->journeys);
    }

    /**
     * Runs one step. Returns [done|wait|failed, detail, run id].
     *
     * @param  list<string>  $step
     * @param  array<string, mixed>  $state
     * @return array{0: string, 1: string|null, 2: string|null}
     */
    private function step(array $step, array &$state, LabCheck $check, LabEnvironment $env, LabSender $sender, LabTracer $tracer, TenantContext $tenant, OrderReader $orders, LabNumbers $numbers, LabStores $stores, LabSetup $confirmation): array
    {
        /** @var array<string, string> $ctx */
        $ctx = $state['ctx'] ?? [];

        try {
            if ($step[0] === 'send') {
                $env->refresh();
                $run = $sender->create($env, LabScenario::from($step[1]), $check->started_by, $check->id);
                $sender->send($run);
                $run->refresh();
                $state['ctx'] = [...$ctx, 'run' => $run->id, ...array_filter(['source' => $run->refs['source'] ?? null, 'external_id' => $run->refs['external_id'] ?? null])];

                return $run->status === LabRunStatus::Failed
                    ? ['failed', $run->error, $run->id]
                    : ['done', isset($run->response['status']) ? "HTTP {$run->response['status']} in {$run->response['ms']} ms" : null, $run->id];
            }

            return $tenant->run($check->workspace_id, function () use ($step, &$state, $ctx, $env, $tracer, $orders, $numbers, $stores, $confirmation): array {
                $order = isset($ctx['external_id'], $ctx['source']) ? $orders->findByExternal($ctx['source'], $ctx['external_id']) : null;

                if ($step[0] === 'act') { // fast_forward_until_escalated
                    if ($order === null) {
                        return ['failed', 'No order to move forward', null];
                    }
                    for ($i = 0, $run = $confirmation->run($order->id); $i < 8 && $run !== null && $run['status'] !== 'escalated'; $i++) {
                        $run = $confirmation->fastForward($order->id);
                    }

                    return $run !== null && $run['status'] === 'escalated'
                        ? ['done', "{$run['reminders_sent']} reminder(s), then escalated", null]
                        : ['failed', 'The run did not escalate (now: '.($run['status'] ?? 'none').')', null];
                }

                return $this->condition($step, $state, $ctx, $order, $env, $tracer, $numbers, $stores, $confirmation);
            });
        } catch (LabNotReady $e) {
            return ['failed', $e->getMessage(), null];
        } catch (Throwable $e) {
            report($e);

            return ['failed', 'Error: '.mb_substr($e->getMessage(), 0, 300), null];
        }
    }

    /**
     * @param  list<string>  $step
     * @param  array<string, mixed>  $state
     * @param  array<string, string>  $ctx
     * @return array{0: string, 1: string|null, 2: string|null}
     */
    private function condition(array $step, array &$state, array $ctx, ?OrderSnapshot $order, LabEnvironment $env, LabTracer $tracer, LabNumbers $numbers, LabStores $stores, LabSetup $confirmation): array
    {
        switch ($step[1]) {
            case 'run_passed':
                $run = LabRun::query()->find($ctx['run'] ?? '');
                if ($run === null) {
                    return ['failed', 'No run to follow', null];
                }
                $trace = $tracer->trace($run);
                $last = end($trace) ?: null;

                return match ($run->status) {
                    LabRunStatus::Passed => ['done', $last['detail'] ?? null, $run->id],
                    LabRunStatus::Failed => ['failed', $run->error ?? collect($trace)->firstWhere('state', 'failed')['detail'] ?? 'failed', $run->id],
                    default => ['wait', $last['label'] ?? null, $run->id],
                };

            case 'template_sent':
                if ($order === null) {
                    return ['wait', 'the order is not in Trik yet', null];
                }
                $run = $confirmation->run($order->id);
                if ($run !== null && $run['status'] === 'failed') {
                    return ['failed', "The confirmation failed ({$run['outcome']})", null];
                }
                $sent = $run === null ? null : $numbers->lastOutbound($env->secrets['number_id'], Carbon::parse($ctx['since']), $order->customerPhone);
                if ($sent === null || ! collect($sent['payloads'])->contains(fn (string $p): bool => str_ends_with($p, ':'.$run['id']))) {
                    return ['wait', $run === null ? 'no confirmation run yet' : "confirmation {$run['status']}", null];
                }
                $state['ctx'] = [...$ctx, 'template' => $sent['provider_message_id']];

                return ['done', "{$sent['type']} {$sent['provider_message_id']}", null];

            case 'order_status':
                return $order !== null && $order->status->value === $step[2]
                    ? ['done', "{$order->number}: {$order->status->value}", null]
                    : ['wait', $order !== null ? "now: {$order->status->value}" : 'no order', null];

            case 'write_back':
                $writes = $order === null ? [] : $stores->writeBacks($env->workspace_id, $order->id);
                $hit = collect($writes)->first(fn (array $w): bool => $w['status'] === $step[2]);

                return $hit !== null ? ['done', "{$hit['source']}: {$hit['what']} → {$hit['status']} (recorded, not sent)", null] : ['wait', count($writes).' recorded so far', null];

            case 'confirmation':
                $run = $order === null ? null : $confirmation->run($order->id);

                return $run !== null && $run['status'] === $step[2] && $run['outcome'] === $step[3]
                    ? ['done', "{$run['status']} ({$run['outcome']})", null]
                    : ['wait', $run !== null ? "now: {$run['status']}".($run['outcome'] ? " ({$run['outcome']})" : '') : 'no run', null];
        }

        return ['failed', "Unknown step {$step[1]}", null];
    }
}
