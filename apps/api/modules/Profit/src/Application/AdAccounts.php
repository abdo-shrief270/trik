<?php

declare(strict_types=1);

namespace Modules\Profit\Application;

use App\Support\Encryption\UnreadableSecret;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use Modules\Profit\Application\Contracts\AdAccountRef;
use Modules\Profit\Application\Contracts\AdSpendFailed;
use Modules\Profit\Application\Jobs\SyncAdAccount;
use Modules\Profit\Infrastructure\Models\AdAccount;
use Modules\Workspaces\Application\WorkspaceLocale;

/**
 * Connected ad accounts (#222). The seller connects an account with a token from the platform (a Meta system-user
 * token, a TikTok or Snapchat access token, a Google OAuth token); it is encrypted at rest and never returned. A sync
 * reads the last `profit.sync_days` days (or a chosen range, up to 93 days) and replaces those days' rows. A failure is
 * kept on the account (`last_error`: token-invalid, rate-limited, unavailable, bad-response, not-configured,
 * secret-unreadable) and logged without the token.
 */
final class AdAccounts
{
    public const int MAX_ACCOUNTS = 20;

    public const int MAX_RANGE_DAYS = 93;

    public function __construct(
        private readonly AdSpendSources $sources,
        private readonly AdSpend $spend,
        private readonly WorkspaceLocale $locale,
    ) {}

    /** @return list<array<string, mixed>> */
    public function list(): array
    {
        return array_values(AdAccount::query()->orderBy('platform')->orderBy('name')->get()->map(fn (AdAccount $a): array => self::present($a))->all());
    }

    /** @param array{platform: string, external_id: string, name: string, currency: string, access_token: string, refresh_token?: string|null, token_expires_at?: string|null} $data */
    public function connect(array $data, ?string $userId): AdAccount
    {
        $account = AdAccount::query()->where('platform', $data['platform'])->where('external_id', $data['external_id'])->first() ?? new AdAccount;
        $account->fill([
            'platform' => $data['platform'], 'external_id' => $data['external_id'], 'name' => $data['name'], 'currency' => $data['currency'],
            'access_token' => $data['access_token'], 'refresh_token' => $data['refresh_token'] ?? null,
            'token_expires_at' => $data['token_expires_at'] ?? null, 'status' => 'active', 'last_error' => null, 'last_error_at' => null,
        ]);
        if (! $account->exists) {
            $account->created_by = $userId;
        }
        $account->save();

        return $account;
    }

    public function queueSync(AdAccount $account, ?string $from = null, ?string $to = null): void
    {
        SyncAdAccount::dispatch($account->workspace_id, $account->id, $from, $to);
    }

    /** Reads the account's spend and saves it; the outcome is kept on the account. @return int rows saved */
    public function sync(string $accountId, ?string $from = null, ?string $to = null): int
    {
        $account = AdAccount::query()->find($accountId);
        if ($account === null) {
            return 0;
        }
        if (! $this->sources->available($account->workspace_id)) {
            return 0; // no ad platform can be read here: nothing invented, nothing marked as failed
        }
        $tz = $this->locale->timezone($account->workspace_id);
        $end = $to === null ? CarbonImmutable::now($tz)->startOfDay() : CarbonImmutable::createFromFormat('!Y-m-d', $to, $tz);
        if ($end === null) {
            throw new \InvalidArgumentException('Invalid sync range.');
        }
        $start = $from === null ? $end->subDays(max(1, (int) config('profit.sync_days', 3)) - 1) : CarbonImmutable::createFromFormat('!Y-m-d', $from, $tz);
        if ($start === null || $start > $end || $start->diffInDays($end) >= self::MAX_RANGE_DAYS) {
            throw new \InvalidArgumentException('Invalid sync range.');
        }

        try {
            $token = (string) $account->access_token;
            $rows = $this->sources->for($account->workspace_id, $account->platform)
                ->spend(new AdAccountRef($account->external_id, trim($account->currency), $token), $start, $end);
        } catch (AdSpendFailed|UnreadableSecret $e) {
            $code = $e instanceof AdSpendFailed ? $e->reason : 'secret-unreadable';
            $account->forceFill(['status' => 'error', 'last_error' => $code, 'last_error_at' => now()])->save();
            Log::warning('profit.ad_sync_failed', ['workspace_id' => $account->workspace_id, 'account_id' => $account->id, 'platform' => $account->platform, 'code' => $code]);
            if ($e instanceof AdSpendFailed && $e->retryable) {
                throw $e;
            }

            return 0;
        }
        $this->spend->saveFromSource($account->workspace_id, $account->id, $account->platform, trim($account->currency), $rows);
        $account->forceFill(['status' => 'active', 'last_error' => null, 'last_error_at' => null, 'last_synced_at' => now()])->save();
        Log::info('profit.ad_synced', ['workspace_id' => $account->workspace_id, 'account_id' => $account->id, 'platform' => $account->platform, 'rows' => count($rows)]);

        return count($rows);
    }

    /** @return array<string, mixed> */
    public static function present(AdAccount $a): array
    {
        return [
            'id' => $a->id, 'platform' => $a->platform, 'external_id' => $a->external_id, 'name' => $a->name,
            'currency' => trim($a->currency), 'status' => $a->status, 'has_refresh_token' => $a->getRawOriginal('refresh_token') !== null,
            'token_expires_at' => $a->token_expires_at?->utc()->toIso8601String(),
            'last_synced_at' => $a->last_synced_at?->utc()->toIso8601String(),
            'last_error' => $a->last_error, 'last_error_at' => $a->last_error_at?->utc()->toIso8601String(),
            'created_at' => $a->created_at?->utc()->toIso8601String(),
        ];
    }
}
