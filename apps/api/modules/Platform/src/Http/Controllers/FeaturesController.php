<?php

declare(strict_types=1);

namespace Modules\Platform\Http\Controllers;

use App\Support\Features\Dependencies;
use App\Support\Features\Features;
use App\Support\Features\Rule;
use App\Support\Http\Problem;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule as ValidationRule;
use Modules\Platform\Application\Features\FeatureBoard;
use Modules\Platform\Application\Features\FeatureRules;
use Modules\Platform\Application\Features\FeatureVersions;
use Modules\Platform\Application\WorkspaceDirectory;

/**
 * Feature flags v2 in Trik HQ (FLAGS.md): the list, one feature, previews, changes, picked customers, pause, roll
 * back, emergency off, the release calendar and the plan matrix. Every change needs a reason and is audited, and may send
 * the version it was made on (`expected_version`, FeatureVersions).
 */
final class FeaturesController
{
    public function index(FeatureBoard $board): JsonResponse
    {
        return response()->json(['data' => $board->list()]);
    }

    public function show(string $feature, FeatureBoard $board): JsonResponse
    {
        return response()->json(['data' => $board->show($this->known($feature))]);
    }

    public function preview(Request $request, string $feature, FeatureRules $rules): JsonResponse
    {
        $input = $this->changeInput($request, false);

        return response()->json(['data' => self::result($rules->preview($this->known($feature), $input))]);
    }

    public function update(Request $request, string $feature, FeatureRules $rules, FeatureBoard $board, FeatureVersions $versions): JsonResponse
    {
        $input = $this->changeInput($request, true);
        $feature = $this->known($feature);
        $reason = (string) $input['reason'];
        $expected = isset($input['expected_version']) ? (string) $input['expected_version'] : null;
        unset($input['reason'], $input['expected_version']);
        // the features it needs may be widened in the same change: no other change to them meanwhile
        $locked = [$feature => $expected, ...array_fill_keys(Dependencies::allNeeds($feature), null)];
        $result = $versions->guard($locked, fn (): array => $rules->change($feature, $input, $reason));

        return response()->json(['data' => [...$board->show($feature), 'result' => self::result($result)]]);
    }

    public function pick(Request $request, string $feature, string $workspace, FeatureRules $rules, WorkspaceDirectory $directory, FeatureBoard $board, FeatureVersions $versions): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:500']]);
        $feature = $this->known($feature);
        $this->requireWorkspace($workspace, $directory);
        $versions->guard([$feature => null], fn () => $rules->pick($feature, $workspace, (string) $data['reason']));

        return response()->json(['data' => $board->show($feature)]);
    }

    public function unpick(Request $request, string $feature, string $workspace, FeatureRules $rules, WorkspaceDirectory $directory, FeatureBoard $board, FeatureVersions $versions): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:500']]);
        $feature = $this->known($feature);
        $this->requireWorkspace($workspace, $directory);
        $versions->guard([$feature => null], fn () => $rules->unpick($feature, $workspace, (string) $data['reason']));

        return response()->json(['data' => $board->show($feature)]);
    }

    public function action(Request $request, string $feature, string $action, FeatureRules $rules, FeatureBoard $board, FeatureVersions $versions): JsonResponse
    {
        $data = $request->validate([
            'reason' => ['required', 'string', 'min:3', 'max:500'],
            'percent' => [$action === 'rollback' ? 'required' : 'prohibited', 'integer', 'min:0', 'max:99'],
            'expected_version' => [$action === 'emergency-off' ? 'prohibited' : 'sometimes', 'string', 'max:64'], // stopping never waits for a reload
        ]);
        $feature = $this->known($feature);
        $reason = (string) $data['reason'];
        if ($action === 'emergency-off') {
            $rules->emergencyOff($feature, $reason);

            return response()->json(['data' => $board->show($feature)]);
        }
        $versions->guard([$feature => $data['expected_version'] ?? null], fn () => match ($action) {
            'pause' => $rules->pause($feature, $reason),
            'resume' => $rules->resume($feature, $reason),
            'rollback' => $rules->rollback($feature, (int) $data['percent'], $reason),
            'emergency-lift' => $rules->emergencyLift($feature, $reason),
            default => throw Problem::notFound(),
        });

        return response()->json(['data' => $board->show($feature)]);
    }

    public function reschedule(Request $request, string $feature, string $change, FeatureRules $rules, FeatureBoard $board, FeatureVersions $versions): JsonResponse
    {
        $data = $request->validate([
            'at' => ['required', 'date', 'after_or_equal:now'],
            'expected_version' => ['sometimes', 'string', 'max:64'],
            'reason' => ['required', 'string', 'min:3', 'max:500'],
        ]);
        $feature = $this->known($feature);
        $versions->guard([$feature => $data['expected_version'] ?? null], fn () => $rules->reschedule($feature, $change, CarbonImmutable::parse((string) $data['at']), (string) $data['reason']));

        return response()->json(['data' => $board->show($feature)]);
    }

    public function cancel(Request $request, string $feature, string $change, FeatureRules $rules, FeatureBoard $board, FeatureVersions $versions): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:500'], 'expected_version' => ['sometimes', 'string', 'max:64']]);
        $feature = $this->known($feature);
        $versions->guard([$feature => $data['expected_version'] ?? null], fn () => $rules->cancel($feature, $change, (string) $data['reason']));

        return response()->json(['data' => $board->show($feature)]);
    }

    public function releases(Request $request, FeatureBoard $board): JsonResponse
    {
        $data = $request->validate([
            'from' => ['sometimes', 'date'],
            'to' => ['sometimes', 'date', 'after:from'],
        ]);
        $from = isset($data['from']) ? CarbonImmutable::parse((string) $data['from']) : CarbonImmutable::now()->subDays(14)->startOfDay();
        $to = isset($data['to']) ? CarbonImmutable::parse((string) $data['to']) : $from->addDays(56);
        if ($from->diffInDays($to) > 120) {
            throw Problem::unprocessable('range-too-long', 'Ask for at most 120 days at a time.');
        }

        return response()->json(['data' => $board->releases($from, $to)]);
    }

    public function pauseReleases(Request $request, FeatureRules $rules, FeatureBoard $board): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:500']]);
        $rules->pauseReleases((string) $data['reason']);

        return response()->json(['data' => $board->releases(CarbonImmutable::now()->subDays(14)->startOfDay(), CarbonImmutable::now()->addDays(42))]);
    }

    public function resumeReleases(Request $request, FeatureRules $rules, FeatureBoard $board): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:500']]);
        $rules->resumeReleases((string) $data['reason']);

        return response()->json(['data' => $board->releases(CarbonImmutable::now()->subDays(14)->startOfDay(), CarbonImmutable::now()->addDays(42))]);
    }

    public function plans(FeatureBoard $board): JsonResponse
    {
        return response()->json(['data' => $board->plans()]);
    }

    public function previewPlans(Request $request, FeatureRules $rules): JsonResponse
    {
        $data = $this->plansInput($request, false);

        return response()->json(['data' => self::result($rules->changePlans($data['changes'], $data['keep'] ?? 'lock', 'preview', true))]);
    }

    public function updatePlans(Request $request, FeatureRules $rules, FeatureBoard $board, FeatureVersions $versions): JsonResponse
    {
        $data = $this->plansInput($request, true);
        $expected = [];
        foreach ($data['changes'] as $change) {
            $expected[$change['feature']] = $data['expected_versions'][$change['feature']] ?? null;
        }
        $result = $versions->guard($expected, fn (): array => $rules->changePlans($data['changes'], $data['keep'] ?? null, (string) ($data['reason'] ?? '')));

        return response()->json(['data' => [...$board->plans(), 'result' => self::result($result)]]);
    }

    /**
     * What a change does, for the answer: `changes` is a map by feature, {} when it touches nobody, never [].
     *
     * @param  array{changes: array<string, array{turns_on: int, turns_off: int}>, ...}  $result
     * @return array<string, mixed>
     */
    private static function result(array $result): array
    {
        return [...$result, 'changes' => (object) $result['changes']];
    }

    /** @return array{changes: list<array{feature: string, plan: string, included: bool}>, keep?: string|null, reason?: string, expected_versions?: array<string, string>} */
    private function plansInput(Request $request, bool $save): array
    {
        $data = $request->validate([
            'changes' => ['required', 'array', 'min:1', 'max:200'],
            'changes.*.feature' => ['required', 'string', ValidationRule::in(Features::known())],
            'changes.*.plan' => ['required', 'string', 'max:32'],
            'changes.*.included' => ['required', 'boolean'],
            'keep' => ['sometimes', 'nullable', 'string', 'in:renewal,forever,lock'],
            'expected_versions' => [$save ? 'sometimes' : 'prohibited', 'array', 'max:200'], // feature => the version seen
            'expected_versions.*' => ['string', 'max:64'],
            'reason' => [$save ? 'required' : 'prohibited', 'string', 'min:3', 'max:500'],
        ]);
        $changes = array_map(static fn (array $c): array => ['feature' => (string) $c['feature'], 'plan' => (string) $c['plan'], 'included' => (bool) $c['included']], array_values($data['changes']));

        return ['changes' => $changes, 'keep' => isset($data['keep']) ? (string) $data['keep'] : null, ...($save ? ['reason' => (string) $data['reason'], 'expected_versions' => array_map('strval', $data['expected_versions'] ?? [])] : [])];
    }

    /** @return array<string, mixed> */
    private function changeInput(Request $request, bool $save): array
    {
        $data = $request->validate([
            'state' => ['sometimes', 'nullable', 'string', ValidationRule::in(Rule::STATES)],
            'plans' => ['sometimes', 'nullable', 'array', 'max:20'],
            'plans.*' => ['string', 'max:32'],
            'percent' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:100'],
            'at' => ['sometimes', 'nullable', 'date'],
            'steps' => ['sometimes', 'nullable', 'array', 'min:1', 'max:10', 'prohibits:percent,at'],
            'steps.*.percent' => ['required', 'integer', 'min:1', 'max:100'],
            'steps.*.at' => ['sometimes', 'nullable', 'date'],
            'stage' => ['sometimes', 'nullable', 'string', ValidationRule::in(Rule::STAGES)],
            'seller_view' => ['sometimes', 'string', ValidationRule::in(Rule::SELLER_VIEWS)],
            'expected_at' => ['sometimes', 'nullable', 'date'],
            'with_needs' => ['sometimes', 'boolean'],
            'expected_version' => ['sometimes', 'string', 'max:64'], // a preview ignores it
            'reason' => [$save ? 'required' : 'sometimes', 'string', 'min:3', 'max:500'],
        ]);
        if (isset($data['steps'])) {
            $data['steps'] = array_map(static fn (array $s): array => ['percent' => (int) $s['percent'], 'at' => isset($s['at']) ? (string) $s['at'] : null], array_values($data['steps']));
        }
        if (isset($data['plans'])) {
            $data['plans'] = array_values(array_map('strval', $data['plans']));
        }
        if (isset($data['with_needs'])) {
            $data['with_needs'] = (bool) $data['with_needs'];
        }

        return $data;
    }

    private function known(string $feature): string
    {
        if (! in_array($feature, Features::known(), true)) {
            throw Problem::notFound('unknown-feature', 'Unknown feature.');
        }

        return $feature;
    }

    private function requireWorkspace(string $workspace, WorkspaceDirectory $directory): void
    {
        if (! Str::isUuid($workspace) || ! $directory->exists($workspace)) {
            throw Problem::notFound();
        }
    }
}
