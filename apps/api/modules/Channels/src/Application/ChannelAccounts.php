<?php

declare(strict_types=1);

namespace Modules\Channels\Application;

use App\Support\Encryption\UnreadableSecret;
use App\Support\Http\Problem;
use App\Support\Tenancy\TenantContext;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Modules\Channels\Application\Exceptions\MetaRequestFailed;
use Modules\Channels\Domain\Channel;
use Modules\Channels\Infrastructure\Models\Account;
use Modules\Workspaces\Application\AuditLog;

/**
 * The workspace's channel accounts: list and disconnect. Disconnecting keeps the conversations, identities and
 * messages (the inbox history stays); the token is deleted, nothing more is received or sent, and Trik's app is
 * unsubscribed from the Page when no other account of the workspace uses it (best effort).
 */
final class ChannelAccounts
{
    public function __construct(private readonly TenantContext $tenant, private readonly MetaClients $clients, private readonly AuditLog $audit) {}

    /** @return list<Account> */
    public function all(?string $kind = null): array
    {
        return array_values(Account::query()->when($kind !== null, fn ($q) => $q->where('kind', $kind))
            ->orderBy('kind')->orderBy('created_at')->get()->all());
    }

    public function disconnect(string $accountId, ?string $userId): Account
    {
        $workspaceId = $this->tenant->require();
        [$account, $token] = DB::transaction(function () use ($accountId): array {
            $account = Account::query()->lockForUpdate()->find($accountId) ?? throw Problem::notFound();
            $token = $account->kind->isMeta() ? self::token($account) : null;
            if ($account->status === 'active') {
                $account->update(['status' => 'disconnected', 'credentials' => null, 'disconnected_at' => now()]);
            }

            return [$account, $token];
        });
        $this->audit->workspace($workspaceId, 'channels.account_disconnected', $userId, data: ['account_id' => $account->id, 'kind' => $account->kind->value, 'name' => $account->name]);

        $stillUsed = $account->page_id !== null && Account::query()->where('page_id', $account->page_id)->where('status', 'active')->exists();
        if ($token !== null && $account->page_id !== null && ! $stillUsed) {
            try {
                $this->clients->for($workspaceId)->unsubscribe($account->page_id, $token);
            } catch (MetaRequestFailed $e) {
                Log::warning('channels.unsubscribe_failed', ['account_id' => $account->id, 'code' => $e->errorCode]);
            }
        }

        return $account;
    }

    /** An active account of the workspace that can send, or a stable problem. */
    public static function sendable(string $accountId): Account
    {
        $account = Account::query()->find($accountId);
        if ($account === null || $account->status !== 'active') {
            throw Problem::conflict('channel-disconnected', 'This account is no longer connected. Connect it again to reply.');
        }
        if ($account->kind !== Channel::Webchat && self::token($account) === null) {
            throw Problem::conflict('secret-unreadable', 'This account\'s token can no longer be read. Connect it again.');
        }

        return $account;
    }

    /** The Page token, or null when it can't be read (after an APP_KEY rotation): fail closed for this account. */
    public static function token(Account $account): ?string
    {
        try {
            return $account->pageToken();
        } catch (UnreadableSecret|DecryptException $e) {
            report($e); // an unreadable token (APP_KEY rotation): fail closed for this account

            return null;
        }
    }
}
