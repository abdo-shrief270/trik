<?php

declare(strict_types=1);

namespace Modules\Team\Http\Controllers;

use App\Support\Http\Problem;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use InvalidArgumentException;
use Modules\Team\Application\Activity;
use Modules\Team\Application\AgentPresence;
use Modules\Team\Application\AgentRoster;
use Modules\Team\Domain\AgentStatus;
use Modules\Team\Domain\WeeklyHours;
use Modules\Workspaces\Application\AuditLog;

/** Agents' status, capacity and shifts (#86): the team panel, one's own status and heartbeat, an admin's changes. */
final class AgentController
{
    public function index(AgentRoster $roster): JsonResponse
    {
        return response()->json(['data' => $roster->all()]);
    }

    /** One's own status, load, capacity and shift: any member (also those who don't answer conversations). */
    public function me(Request $request, AgentRoster $roster): JsonResponse
    {
        return response()->json(['data' => $roster->one($this->actor($request)) ?? throw Problem::notFound()]);
    }

    public function status(Request $request, AgentPresence $presence, AgentRoster $roster): JsonResponse
    {
        $data = $request->validate(['status' => ['required', Rule::enum(AgentStatus::class)]]);
        $presence->setStatus($this->actor($request), AgentStatus::from($data['status']));

        return response()->json(['data' => $roster->one($this->actor($request))]);
    }

    public function heartbeat(Request $request, AgentPresence $presence, Activity $activity): JsonResponse
    {
        $agent = $presence->heartbeat($this->actor($request));
        $activity->touch($this->actor($request)); // active time (#280), only where supervision is on

        return response()->json(['data' => ['status' => $agent->status->value, 'status_source' => $agent->status_source]]);
    }

    /** Capacity, shift, or the status of someone else (an owner or admin). */
    public function update(Request $request, string $user, AgentPresence $presence, AgentRoster $roster, TenantContext $tenant, AuditLog $audit): JsonResponse
    {
        $data = $request->validate([
            'status' => ['sometimes', Rule::enum(AgentStatus::class)],
            'capacity' => ['sometimes', 'nullable', 'integer', 'between:1,1000'],
            'shift' => ['sometimes', 'nullable', 'array'],
        ]);
        if ($roster->one($user) === null) {
            throw Problem::notFound('not-found', 'No such member in this workspace.');
        }
        if (array_key_exists('shift', $data) && $data['shift'] !== null) {
            try {
                $data['shift'] = WeeklyHours::fromArray($data['shift'])->toArray();
            } catch (InvalidArgumentException $e) {
                throw Problem::invalid(['shift' => [$e->getMessage()]]);
            }
        }

        $config = array_intersect_key($data, array_flip(['capacity', 'shift']));
        if ($config !== []) {
            $presence->configure($user, $config);
        }
        if (isset($data['status'])) {
            $presence->setStatus($user, AgentStatus::from($data['status']));
        }
        $audit->workspace($tenant->require(), 'team.agent_changed', $this->actor($request), $user, data: array_intersect_key($data, array_flip(['status', 'capacity'])) + ['shift_changed' => array_key_exists('shift', $data)]);

        return response()->json(['data' => $roster->one($user)]);
    }

    private function actor(Request $request): string
    {
        $id = $request->user()?->getAuthIdentifier();

        return is_string($id) ? $id : throw Problem::make(401, 'unauthenticated');
    }
}
