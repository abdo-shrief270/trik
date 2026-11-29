<?php

declare(strict_types=1);

namespace Modules\Platform\Http\Controllers;

use App\Support\Http\CursorPage;
use App\Support\Http\Problem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Modules\Platform\Application\Lab\LabEnvironments;
use Modules\Platform\Application\Lab\LabNotReady;
use Modules\Platform\Application\Lab\LabScenarios;
use Modules\Platform\Application\Lab\LabTracer;
use Modules\Platform\Application\Lab\RunLabScenario;
use Modules\Platform\Application\PlatformAudit;
use Modules\Platform\Application\StaffContext;
use Modules\Platform\Domain\LabRunStatus;
use Modules\Platform\Domain\LabScenario;
use Modules\Platform\Infrastructure\Models\LabEnvironment;
use Modules\Platform\Infrastructure\Models\LabRun;

/** The System Lab (ADR 0014): lab environments, synthetic deliveries and their traces. */
final class LabController
{
    public function __construct(private readonly StaffContext $staff, private readonly PlatformAudit $audit) {}

    public function scenarios(): JsonResponse
    {
        return response()->json(['data' => array_map(fn (LabScenario $s): array => self::scenario($s), LabScenario::cases())]);
    }

    public function environments(): JsonResponse
    {
        return response()->json(['data' => LabEnvironment::query()->orderByDesc('created_at')->limit(50)->get()
            ->map(fn (LabEnvironment $e): array => LabEnvironments::present($e))->all()]);
    }

    public function createEnvironment(Request $request, LabEnvironments $environments): JsonResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'min:2', 'max:80']]);
        $env = $environments->create($data['name'], (string) $this->staff->userId());
        $this->audit->record('lab.environment.created', (string) $this->staff->email(), ['lab_environment', $env->id], $env->workspace_id, data: ['name' => $env->name]);

        return response()->json(['data' => LabEnvironments::present($env)], 201);
    }

    public function deleteEnvironment(string $environment, LabEnvironments $environments): JsonResponse
    {
        $env = LabEnvironment::query()->find($environment) ?? throw Problem::notFound();
        $this->audit->record('lab.environment.deleted', (string) $this->staff->email(), ['lab_environment', $env->id], $env->workspace_id, data: ['name' => $env->name]);
        $environments->delete($env);

        return response()->json(null, 204);
    }

    public function run(Request $request, LabScenarios $scenarios): JsonResponse
    {
        $data = $request->validate([
            'environment_id' => ['required', 'uuid'],
            'scenario' => ['required', 'string', Rule::enum(LabScenario::class)],
        ]);
        $env = LabEnvironment::query()->where('id', $data['environment_id'])->first() ?? throw Problem::notFound('unknown-environment', 'Unknown lab environment.');
        $scenario = LabScenario::from($data['scenario']);

        try {
            $delivery = $scenarios->build($scenario, $env);
        } catch (LabNotReady $e) {
            throw Problem::make(409, 'lab-not-ready', $e->getMessage());
        }

        $run = LabRun::query()->create([
            'environment_id' => $env->id,
            'workspace_id' => $env->workspace_id,
            'scenario' => $scenario,
            'status' => LabRunStatus::Queued,
            'started_by' => $this->staff->userId(),
            'request' => $delivery->toStored(),
            'refs' => [...$delivery->refs, 'signing' => $delivery->signing],
        ]);
        $this->audit->record('lab.run', (string) $this->staff->email(), ['lab_run', $run->id], $env->workspace_id, data: ['scenario' => $scenario->value]);
        RunLabScenario::dispatch($run->id);

        return response()->json(['data' => self::present($run->refresh())], 202);
    }

    public function runs(Request $request): JsonResponse
    {
        $filters = $request->validate(['environment_id' => ['sometimes', 'uuid']]);
        $page = LabRun::query()
            ->when($filters['environment_id'] ?? null, fn ($q, $v) => $q->where('environment_id', $v))
            ->orderByDesc('created_at')->orderByDesc('id')
            ->cursorPaginate(CursorPage::perPage($request), cursor: CursorPage::cursor($request, ['created_at' => 'datetime', 'id' => 'uuid']));

        return CursorPage::response($page, fn (LabRun $r): array => self::present($r));
    }

    public function showRun(string $run, LabTracer $tracer): JsonResponse
    {
        $r = LabRun::query()->find($run) ?? throw Problem::notFound();
        $steps = $tracer->trace($r);

        return response()->json(['data' => [...self::present($r), 'steps' => $steps, 'request' => self::request($r), 'response' => $r->response]]);
    }

    /** @return array<string, mixed> */
    private static function present(LabRun $r): array
    {
        return [
            'id' => $r->id,
            'environment_id' => $r->environment_id,
            'scenario' => self::scenario($r->scenario),
            'status' => $r->status->value,
            'error' => $r->error,
            'http_status' => $r->response['status'] ?? null,
            'latency_ms' => $r->response['ms'] ?? null,
            'created_at' => $r->created_at->toIso8601String(),
            'sent_at' => $r->sent_at?->toIso8601String(),
            'finished_at' => $r->finished_at?->toIso8601String(),
        ];
    }

    /**
     * What was sent, as stored: secrets were never in it (they're added at send time).
     *
     * @return array<string, mixed>|null
     */
    private static function request(LabRun $r): ?array
    {
        if ($r->request === null) {
            return null;
        }
        $body = json_decode($r->request['body'], true);

        return [...$r->request, 'body' => $body ?? $r->request['body']];
    }

    /** @return array{key: string, label: string, source: string, needs: string|null} */
    private static function scenario(LabScenario $s): array
    {
        return [
            'key' => $s->value,
            'label' => $s->label(),
            'source' => $s->source(),
            'needs' => match (true) {
                $s->needsOutbound() => 'a message sent from the lab number',
                in_array($s, [LabScenario::ShopifyOrderUpdated, LabScenario::ShopifyOrderCancelled], true) => 'a Shopify order sent first',
                $s === LabScenario::EasyOrdersStatusUpdate => 'an EasyOrders order sent first',
                default => null,
            },
        ];
    }
}
