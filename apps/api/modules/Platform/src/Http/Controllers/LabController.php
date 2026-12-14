<?php

declare(strict_types=1);

namespace Modules\Platform\Http\Controllers;

use App\Support\Cache\Durable;
use App\Support\Http\CursorPage;
use App\Support\Http\Problem;
use App\Support\Sharding\Catalog;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Modules\Platform\Application\Lab\AdvanceLabCheck;
use Modules\Platform\Application\Lab\DriveLabLoad;
use Modules\Platform\Application\Lab\LabEnvironments;
use Modules\Platform\Application\Lab\LabNotReady;
use Modules\Platform\Application\Lab\LabSender;
use Modules\Platform\Application\Lab\LabTracer;
use Modules\Platform\Application\Lab\RunLabScenario;
use Modules\Platform\Application\PlatformAudit;
use Modules\Platform\Application\StaffContext;
use Modules\Platform\Domain\LabJourney;
use Modules\Platform\Domain\LabScenario;
use Modules\Platform\Infrastructure\Models\LabCheck;
use Modules\Platform\Infrastructure\Models\LabEnvironment;
use Modules\Platform\Infrastructure\Models\LabLoad;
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

    public function run(Request $request, LabSender $sender): JsonResponse
    {
        $data = $request->validate([
            'environment_id' => ['required', 'uuid'],
            'scenario' => ['required', 'string', Rule::enum(LabScenario::class)],
        ]);
        $env = LabEnvironment::query()->where('id', $data['environment_id'])->first() ?? throw Problem::notFound('unknown-environment', 'Unknown lab environment.');
        $scenario = LabScenario::from($data['scenario']);

        try {
            $run = $sender->create($env, $scenario, $this->staff->userId());
        } catch (LabNotReady $e) {
            throw Problem::make(409, 'lab-not-ready', $e->getMessage());
        }
        $this->audit->record('lab.run', (string) $this->staff->email(), ['lab_run', $run->id], $env->workspace_id, data: ['scenario' => $scenario->value]);
        RunLabScenario::dispatch($run->id);

        return response()->json(['data' => self::present($run->refresh())], 202);
    }

    /** The journeys a check can run (#438). */
    public function journeys(): JsonResponse
    {
        return response()->json(['data' => array_map(fn (LabJourney $j): array => [
            'key' => $j->value,
            'label' => $j->label(),
            'steps' => array_map(fn (array $step): string => LabJourney::describe($step), $j->steps()),
        ], LabJourney::cases())]);
    }

    /** "Check the full system": every journey (or the ones asked for), in order, in one environment. */
    public function startCheck(Request $request): JsonResponse
    {
        $data = $request->validate([
            'environment_id' => ['required', 'uuid'],
            'journeys' => ['sometimes', 'array', 'min:1', 'max:'.count(LabJourney::cases())],
            'journeys.*' => ['string', 'distinct', Rule::enum(LabJourney::class)],
        ]);
        $env = LabEnvironment::query()->where('id', $data['environment_id'])->first() ?? throw Problem::notFound('unknown-environment', 'Unknown lab environment.');
        /** @var list<string> $journeys */
        $journeys = array_values($data['journeys'] ?? array_map(fn (LabJourney $j): string => $j->value, LabJourney::cases()));

        try {
            // its own transaction (a savepoint inside another): the unique index refuses a second running check
            $check = Catalog::transaction(fn (): LabCheck => LabCheck::query()->create([
                'environment_id' => $env->id, 'workspace_id' => $env->workspace_id, 'status' => LabCheck::QUEUED,
                'trigger' => 'manual', 'started_by' => $this->staff->userId(), 'journeys' => $journeys,
            ]));
        } catch (UniqueConstraintViolationException) {
            throw Problem::make(409, 'lab-busy', 'A check is already running in this environment.');
        }
        $this->audit->record('lab.check.started', (string) $this->staff->email(), ['lab_check', $check->id], $env->workspace_id, data: ['journeys' => $journeys]);
        AdvanceLabCheck::dispatch($check->id);

        return response()->json(['data' => self::presentCheck($check->refresh())], 202);
    }

    public function checks(Request $request): JsonResponse
    {
        $filters = $request->validate(['environment_id' => ['sometimes', 'uuid']]);
        $page = LabCheck::query()
            ->when($filters['environment_id'] ?? null, fn ($q, $v) => $q->where('environment_id', $v))
            ->orderByDesc('created_at')->orderByDesc('id')
            ->cursorPaginate(CursorPage::perPage($request), cursor: CursorPage::cursor($request, ['created_at' => 'datetime', 'id' => 'uuid']));

        return CursorPage::response($page, fn (LabCheck $c): array => self::presentCheck($c));
    }

    public function showCheck(string $check): JsonResponse
    {
        $c = LabCheck::query()->find($check) ?? throw Problem::notFound();

        return response()->json(['data' => [...self::presentCheck($c), 'journeys' => $c->results]]);
    }

    /** A load run (#439): synthetic deliveries at a set rate, measured. One at a time, platform-wide. */
    public function startLoad(Request $request): JsonResponse
    {
        $data = $request->validate([
            'environment_id' => ['required', 'uuid'],
            'rate' => ['required', 'integer', 'min:1', 'max:'.(int) config('trik.lab.load.max_rate', 500)],
            'seconds' => ['required', 'integer', 'min:5', 'max:'.(int) config('trik.lab.load.max_seconds', 300)],
            'mix' => ['sometimes', 'array:text,statuses,orders'],
            'mix.text' => ['required_with:mix', 'integer', 'min:0', 'max:100'],
            'mix.statuses' => ['required_with:mix', 'integer', 'min:0', 'max:100'],
            'mix.orders' => ['required_with:mix', 'integer', 'min:0', 'max:100'],
        ]);
        $mix = isset($data['mix']) ? array_map('intval', $data['mix']) : ['text' => 25, 'statuses' => 75, 'orders' => 0];
        if (array_sum($mix) !== 100) {
            throw Problem::invalid(['mix' => ['The mix must add up to 100.']]);
        }
        $env = LabEnvironment::query()->where('id', $data['environment_id'])->first() ?? throw Problem::notFound('unknown-environment', 'Unknown lab environment.');

        try {
            $load = Catalog::transaction(fn (): LabLoad => LabLoad::query()->create([
                'environment_id' => $env->id, 'workspace_id' => $env->workspace_id, 'status' => 'queued', 'started_by' => $this->staff->userId(),
                'params' => ['rate' => (int) $data['rate'], 'seconds' => (int) $data['seconds'], 'mix' => ['text' => $mix['text'], 'statuses' => $mix['statuses'], 'orders' => $mix['orders']]],
            ]));
        } catch (UniqueConstraintViolationException) {
            throw Problem::make(409, 'lab-busy', 'A load run is already running.');
        }
        $this->audit->record('lab.load.started', (string) $this->staff->email(), ['lab_load', $load->id], $env->workspace_id, data: $load->params);
        DriveLabLoad::dispatch($load->id);

        return response()->json(['data' => self::presentLoad($load->refresh())], 202);
    }

    public function loads(Request $request): JsonResponse
    {
        $page = LabLoad::query()->orderByDesc('created_at')->orderByDesc('id')
            ->cursorPaginate(CursorPage::perPage($request), cursor: CursorPage::cursor($request, ['created_at' => 'datetime', 'id' => 'uuid']));

        return CursorPage::response($page, fn (LabLoad $l): array => self::presentLoad($l));
    }

    public function showLoad(string $load): JsonResponse
    {
        $l = LabLoad::query()->find($load) ?? throw Problem::notFound();

        return response()->json(['data' => [...self::presentLoad($l), 'series' => $l->series]]);
    }

    /** Stops sending within a second; the run then measures the drain of what was sent. */
    public function stopLoad(string $load): JsonResponse
    {
        $l = LabLoad::query()->find($load) ?? throw Problem::notFound();
        if (in_array($l->status, ['queued', 'sending'], true)) {
            Durable::store()->put(DriveLabLoad::stopKey($l->id), true, now()->addMinutes(30));
            $this->audit->record('lab.load.stopped', (string) $this->staff->email(), ['lab_load', $l->id], $l->workspace_id);
        }

        return response()->json(['data' => self::presentLoad($l)], 202);
    }

    /** @return array<string, mixed> */
    private static function presentLoad(LabLoad $l): array
    {
        return [
            'id' => $l->id,
            'environment_id' => $l->environment_id,
            'status' => $l->status,
            'params' => $l->params,
            'summary' => $l->summary,
            'stop_reason' => $l->stop_reason,
            'seconds_sent' => (int) ($l->state['second'] ?? 0),
            'created_at' => $l->created_at->toIso8601String(),
            'started_at' => $l->started_at?->toIso8601String(),
            'finished_at' => $l->finished_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    private static function presentCheck(LabCheck $c): array
    {
        $results = collect($c->results);

        return [
            'id' => $c->id,
            'environment_id' => $c->environment_id,
            'status' => $c->status,
            'trigger' => $c->trigger,
            'journey_count' => count($c->journeys),
            'passed' => $results->where('status', 'passed')->count(),
            'failed' => $results->where('status', 'failed')->count(),
            'created_at' => $c->created_at->toIso8601String(),
            'started_at' => $c->started_at?->toIso8601String(),
            'finished_at' => $c->finished_at?->toIso8601String(),
            'duration_ms' => $c->started_at !== null && $c->finished_at !== null ? (int) $c->started_at->diffInMilliseconds($c->finished_at) : null,
        ];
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
