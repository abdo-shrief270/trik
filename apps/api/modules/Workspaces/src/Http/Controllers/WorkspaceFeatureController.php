<?php

declare(strict_types=1);

namespace Modules\Workspaces\Http\Controllers;

use App\Support\Features\Features;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;

final class WorkspaceFeatureController
{
    /**
     * The features on for the workspace (#32), for every member: the app hides what is off (its routes answer 404).
     * Same rules as the "feature:" middleware (an HQ override, then lab workspaces, then config), cached per workspace
     * under a generation that every change bumps.
     */
    public function index(TenantContext $context): JsonResponse
    {
        return response()->json(['data' => ['features' => Features::all($context->require())]])
            ->header('Cache-Control', 'private, no-cache');
    }
}
