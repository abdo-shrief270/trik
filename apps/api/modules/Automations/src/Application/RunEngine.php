<?php

declare(strict_types=1);

namespace Modules\Automations\Application;

use App\Support\Authorization\PermissionRegistry;
use App\Support\Authorization\WorkspacePermissions;
use App\Support\Events\EventPublisher;
use App\Support\Events\IntegrationEvent;
use App\Support\Features\Features;
use App\Support\Http\SafeUrl;
use App\Support\Http\UnsafeUrl;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\HttpClientException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Modules\Automations\Application\Jobs\AdvanceRun;
use Modules\Automations\Domain\Definition;
use Modules\Automations\Domain\RunStatus;
use Modules\Automations\Domain\StepType;
use Modules\Automations\Domain\TriggerType;
use Modules\Automations\Infrastructure\Models\Automation;
use Modules\Automations\Infrastructure\Models\AutomationVersion;
use Modules\Automations\Infrastructure\Models\Run;
use Modules\Automations\Infrastructure\Models\RunStep;
use Modules\Commerce\Application\AbandonedCarts;
use Modules\Workspaces\Application\AuditLog;
use Modules\Workspaces\Application\SandboxWorkspaces;
use Psr\Http\Message\ResponseInterface;

/**
 * Moves a run through its steps (#245: idempotent and resumable).
 *
 * Each step is one transaction with the run's row locked: the step's row (unique per run and step) and what the step
 * did (a queued message, a tag…) commit together, so a retried or duplicated job finds the row and goes on from it
 * instead of doing the step again. A webhook is the exception: its row is committed as `pending` first, the endpoint
 * is called outside any transaction, then the outcome is written; a worker that dies in between leaves `pending`, which
 * the next run of the job marks failed (`outcome-unknown`) and never calls again: at most once.
 *
 * A wait (or marketing in quiet hours) puts the run to sleep (`waiting`, `next_at`); the minute tick queues it again
 * when it is due. A job takes at most `automations.steps_per_job` steps, then queues itself again.
 *
 * A run sends at most `automations.max_messages_per_run` messages (10): the sending step past it fails the run
 * (`message-cap-reached`) and is audited (`automation.message_cap_reached`). A template step's approval is looked up
 * before its transaction (the provider is never called while the run's row is locked).
 *
 * Steps act within the publisher's permissions as they are when the step runs, not as they were at publish: a step
 * that needs a permission the publisher no longer holds (or a publisher who left the workspace) fails the run
 * (`publisher-missing-permission`, shown as the automation's last error), and a webhook carries the phone only while
 * the publisher may still see phones.
 */
final class RunEngine
{
    public function __construct(
        private readonly TenantContext $tenant,
        private readonly StepRunner $runner,
        private readonly SafeUrl $safe,
        private readonly WorkspacePermissions $permissions,
        private readonly PermissionRegistry $registry,
        private readonly AuditLog $audit,
    ) {}

    public function advance(string $runId): void
    {
        $max = max(1, (int) config('automations.steps_per_job', 25));
        for ($i = 0; $i < $max; $i++) {
            // a template step's approval may need the provider (Meta): asked here, before the run's row is locked
            $this->prefetch($runId);
            $next = DB::transaction(fn (): bool|array => $this->step($runId));
            if (is_array($next)) {
                $this->callWebhook($next);

                continue;
            }
            if (! $next) {
                return;
            }
        }
        AdvanceRun::dispatch($runId); // more to do: a fresh job
    }

    /**
     * Before a template step's transaction: its approval is looked up now (it may ask the provider when the number's
     * cached list doesn't have it), so no provider call runs while the run's row is locked. Read without a lock; the
     * step's transaction checks everything again and uses this answer only for the same number and template.
     */
    private function prefetch(string $runId): void
    {
        $this->runner->forget();
        /** @var Run|null $run */
        $run = Run::query()->find($runId);
        if ($run === null || ! $run->status->isLive() || $run->current_step === null
            || ($run->status === RunStatus::Waiting && $run->next_at !== null && $run->next_at->isFuture())) {
            return;
        }
        $version = AutomationVersion::query()->find($run->version_id);
        $step = $version === null ? null : Definition::of($version->definition)->step($run->current_step);
        if ($step === null || ($step['type'] ?? null) !== StepType::SendTemplate->value
            || RunStep::query()->where('run_id', $run->id)->where('step_id', $run->current_step)->exists()) {
            return;
        }
        $this->runner->prefetch($step, new RunFacts($run->contact_id, $run->context));
    }

    /**
     * The job gave up on the run (its tries are spent): the run fails (`error`) instead of being woken by the tick again
     * and again. Needs the workspace (the queue's tenancy); without it nothing is changed.
     */
    public function giveUp(string $runId): void
    {
        if ($this->tenant->id() === null) {
            return;
        }
        DB::transaction(function () use ($runId): void {
            /** @var Run|null $run */
            $run = Run::query()->lockForUpdate()->find($runId);
            if ($run === null || ! $run->status->isLive()) {
                return;
            }
            $automation = Automation::query()->find($run->automation_id);
            if ($automation === null) {
                $this->finish($run, RunStatus::Failed, null, ['code' => 'error', 'detail' => 'The run stopped on an error.']);

                return;
            }
            $this->fail($run, $automation, 'error', (string) $run->current_step);
        });
    }

    /**
     * One step under the run's lock.
     *
     * @return bool|array{run_id: string, step_row: string, url: string, payload: array<string, mixed>} go on, stop, or call this webhook
     */
    private function step(string $runId): bool|array
    {
        /** @var Run|null $run */
        $run = Run::query()->lockForUpdate()->find($runId);
        if ($run === null || ! $run->status->isLive()) {
            return false;
        }
        if ($run->status === RunStatus::Waiting && $run->next_at !== null && $run->next_at->isFuture()) {
            return false; // woken early (a duplicate job): the tick wakes it when it is due
        }
        $workspaceId = $this->tenant->require();
        if (! Features::enabled('automations', $workspaceId)) {
            $this->sleep($run, CarbonImmutable::now()->addHour()); // turned off: wait, nothing is lost

            return false;
        }
        $automation = Automation::query()->find($run->automation_id);
        if ($automation === null || $automation->status === 'archived') {
            $this->finish($run, RunStatus::Exited, 'archived');

            return false;
        }
        $version = AutomationVersion::query()->find($run->version_id);
        if ($version === null) {
            $this->finish($run, RunStatus::Failed, null, ['code' => 'version-missing', 'detail' => 'The version this run started on is gone.']);

            return false;
        }
        $definition = Definition::of($version->definition);
        $stepId = $run->current_step;
        $step = $stepId === null ? null : $definition->step($stepId);
        if ($stepId === null || $step === null) {
            $this->finish($run, $stepId === null ? RunStatus::Completed : RunStatus::Failed, null,
                $stepId === null ? null : ['code' => 'step-missing', 'detail' => "No step \"{$stepId}\" in this version."]);

            return false;
        }
        $type = StepType::from((string) $step['type']);

        /** @var RunStep|null $done */
        $done = RunStep::query()->where('run_id', $run->id)->where('step_id', $stepId)->first();
        if ($done !== null) {
            return $this->resume($run, $definition, $done);
        }

        if ($type->sends() && $run->trigger_type === TriggerType::CartAbandoned->value && is_string($run->context['cart_id'] ?? null)
            && ! app(AbandonedCarts::class)->isOpen($run->context['cart_id'])) {
            $this->finish($run, RunStatus::Exited, 'cart-completed');

            return false;
        }

        $permission = $type->permission();
        if ($permission !== null && ! $this->publisherMay($workspaceId, $version->published_by, $permission)) {
            $this->record($run, $stepId, $type, StepOutcome::failed('publisher-missing-permission', ['permission' => $permission]), null);
            $this->fail($run, $automation, 'publisher-missing-permission', $stepId);

            return false;
        }

        if ($type->sends()) {
            $cap = max(1, (int) config('automations.max_messages_per_run', 10));
            if (RunStep::query()->where('run_id', $run->id)->whereNotNull('message_id')->count() >= $cap) {
                $this->record($run, $stepId, $type, StepOutcome::failed('message-cap-reached', ['cap' => $cap]), null);
                $this->fail($run, $automation, 'message-cap-reached', $stepId);
                $entry = ['automation_id' => $automation->id, 'name' => $automation->name, 'run_id' => $run->id, 'step_id' => $stepId, 'cap' => $cap];
                DB::afterCommit(fn () => $this->audit->workspace($workspaceId, 'automation.message_cap_reached', null, null, $entry));

                return false;
            }
        }

        $facts = new RunFacts($run->contact_id, $run->context);
        if ($type === StepType::Webhook) {
            return $this->prepareWebhook($run, $automation, $version, $step, $facts);
        }
        $outcome = $this->runner->run($step, $definition, $facts, $workspaceId,
            ['publisher_id' => $version->published_by, 'automation_name' => $automation->name, 'trigger' => $run->trigger_type]);

        if ($outcome->deferUntil !== null) {
            $this->sleep($run, $outcome->deferUntil);
            Log::info('automations.step_deferred', ['run' => $run->id, 'step' => $stepId, 'code' => $outcome->code]);

            return false;
        }
        $next = $outcome->next === false ? $definition->nextAfter($stepId) : $outcome->next;
        $this->record($run, $stepId, $type, $outcome, $next);

        if ($outcome->status === 'waiting' && $outcome->waitUntil !== null) {
            $this->sleep($run, $outcome->waitUntil);

            return false;
        }
        if ($outcome->status === 'failed') {
            $this->fail($run, $automation, (string) $outcome->code, $stepId);

            return false;
        }
        if ($outcome->exit !== null) {
            $this->finish($run, RunStatus::Exited, $outcome->exit);

            return false;
        }

        return $this->moveTo($run, $next);
    }

    /** The step was taken before (a retry, a wake-up): go on from what it recorded. */
    private function resume(Run $run, Definition $definition, RunStep $done): bool
    {
        $stepId = $done->step_id;
        if ($done->status === 'waiting') {
            $until = is_string($done->outcome['until'] ?? null) ? CarbonImmutable::parse($done->outcome['until']) : CarbonImmutable::now();
            if ($until->isFuture()) {
                $this->sleep($run, $until);

                return false;
            }
            $done->update(['status' => 'done']);
        } elseif ($done->status === 'pending') {
            // the webhook's worker died at the endpoint: never called twice
            $done->update(['status' => 'failed', 'code' => 'outcome-unknown']);
        }
        if ($done->status === 'failed') {
            $automation = Automation::query()->find($run->automation_id);
            if ($automation !== null) {
                $this->fail($run, $automation, (string) $done->code, $stepId);
            }

            return false;
        }
        if (in_array($done->step_type, [StepType::Stop->value, StepType::Handoff->value], true)) {
            $this->finish($run, RunStatus::Exited, $done->step_type === StepType::Stop->value ? 'stop' : 'handoff');

            return false;
        }
        $next = array_key_exists('next', $done->outcome ?? []) ? ($done->outcome['next'] ?? null) : $definition->nextAfter($stepId);

        return $this->moveTo($run, is_string($next) ? $next : null);
    }

    /**
     * @param  array<string, mixed>  $step
     * @return array{run_id: string, step_row: string, url: string, payload: array<string, mixed>}|bool
     */
    private function prepareWebhook(Run $run, Automation $automation, AutomationVersion $version, array $step, RunFacts $facts): array|bool
    {
        $stepId = (string) $step['id'];
        if (app(SandboxWorkspaces::class)->is($run->workspace_id)) {
            $this->record($run, $stepId, StepType::Webhook, StepOutcome::skipped('sandbox'), null);

            return $this->moveTo($run, Definition::of($version->definition)->nextAfter($stepId));
        }
        $contact = $facts->contact();
        $order = $facts->order();
        $cart = $facts->cart();
        $payload = array_filter([
            'type' => 'automation.step',
            'automation' => ['id' => $automation->id, 'name' => $automation->name, 'version' => $version->version],
            'run_id' => $run->id,
            'step_id' => $stepId,
            'trigger' => $run->trigger_type,
            // the phone only when the publisher could, and still can, see phones (#85): an automation is no way round the mask
            'contact' => ['id' => $run->contact_id, 'name' => $contact['name'] ?? null]
                + ($version->publisher_pii && $this->publisherMay($run->workspace_id, $version->published_by, 'contacts.pii.view') ? ['phone' => $contact['phone'] ?? null] : []),
            'order' => $order === null ? null : ['id' => $order->id, 'number' => $order->number, 'status' => $order->status->value, 'total' => $order->total, 'currency' => $order->currency],
            'cart' => $cart,
            'keyword' => $run->context['keyword'] ?? null,
            'campaign_id' => $run->context['campaign_id'] ?? null,
            'sent_at' => now()->toIso8601String(),
        ], fn (mixed $v): bool => $v !== null);
        $row = (string) Str::uuid7();
        RunStep::query()->create(['id' => $row, 'run_id' => $run->id, 'automation_id' => $run->automation_id, 'step_id' => $stepId,
            'step_type' => StepType::Webhook->value, 'status' => 'pending', 'outcome' => ['url_host' => parse_url((string) $step['url'], PHP_URL_HOST)]]);
        $run->update(['steps_taken' => $run->steps_taken + 1]);

        return ['run_id' => $run->id, 'step_row' => $row, 'url' => (string) $step['url'], 'payload' => $payload];
    }

    /**
     * Only the status of the answer is used: at most `automations.webhook_max_response_bytes` of it are read (asked for
     * uncompressed; the transfer is cut past the cap, and an answer cut after a 2xx status still counts as delivered).
     *
     * @param  array{run_id: string, step_row: string, url: string, payload: array<string, mixed>}  $call
     */
    private function callWebhook(array $call): void
    {
        $code = null;
        $status = null;
        $cut = false;
        $max = max(1024, (int) config('automations.webhook_max_response_bytes', 65536));
        try {
            $http = Http::withHeaders(['User-Agent' => 'Trik-Automations/1.0 (+https://trik.chat)', 'Trik-Run-Id' => $call['run_id'], 'Accept-Encoding' => 'identity'])
                ->timeout((int) config('automations.webhook_timeout', 10))->connectTimeout(5)
                ->withOptions([
                    'decode_content' => false,
                    'on_headers' => function (ResponseInterface $r) use (&$status): void {
                        $status = $r->getStatusCode();
                    },
                    'progress' => function (int $total, int $downloaded) use (&$cut, $max): bool {
                        return $cut = $total > $max || $downloaded > $max; // true aborts the transfer
                    },
                ]);
            $response = $this->safe->send($http, 'POST', $call['url'], ['json' => $call['payload']]);
            $status = $response->status();
            $code = $response->successful() ? null : ($response->redirect() ? 'redirect-not-followed' : 'http-'.$status);
        } catch (UnsafeUrl $e) {
            $code = 'unsafe-url';
        } catch (HttpClientException $e) {
            // the transfer stopped after the status line (cut past the cap, or too slow) or never got one
            if ($e instanceof RequestException) {
                $status = $e->response->status();
            }
            $code = match (true) {
                $status !== null && $status >= 200 && $status < 300 => null,
                $status !== null => 'http-'.$status,
                $cut => 'response-too-large',
                default => 'timeout',
            };
        }
        DB::transaction(function () use ($call, $code, $status): void {
            $row = RunStep::query()->lockForUpdate()->find($call['step_row']);
            if ($row === null || $row->status !== 'pending') {
                return;
            }
            $row->update(['status' => $code === null ? 'done' : 'failed', 'code' => $code, 'outcome' => [...($row->outcome ?? []), 'http_status' => $status]]);
        });
    }

    /** Does the publisher hold this permission in the workspace now (null when they left, or nobody published)? */
    private function publisherMay(string $workspaceId, ?string $publisherId, string $permission): bool
    {
        $access = $publisherId === null ? null : $this->permissions->access($workspaceId, $publisherId);

        return $access !== null && $this->registry->allows($access->grants, $permission);
    }

    private function record(Run $run, string $stepId, StepType $type, StepOutcome $outcome, ?string $next): void
    {
        $data = $outcome->outcome;
        if ($type === StepType::Branch) {
            $data['next'] = $next;
        }
        RunStep::query()->create([
            'id' => (string) Str::uuid7(), 'run_id' => $run->id, 'automation_id' => $run->automation_id, 'step_id' => $stepId,
            'step_type' => $type->value, 'status' => $outcome->status, 'code' => $outcome->code, 'outcome' => $data === [] ? null : $data,
            'cost_micros' => $outcome->costMicros, 'message_id' => $outcome->messageId,
        ]);
        $run->steps_taken++;
    }

    private function moveTo(Run $run, ?string $next): bool
    {
        if ($next === null) {
            $this->finish($run, RunStatus::Completed);

            return false;
        }
        $run->fill(['current_step' => $next, 'status' => RunStatus::Running, 'next_at' => null])->save();

        return true;
    }

    private function sleep(Run $run, CarbonImmutable $until): void
    {
        $run->fill(['status' => RunStatus::Waiting, 'next_at' => $until])->save();
    }

    private function fail(Run $run, Automation $automation, string $code, string $stepId): void
    {
        $this->finish($run, RunStatus::Failed, null, ['code' => $code, 'detail' => "The step \"{$stepId}\" failed: {$code}."]);
        $automation->update(['last_error' => ['code' => $code, 'detail' => "The step \"{$stepId}\" failed.", 'at' => now()->toIso8601String(), 'run_id' => $run->id]]);
        Log::warning('automations.run_failed', ['run' => $run->id, 'automation' => $automation->id, 'step' => $stepId, 'code' => $code]);
    }

    /** @param array{code: string, detail: string}|null $error */
    private function finish(Run $run, RunStatus $status, ?string $exitReason = null, ?array $error = null): void
    {
        $run->fill(['status' => $status, 'exit_reason' => $exitReason, 'error' => $error, 'next_at' => null, 'finished_at' => now()])->save();
        // webhooks (#285): a run that ended (completed or exited) or failed, after commit
        $event = new IntegrationEvent($run->workspace_id, $status === RunStatus::Failed ? 'automation.run_failed' : 'automation.run_completed', ['run' => [
            'id' => $run->id, 'automation_id' => $run->automation_id, 'contact_id' => $run->contact_id, 'trigger' => $run->trigger_type,
            'status' => $status->value, 'exit_reason' => $exitReason, 'error' => $error['code'] ?? null,
        ]]);
        DB::afterCommit(fn () => app(EventPublisher::class)->publish($event));
    }
}
