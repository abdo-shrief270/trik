<?php

declare(strict_types=1);

namespace Modules\Platform\Application\Lab;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Modules\Platform\Domain\LabRunStatus;
use Modules\Platform\Infrastructure\Models\LabEnvironment;
use Modules\Platform\Infrastructure\Models\LabRun;
use Throwable;

/**
 * Sends one run's delivery to the intake, from a worker (never inside the admin request), and records the answer.
 * Only the run id is queued: the secrets are read from the environment here.
 */
final class RunLabScenario implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public function __construct(public readonly string $runId) {}

    public function handle(LabTransport $transport): void
    {
        $run = LabRun::query()->find($this->runId);
        $env = $run === null ? null : LabEnvironment::query()->find($run->environment_id);
        if ($run === null || $env === null || $run->status !== LabRunStatus::Queued || $run->request === null) {
            return;
        }

        $stored = $run->request;
        $delivery = new LabDelivery($stored['path'], $stored['headers'], $stored['body'], (string) ($run->refs['signing'] ?? ''), $run->refs);

        try {
            $signed = LabSigner::sign($delivery, $env);
            $response = $transport->send($stored['method'], $signed['path'], $signed['headers'], $delivery->body);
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
