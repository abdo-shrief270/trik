<?php

declare(strict_types=1);

namespace Modules\Workspaces\Http\Controllers;

use App\Support\Features\Features;
use App\Support\Http\Problem;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Workspaces\Application\AuditLog;
use Modules\Workspaces\Application\FeatureViews;

final class WorkspaceFeatureController
{
    /**
     * The features on for the workspace (#32), for every member: the app hides what is off (its routes answer 404).
     * Same rules as the "feature:" middleware (the resolver: emergency off, an HQ override, lab workspaces, the
     * feature's rule or config), cached per workspace under a generation that every change bumps. `items` (feature
     * flags v2) adds what the screens show for each feature a seller may know about; a hidden feature is absent.
     */
    public function index(Request $request, TenantContext $context, FeatureViews $views): JsonResponse
    {
        $workspaceId = $context->require();

        return response()->json(['data' => [
            'features' => Features::all($workspaceId),
            'items' => $views->items($workspaceId, $this->user($request)),
        ]])->header('Cache-Control', 'private, no-cache');
    }

    public function seen(Request $request, string $feature, TenantContext $context, FeatureViews $views): JsonResponse
    {
        $views->seen($context->require(), $this->user($request), $this->known($feature));

        return response()->json(null, 204);
    }

    public function notify(Request $request, string $feature, TenantContext $context, FeatureViews $views): JsonResponse
    {
        $views->notify($context->require(), $this->user($request), $this->known($feature));

        return response()->json(['data' => ['notify' => true]]);
    }

    public function askOwner(Request $request, string $feature, TenantContext $context, FeatureViews $views): JsonResponse
    {
        $url = rtrim((string) config('app.frontend_url', config('app.url')), '/').'/settings/billing';
        $sent = $views->askOwner($context->require(), $this->user($request), $this->known($feature), $url);

        return response()->json(['data' => ['sent' => $sent]], 202);
    }

    public function visibility(Request $request, string $feature, TenantContext $context, FeatureViews $views, AuditLog $audit): JsonResponse
    {
        $data = $request->validate(['hidden' => ['required', 'boolean']]);
        $workspaceId = $context->require();
        $userId = $this->user($request);
        $views->setHidden($workspaceId, $userId, $this->known($feature), (bool) $data['hidden'], $audit);

        return response()->json(['data' => ['features' => Features::all($workspaceId), 'items' => $views->items($workspaceId, $userId)]]);
    }

    private function user(Request $request): string
    {
        $user = $request->user();
        if ($user === null) {
            throw Problem::make(401, 'unauthenticated', 'Sign in first.');
        }

        return (string) $user->getAuthIdentifier();
    }

    private function known(string $feature): string
    {
        if (! in_array($feature, Features::known(), true)) {
            throw Problem::notFound('unknown-feature', 'Unknown feature.');
        }

        return $feature;
    }
}
