<?php

declare(strict_types=1);

namespace Modules\Channels\Http\Controllers;

use App\Support\Features\Features;
use App\Support\Http\Problem;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Modules\Channels\Application\AccountPresenter;
use Modules\Channels\Application\ChannelAccounts;
use Modules\Channels\Application\MetaConnect;
use Modules\Channels\Application\WebchatWidgets;
use Modules\Channels\Domain\Channel;
use Modules\Channels\Infrastructure\Models\Account;

/** Channel accounts (WP26): the list, disconnecting, connecting Pages and Instagram accounts, website chat widgets. */
final class AccountController
{
    public function index(Request $request, ChannelAccounts $accounts): JsonResponse
    {
        $data = $request->validate(['kind' => ['sometimes', Rule::in(Channel::accountKinds())]]);

        return response()->json(['data' => array_map(fn (Account $a): array => AccountPresenter::one($a), $accounts->all($data['kind'] ?? null))]);
    }

    public function destroy(Request $request, string $account, ChannelAccounts $accounts): JsonResponse
    {
        return response()->json(['data' => AccountPresenter::one($accounts->disconnect($account, self::userId($request)))]);
    }

    public function start(Request $request, MetaConnect $connect, TenantContext $tenant): JsonResponse
    {
        self::requireMeta($tenant);

        return response()->json(['data' => $connect->start(self::userId($request))], 201)->header('Cache-Control', 'no-store');
    }

    public function authorize(Request $request, string $session, MetaConnect $connect, TenantContext $tenant): JsonResponse
    {
        self::requireMeta($tenant);
        $data = $request->validate(['state' => ['required', 'string', 'size:'.MetaConnect::STATE_LENGTH], 'code' => ['required', 'string', 'max:2000']]);

        return response()->json(['data' => ['pages' => $connect->authorize($session, $data['state'], $data['code'], self::userId($request))]]);
    }

    public function connect(Request $request, string $session, MetaConnect $connect, TenantContext $tenant): JsonResponse
    {
        self::requireMeta($tenant);
        $data = $request->validate([
            'state' => ['required', 'string', 'size:'.MetaConnect::STATE_LENGTH],
            'page_id' => ['required', 'string', 'regex:/^\d{1,40}$/'],
            'channels' => ['required', 'array', 'min:1', 'max:2'],
            'channels.*' => ['string', 'distinct', Rule::in(['messenger', 'instagram'])],
        ]);
        /** @var list<string> $channels */
        $channels = array_values($data['channels']);
        $accounts = $connect->connect($session, $data['state'], $data['page_id'], $channels, self::userId($request));

        return response()->json(['data' => array_map(fn (Account $a): array => AccountPresenter::one($a), $accounts)], 201);
    }

    public function storeWidget(Request $request, WebchatWidgets $widgets): JsonResponse
    {
        $data = $request->validate(WebchatWidgets::rules(true));

        return response()->json(['data' => AccountPresenter::one($widgets->create($data, self::userId($request)))], 201);
    }

    public function updateWidget(Request $request, string $account, WebchatWidgets $widgets): JsonResponse
    {
        $data = $request->validate(WebchatWidgets::rules(false));

        return response()->json(['data' => AccountPresenter::one($widgets->update($account, $data, self::userId($request)))]);
    }

    /** Connecting Pages needs Instagram or Messenger on for the workspace (404 otherwise, like a `feature:` route). */
    private static function requireMeta(TenantContext $tenant): void
    {
        $ws = $tenant->require();
        if (! Features::enabled('instagram', $ws) && ! Features::enabled('messenger', $ws)) {
            throw Problem::notFound('feature-disabled', 'Not available for this workspace.');
        }
    }

    public static function userId(Request $request): ?string
    {
        $id = $request->user()?->getAuthIdentifier();

        return is_string($id) ? $id : null;
    }
}
