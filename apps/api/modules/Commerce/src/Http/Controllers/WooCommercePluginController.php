<?php

declare(strict_types=1);

namespace Modules\Commerce\Http\Controllers;

use App\Support\Http\Problem;
use App\Support\Http\UnsafeUrl;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Commerce\Application\Shopify\InstallFailed;
use Modules\Commerce\Application\WooCommerce\PluginConnect;
use Modules\Commerce\Application\WooCommerce\WooCommerceConnect;
use Modules\Workspaces\Application\WorkspaceDirectory;

/** Connecting WooCommerce from the WordPress plugin with one button (PluginConnect). */
final class WooCommercePluginController
{
    /** The signed-in member approves the site that asked (`/connect/woocommerce` in the web app). */
    public function approve(Request $request, PluginConnect $plugin, WooCommerceConnect $connect, TenantContext $tenant): JsonResponse
    {
        $data = $request->validate([
            'site' => ['required', 'string', 'max:255'],
            'return_url' => ['required', 'string', 'max:500'],
            'state' => ['required', 'string', 'regex:/^[A-Za-z0-9_-]{32,128}$/D'],
            'challenge' => ['required', 'string', 'regex:/^[A-Za-z0-9_-]{43}$/D'],
        ]);
        try {
            $site = $connect->site($data['site']);
        } catch (UnsafeUrl $e) {
            throw Problem::unprocessable('unsafe-url', $e->getMessage(), ['reason' => $e->reason]);
        }
        if (! PluginConnect::returnsTo($data['return_url'], $site['url'])) {
            throw Problem::unprocessable('invalid-return', 'The address to come back to must be Trik\'s own page in the admin of the site that asked.');
        }

        $member = (string) $request->user()?->getAuthIdentifier();
        if (! $plugin->mayConnect($tenant->require(), $member)) {
            throw Problem::forbidden('scope-not-allowed', 'You can only connect the plugin with what you can do yourself: see and confirm orders, and manage the confirmation settings and WhatsApp numbers.');
        }

        return response()->json(['data' => ['redirect_url' => $plugin->approve($member, $site, $data['return_url'], $data['state'], $data['challenge'])]])
            ->header('Cache-Control', 'no-store');
    }

    /** The shop's server swaps the one-time code for its key. Nobody is signed in here: the code and its verifier are the proof. */
    public function exchange(Request $request, PluginConnect $plugin, WorkspaceDirectory $workspaces): JsonResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:64'],
            'verifier' => ['required', 'string', 'regex:/^[A-Za-z0-9_-]{43,128}$/D'],
            'site' => ['required', 'string', 'max:255'],
            'name' => ['sometimes', 'nullable', 'string', 'max:120'],
            'consumer_key' => ['required', 'string', 'regex:/^ck_[a-f0-9]{40}$/D'],
            'consumer_secret' => ['required', 'string', 'regex:/^cs_[a-f0-9]{40}$/D'],
        ]);
        $name = trim((string) ($data['name'] ?? ''));
        try {
            $done = $plugin->exchange(['code' => $data['code'], 'verifier' => $data['verifier'], 'site' => $data['site'], 'name' => $name === '' ? null : $name,
                'consumer_key' => $data['consumer_key'], 'consumer_secret' => $data['consumer_secret']]);
        } catch (InstallFailed $e) {
            throw match ($e->reason) {
                'forbidden' => Problem::forbidden('forbidden', 'The person who approved can no longer connect stores to that workspace.'),
                'store-connected-elsewhere' => Problem::conflict('store-connected-elsewhere', 'This store is connected to another Trik workspace. Disconnect it there first.'),
                default => Problem::notFound('connect-expired', 'This approval is unknown, was used, or is older than 10 minutes. Press Connect again.'),
            };
        }

        return response()->json(['data' => [
            'key' => $done['key'],
            'store' => ['id' => $done['store']->id, 'name' => $done['store']->name],
            'workspace' => ['name' => $workspaces->name($done['workspace_id'])],
        ]], 201)->header('Cache-Control', 'no-store');
    }
}
