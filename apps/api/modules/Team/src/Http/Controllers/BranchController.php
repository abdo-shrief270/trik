<?php

declare(strict_types=1);

namespace Modules\Team\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Modules\Team\Application\Branches;

/** Branches (#291). */
final class BranchController
{
    public function index(Branches $branches): JsonResponse
    {
        return response()->json(['data' => $branches->all()]);
    }

    public function store(Request $request, Branches $branches): JsonResponse
    {
        return response()->json(['data' => $branches->save(null, $this->validated($request, true), $this->actor($request))], 201);
    }

    public function update(Request $request, string $branch, Branches $branches): JsonResponse
    {
        return response()->json(['data' => $branches->save($branch, $this->validated($request, false), $this->actor($request))]);
    }

    public function destroy(Request $request, string $branch, Branches $branches): Response
    {
        $branches->delete($branch, $this->actor($request));

        return response()->noContent();
    }

    /** @return array{name?: string, team_id?: string|null, regions?: list<string>, districts?: list<string>, fallback?: bool} */
    private function validated(Request $request, bool $creating): array
    {
        /** @var array{name?: string, team_id?: string|null, regions?: list<string>, districts?: list<string>, fallback?: bool} $data */
        $data = $request->validate([
            'name' => [$creating ? 'required' : 'sometimes', 'string', 'min:1', 'max:80'],
            'team_id' => ['sometimes', 'nullable', 'uuid'],
            'regions' => ['sometimes', 'array', 'max:40'],
            'regions.*' => ['string', 'max:8', 'distinct'],
            'districts' => ['sometimes', 'array', 'max:500'],
            'districts.*' => ['string', 'max:64', 'distinct'],
            'fallback' => ['sometimes', 'boolean'],
        ]);
        if (isset($data['name'])) {
            $data['name'] = trim($data['name']);
        }
        foreach (['regions', 'districts'] as $key) {
            if (isset($data[$key])) {
                $data[$key] = array_values($data[$key]);
            }
        }

        return $data;
    }

    private function actor(Request $request): string
    {
        return (string) $request->user()?->getAuthIdentifier();
    }
}
