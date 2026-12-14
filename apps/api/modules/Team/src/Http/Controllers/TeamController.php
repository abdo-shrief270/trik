<?php

declare(strict_types=1);

namespace Modules\Team\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Modules\Team\Application\Teams;
use Modules\Team\Domain\AssignmentStrategy;

/** Teams (#84). */
final class TeamController
{
    public function index(Teams $teams): JsonResponse
    {
        return response()->json(['data' => $teams->all()]);
    }

    public function store(Request $request, Teams $teams): JsonResponse
    {
        return response()->json(['data' => $teams->save(null, $this->validated($request, true), $this->actor($request))], 201);
    }

    public function update(Request $request, string $team, Teams $teams): JsonResponse
    {
        return response()->json(['data' => $teams->save($team, $this->validated($request, false), $this->actor($request))]);
    }

    public function destroy(Request $request, string $team, Teams $teams): Response
    {
        $teams->delete($team, $this->actor($request));

        return response()->noContent();
    }

    /** @return array{name?: string, member_ids?: list<string>, assignment_strategy?: string|null} */
    private function validated(Request $request, bool $creating): array
    {
        /** @var array{name?: string, member_ids?: list<string>, assignment_strategy?: string|null} $data */
        $data = $request->validate([
            'name' => [$creating ? 'required' : 'sometimes', 'string', 'min:1', 'max:80'],
            'member_ids' => ['sometimes', 'array', 'max:500'],
            'member_ids.*' => ['uuid'],
            'assignment_strategy' => ['sometimes', 'nullable', Rule::enum(AssignmentStrategy::class)],
        ]);
        if (isset($data['name'])) {
            $data['name'] = trim($data['name']);
        }

        return $data;
    }

    private function actor(Request $request): string
    {
        return (string) $request->user()?->getAuthIdentifier();
    }
}
