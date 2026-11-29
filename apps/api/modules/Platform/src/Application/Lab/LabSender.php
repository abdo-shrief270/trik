<?php

declare(strict_types=1);

namespace Modules\Platform\Application\Lab;

use Modules\Platform\Domain\LabRunStatus;
use Modules\Platform\Domain\LabScenario;
use Modules\Platform\Infrastructure\Models\LabEnvironment;
use Modules\Platform\Infrastructure\Models\LabRun;
use Throwable;

/**
 * Creates and sends Lab runs: the one path for single runs (queued, RunLabScenario) and journeys (AdvanceLabCheck).
 * A run is stored without secrets; they are added by LabSigner only when sending.
 */
final class LabSender
{
    public function __construct(private readonly LabScenarios $scenarios, private readonly LabTransport $transport) {}

    /** @throws LabNotReady when the scenario needs something first */
    public function create(LabEnvironment $env, LabScenario $scenario, ?string $startedBy, ?string $checkId = null): LabRun
    {
        $delivery = $this->scenarios->build($scenario, $env);

        return LabRun::query()->create([
            'environment_id' => $env->id,
            'workspace_id' => $env->workspace_id,
            'check_id' => $checkId,
            'scenario' => $scenario,
            'status' => LabRunStatus::Queued,
            'started_by' => $startedBy,
            'request' => $delivery->toStored(),
            'refs' => [...$delivery->refs, 'signing' => $delivery->signing],
        ]);
    }

    public function send(LabRun $run): void
    {
        $env = LabEnvironment::query()->find($run->environment_id);
        if ($env === null || $run->status !== LabRunStatus::Queued || $run->request === null) {
            return;
        }

        $stored = $run->request;
        $delivery = new LabDelivery($stored['path'], $stored['headers'], $stored['body'], (string) ($run->refs['signing'] ?? ''), $run->refs);

        try {
            $signed = LabSigner::sign($delivery, $env);
            $response = $this->transport->send($stored['method'], $signed['path'], $signed['headers'], $delivery->body);
        } catch (Throwable $e) {
            $run->forceFill(['status' => LabRunStatus::Failed, 'error' => mb_substr($e->getMessage(), 0, 1000), 'finished_at' => now()])->save();

            return;
        }

        $ok = $response['status'] >= 200 && $response['status'] < 300;
        $run->forceFill([
            'response' => $response,
            'sent_at' => now(),
            'status' => $ok ? LabRunStatus::Sent : LabRunStatus::Failed,
            'error' => $ok ? null : "The intake answered HTTP {$response['status']}.",
            'finished_at' => $ok ? null : now(),
        ])->save();
    }
}
