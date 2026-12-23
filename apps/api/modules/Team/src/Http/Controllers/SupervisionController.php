<?php

declare(strict_types=1);

namespace Modules\Team\Http\Controllers;

use App\Support\Http\Problem;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Modules\Team\Application\Activity;
use Modules\Team\Application\Coaching;
use Modules\Team\Application\Quality;
use Modules\Team\Application\Supervision;
use Modules\Team\Application\Targets;
use Modules\Team\Application\TeamPeople;
use Modules\Workspaces\Application\WorkspaceLocale;

/**
 * Supervision (WP27, the `supervision` feature): the live view, take-over and reassign, coaching notes (#277), quality
 * scorecards (#278), targets and commission (#279) and activity (#280). `/team/me/*` are each agent's own.
 */
final class SupervisionController
{
    public function live(Supervision $supervision): JsonResponse
    {
        return response()->json(['data' => $supervision->live()]);
    }

    public function takeOver(Request $request, string $conversation, Supervision $supervision): JsonResponse
    {
        return response()->json(['data' => $supervision->takeOver($conversation, self::userId($request))]);
    }

    public function reassign(Request $request, string $conversation, Supervision $supervision): JsonResponse
    {
        $data = $request->validate(['assignee_id' => ['present', 'nullable', 'uuid'], 'expected_user_id' => ['sometimes', 'nullable', 'uuid']]);

        return response()->json(['data' => $supervision->reassign($conversation, $data['assignee_id'], self::userId($request),
            array_key_exists('expected_user_id', $data) ? $data['expected_user_id'] : false)]);
    }

    public function notes(Request $request, string $user, Coaching $coaching, TeamPeople $people): JsonResponse
    {
        if (! $people->isAgent($user)) {
            throw Problem::notFound();
        }

        return $this->notePage($request, $user, $coaching);
    }

    public function myNotes(Request $request, Coaching $coaching): JsonResponse
    {
        return $this->notePage($request, self::userId($request), $coaching);
    }

    public function addNote(Request $request, string $user, Coaching $coaching): JsonResponse
    {
        $data = $request->validate(['body' => ['required', 'string', 'min:1', 'max:4000'], 'conversation_id' => ['sometimes', 'nullable', 'uuid']]);
        if (! Str::isUuid($user)) {
            throw Problem::notFound();
        }

        return response()->json(['data' => $coaching->add($user, $data['body'], $data['conversation_id'] ?? null, self::userId($request))], 201);
    }

    public function deleteNote(Request $request, string $note, Coaching $coaching): Response
    {
        $coaching->delete($note, self::userId($request));

        return response()->noContent();
    }

    public function checklists(Request $request, Quality $quality): JsonResponse
    {
        return response()->json(['data' => $quality->checklists($request->boolean('archived'))]);
    }

    public function storeChecklist(Request $request, Quality $quality): JsonResponse
    {
        $data = $request->validate(self::checklistRules());

        return response()->json(['data' => $quality->saveChecklist(null, $data['name'], array_values($data['items']), null, self::userId($request))], 201);
    }

    public function updateChecklist(Request $request, string $checklist, Quality $quality): JsonResponse
    {
        $data = $request->validate([...self::checklistRules(), 'archived' => ['sometimes', 'boolean']]);

        return response()->json(['data' => $quality->saveChecklist($checklist, $data['name'], array_values($data['items']), $data['archived'] ?? null, self::userId($request))]);
    }

    public function storeReview(Request $request, Quality $quality): JsonResponse
    {
        $data = $request->validate([
            'checklist_id' => ['required', 'uuid'],
            'agent_id' => ['required', 'uuid'],
            'conversation_id' => ['sometimes', 'nullable', 'uuid'],
            'answers' => ['required', 'array', 'max:'.Quality::MAX_ITEMS],
            'answers.*' => ['present', 'nullable', 'boolean'],
            'comment' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ]);
        /** @var array<string, bool|null> $answers */
        $answers = array_map(fn (mixed $v): ?bool => $v === null ? null : (bool) $v, $data['answers']);

        return response()->json(['data' => $quality->review($data['checklist_id'], $data['agent_id'], $data['conversation_id'] ?? null, $answers, $data['comment'] ?? null, self::userId($request))], 201);
    }

    public function reviews(Request $request, Quality $quality): JsonResponse
    {
        $data = $request->validate(['agent_id' => ['sometimes', 'uuid'], 'before' => ['sometimes', 'uuid'], 'per_page' => ['sometimes', 'integer', 'min:1', 'max:100']]);

        return $this->reviewPage($quality, $data['agent_id'] ?? null, $data);
    }

    public function myReviews(Request $request, Quality $quality): JsonResponse
    {
        $data = $request->validate(['before' => ['sometimes', 'uuid'], 'per_page' => ['sometimes', 'integer', 'min:1', 'max:100']]);

        return $this->reviewPage($quality, self::userId($request), $data);
    }

    /** Average scores per agent per week or month between two days (default: the last 12 weeks). */
    public function scores(Request $request, Quality $quality, WorkspaceLocale $locale): JsonResponse
    {
        $data = $request->validate([
            'from' => ['sometimes', 'date_format:Y-m-d'], 'to' => ['sometimes', 'date_format:Y-m-d', 'after_or_equal:from'],
            'interval' => ['sometimes', Rule::in(['week', 'month'])], 'agent_id' => ['sometimes', 'uuid'],
        ]);
        $tz = $locale->timezone(app(TenantContext::class)->require());
        $to = (isset($data['to']) ? CarbonImmutable::parse($data['to'], $tz) : CarbonImmutable::now($tz))->addDay()->startOfDay();
        $from = isset($data['from']) ? CarbonImmutable::parse($data['from'], $tz) : $to->subWeeks(12)->startOfDay();
        if ($from->diffInDays($to) > 366) {
            throw Problem::invalid(['from' => ['At most a year.']]);
        }

        return response()->json(['data' => $quality->scores($from->utc(), $to->utc(), $data['interval'] ?? 'week', $tz, $data['agent_id'] ?? null)]);
    }

    public function targets(Request $request, Targets $targets, WorkspaceLocale $locale): JsonResponse
    {
        $month = Targets::month($request->query('month') === null ? null : (string) $request->query('month'), $locale->timezone(app(TenantContext::class)->require()));
        // everyone's targets and commission: owners, admins and supervisors (`team.commission.view_all`); anyone else
        // with `team.targets.view` (read-only, a custom role) sees only their own row (owner decision 2026-12-18)
        $all = $request->user()?->can(Targets::VIEW_ALL) === true;

        return response()->json(['data' => $all ? $targets->report($month) : $targets->report($month, self::userId($request)), 'meta' => ['scope' => $all ? 'all' : 'own']]);
    }

    public function myTargets(Request $request, Targets $targets, WorkspaceLocale $locale): JsonResponse
    {
        $month = Targets::month($request->query('month') === null ? null : (string) $request->query('month'), $locale->timezone(app(TenantContext::class)->require()));

        return response()->json(['data' => $targets->report($month, self::userId($request))[0]]);
    }

    public function setTarget(Request $request, string $user, string $month, Targets $targets): JsonResponse
    {
        $data = $request->validate([
            'confirmed_orders' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:1000000'],
            'delivered_orders' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:1000000'],
            'delivered_value' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:100000000000'],
            'commission_per_delivered' => ['sometimes', 'integer', 'min:0', 'max:100000000'],
            'commission_rate_bp' => ['sometimes', 'integer', 'min:0', 'max:10000'],
        ]);
        Targets::month($month, 'UTC');

        $actor = self::userId($request);
        /** @var array{confirmed_orders?: int|null, delivered_orders?: int|null, delivered_value?: int|null, commission_per_delivered?: int, commission_rate_bp?: int} $data */
        $row = $targets->set($user, $month, $data, $actor);
        // setting a target is not seeing results: without `team.commission.view_all` (a custom role with
        // team.targets.manage) another agent's results, progress and commission amount are not in the answer
        $all = $request->user()?->can(Targets::VIEW_ALL) === true || $user === $actor;

        return response()->json(['data' => $all ? $row : Targets::withoutResults($row)]);
    }

    public function activity(Request $request, Activity $activity, WorkspaceLocale $locale): JsonResponse
    {
        $data = $request->validate(['user_id' => ['sometimes', 'uuid'], ...self::dayRules()]);
        [$from, $to] = self::days($data, $locale);

        return response()->json(['data' => $activity->days($from, $to, $data['user_id'] ?? null)]);
    }

    public function myActivity(Request $request, Activity $activity, WorkspaceLocale $locale): JsonResponse
    {
        [$from, $to] = self::days($request->validate(self::dayRules()), $locale);

        return response()->json(['data' => $activity->days($from, $to, self::userId($request))]);
    }

    private function notePage(Request $request, string $agentId, Coaching $coaching): JsonResponse
    {
        $data = $request->validate(['before' => ['sometimes', 'uuid'], 'per_page' => ['sometimes', 'integer', 'min:1', 'max:100']]);
        $limit = (int) ($data['per_page'] ?? 25);
        $rows = $coaching->notes($agentId, $data['before'] ?? null, $limit + 1);

        return self::page($rows, $limit);
    }

    /** @param array<string, mixed> $data */
    private function reviewPage(Quality $quality, ?string $agentId, array $data): JsonResponse
    {
        $limit = (int) ($data['per_page'] ?? 25);
        $before = isset($data['before']) ? (string) $data['before'] : null;

        return self::page($quality->reviews($agentId, $before, $limit + 1), $limit);
    }

    /** @param list<array<string, mixed>> $rows */
    private static function page(array $rows, int $limit): JsonResponse
    {
        $more = count($rows) > $limit;
        $rows = array_slice($rows, 0, $limit);

        return response()->json(['data' => $rows, 'meta' => ['next_before' => $more ? $rows[count($rows) - 1]['id'] : null]]);
    }

    /** @return array<string, list<mixed>> */
    private static function checklistRules(): array
    {
        return [
            'name' => ['required', 'string', 'min:1', 'max:80'],
            'items' => ['required', 'array', 'min:1', 'max:'.Quality::MAX_ITEMS],
            'items.*' => ['array:key,label,weight'],
            'items.*.key' => ['required', 'string', 'regex:/^[a-z][a-z0-9_]{0,39}$/'],
            'items.*.label' => ['required', 'string', 'min:1', 'max:200'],
            'items.*.weight' => ['sometimes', 'integer', 'min:1', 'max:10'],
        ];
    }

    /** @return array<string, list<mixed>> */
    private static function dayRules(): array
    {
        return ['from' => ['sometimes', 'date_format:Y-m-d'], 'to' => ['sometimes', 'date_format:Y-m-d', 'after_or_equal:from']];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{0: string, 1: string}
     */
    private static function days(array $data, WorkspaceLocale $locale): array
    {
        $today = CarbonImmutable::now($locale->timezone(app(TenantContext::class)->require()));
        $to = isset($data['to']) ? CarbonImmutable::parse((string) $data['to']) : $today;
        $from = isset($data['from']) ? CarbonImmutable::parse((string) $data['from']) : $to->subDays(13);
        if ($from->diffInDays($to) > 92) {
            throw Problem::invalid(['from' => ['At most 92 days.']]);
        }

        return [$from->toDateString(), $to->toDateString()];
    }

    private static function userId(Request $request): string
    {
        $id = $request->user()?->getAuthIdentifier();

        return is_string($id) ? $id : throw Problem::make(401, 'unauthenticated');
    }
}
