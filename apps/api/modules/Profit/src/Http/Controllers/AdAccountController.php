<?php

declare(strict_types=1);

namespace Modules\Profit\Http\Controllers;

use App\Support\Http\Problem;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Modules\Profit\Application\AdAccounts;
use Modules\Profit\Application\AdSpendSources;
use Modules\Profit\Domain\AdPlatform;
use Modules\Profit\Infrastructure\Models\AdAccount;

/** Ad accounts to read spend from (#222): connect with a token (never returned), sync, disconnect. */
final class AdAccountController
{
    /** The account id on each platform (digits; Google's with dashes; Snapchat's a uuid), normalised. */
    private const array IDS = [
        'meta' => '/^(?:act_)?(\d{5,25})$/',
        'tiktok' => '/^(\d{5,25})$/',
        'google' => '/^(\d{3})-?(\d{3})-?(\d{4})$/',
        'snapchat' => '/^([0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})$/',
    ];

    public function index(AdAccounts $accounts, AdSpendSources $sources, TenantContext $tenant): JsonResponse
    {
        return response()->json(['data' => $accounts->list(), 'meta' => ['can_connect' => $sources->available($tenant->require())]]);
    }

    public function store(Request $request, AdAccounts $accounts, AdSpendSources $sources, TenantContext $tenant): JsonResponse
    {
        $in = $request->validate([
            'platform' => ['required', 'string', Rule::in(AdPlatform::connectable())],
            'external_id' => ['required', 'string', 'max:64'],
            'name' => ['required', 'string', 'max:120', 'regex:/\S/'],
            'currency' => ['required', ...Input::CURRENCY],
            'access_token' => ['required', 'string', 'min:8', 'max:4096'],
            'refresh_token' => ['sometimes', 'nullable', 'string', 'max:4096'],
            'token_expires_at' => ['sometimes', 'nullable', 'date'],
        ]);
        $platform = (string) $in['platform'];
        $sources->for($tenant->require(), $platform); // 409 where no ad platform can be read
        if (preg_match(self::IDS[$platform], strtolower(trim((string) $in['external_id'])), $m) !== 1) {
            throw Problem::invalid(['external_id' => ['This is not an account id of that platform.']]);
        }
        $externalId = implode('', array_slice($m, 1));
        $exists = AdAccount::query()->where('platform', $platform)->where('external_id', $externalId)->exists();
        if (! $exists && AdAccount::query()->count() >= AdAccounts::MAX_ACCOUNTS) {
            throw Problem::unprocessable('ad-account-limit', 'A workspace can connect up to '.AdAccounts::MAX_ACCOUNTS.' ad accounts.');
        }
        $account = $accounts->connect([
            'platform' => $platform, 'external_id' => $externalId, 'name' => trim((string) $in['name']), 'currency' => (string) $in['currency'],
            'access_token' => (string) $in['access_token'], 'refresh_token' => isset($in['refresh_token']) ? (string) $in['refresh_token'] : null,
            'token_expires_at' => isset($in['token_expires_at']) ? (string) $in['token_expires_at'] : null,
        ], Input::userId($request));
        $accounts->queueSync($account);

        return response()->json(['data' => AdAccounts::present($account)], $exists ? 200 : 201);
    }

    public function destroy(string $account): Response
    {
        $row = AdAccount::query()->find($account) ?? throw Problem::notFound();
        $row->delete();

        return response()->noContent();
    }

    public function sync(Request $request, string $account, AdAccounts $accounts, AdSpendSources $sources): JsonResponse
    {
        $row = AdAccount::query()->find($account) ?? throw Problem::notFound();
        $sources->for($row->workspace_id, $row->platform); // 409 where no ad platform can be read
        $in = $request->validate([
            'from' => ['sometimes', 'required_with:to', ...Input::DAY],
            'to' => ['sometimes', 'required_with:from', ...Input::DAY, 'after_or_equal:from'],
        ]);
        if (isset($in['from'], $in['to']) && (new \DateTimeImmutable((string) $in['from']))->diff(new \DateTimeImmutable((string) $in['to']))->days >= AdAccounts::MAX_RANGE_DAYS) {
            throw Problem::invalid(['from' => ['Sync at most '.AdAccounts::MAX_RANGE_DAYS.' days at a time.']]);
        }
        $accounts->queueSync($row, isset($in['from']) ? (string) $in['from'] : null, isset($in['to']) ? (string) $in['to'] : null);

        return response()->json(['data' => ['queued' => true, 'account' => AdAccounts::present($row)]], 202);
    }
}
