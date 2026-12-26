<?php

declare(strict_types=1);

namespace Modules\Platform\Http\Controllers;

use App\Support\Http\Problem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Modules\Platform\Application\StartShop;
use Modules\Platform\Application\WorkspaceDirectory;
use Modules\Platform\Domain\StarterSet;

/** "Start a shop" on a workspace's page in Trik HQ: the features a new shop starts with, its steps, and what isn't possible yet. */
final class StartShopController
{
    /** Reads what Trik knows. `check=whatsapp` asks WhatsApp too, for the one step only it may know: never by just opening a page. */
    public function show(Request $request, string $workspace, WorkspaceDirectory $directory, StartShop $start): JsonResponse
    {
        $query = $request->validate(['check' => ['sometimes', 'string', Rule::in(['whatsapp'])]]);
        $this->requireWorkspace($workspace, $directory);

        return response()->json(['data' => $start->show($workspace, isset($query['check']))]);
    }

    /** All of them in one request, or as many as the rules allow, with the reason beside each of the others. Safe to repeat. */
    public function start(Request $request, string $workspace, WorkspaceDirectory $directory, StartShop $start): JsonResponse
    {
        $data = $request->validate([
            'store' => ['required', 'string', Rule::in(StarterSet::STORES)],
            'reason' => ['required', 'string', 'min:3', 'max:500'],
        ]);
        $this->requireWorkspace($workspace, $directory);

        return response()->json(['data' => $start->start($workspace, (string) $data['store'], (string) $data['reason'])]);
    }

    private function requireWorkspace(string $workspace, WorkspaceDirectory $directory): void
    {
        if (! Str::isUuid($workspace) || ! $directory->exists($workspace)) {
            throw Problem::notFound();
        }
    }
}
