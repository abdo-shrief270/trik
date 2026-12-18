<?php

declare(strict_types=1);

namespace Modules\Couriers\Application;

use App\Support\Encryption\UnreadableSecret;
use App\Support\Http\Problem;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Modules\Couriers\Application\Contracts\CourierAccount;
use Modules\Couriers\Application\Contracts\CourierProvider;
use Modules\Couriers\Application\Contracts\CourierRequestFailed;
use Modules\Couriers\Infrastructure\Models\Account;
use Modules\Workspaces\Application\AuditLog;

/**
 * The seller's courier accounts (#202): one active account per courier per workspace, one of them the default. The
 * credentials are checked with the courier before they are kept (encrypted), and each account gets its own webhook URL
 * and secret (shown once), so a courier's webhook only ever reaches its own workspace. Runs inside the workspace.
 */
final class CourierAccounts
{
    public function __construct(
        private readonly CourierProviders $providers,
        private readonly TenantContext $tenant,
        private readonly AuditLog $audit,
    ) {}

    /** @return list<Account> */
    public function all(): array
    {
        return array_values(Account::query()->where('status', 'active')->orderByDesc('is_default')->orderBy('created_at')->get()->all());
    }

    /**
     * Connects an account. 422 for an unknown courier or credentials it refuses (`invalid-credentials`), 409
     * `account-exists` when that courier is connected already.
     *
     * @param  array<string, mixed>  $credentials
     * @return array{0: Account, 1: string} the account, and its webhook secret (shown this once)
     */
    public function connect(string $providerKey, ?string $label, array $credentials, bool $default, ?string $actorId): array
    {
        $ws = $this->tenant->require();
        $provider = $this->providers->forWorkspace($ws, $providerKey) ?? throw Problem::invalid(['provider' => ['No such courier is available here.']]);
        $clean = $this->validCredentials($provider, $credentials);
        if (Account::query()->where('provider', $provider->key())->where('status', 'active')->exists()) {
            throw Problem::conflict('account-exists', 'This courier is connected already. Change its credentials instead.');
        }
        $this->check($provider, new CourierAccount('new', $provider->key(), $clean));
        $secret = Str::random(40);

        $account = DB::transaction(function () use ($provider, $label, $clean, $default, $actorId, $secret): Account {
            $first = ! Account::query()->where('status', 'active')->lockForUpdate()->exists();
            if ($default && ! $first) {
                Account::query()->where('status', 'active')->update(['is_default' => false]);
            }

            return Account::query()->create([
                'provider' => $provider->key(),
                'label' => $label ?? $provider->name(),
                'credentials' => $clean,
                'webhook_secret' => $secret,
                'status' => 'active',
                'is_default' => $default || $first,
                'connected_by' => $actorId,
            ]);
        });
        $this->audit->workspace($ws, 'couriers.account_connected', $actorId, null, ['account_id' => $account->id, 'provider' => $account->provider]);

        return [$account, $secret];
    }

    /**
     * Changes the label, the default, or the credentials (checked with the courier again), or makes a new webhook secret.
     *
     * @param  array<string, mixed>|null  $credentials
     * @return array{0: Account, 1: string|null} the account, and the new webhook secret when one was made
     */
    public function update(string $id, ?string $label, ?array $credentials, ?bool $default, bool $rotateSecret, ?string $actorId): array
    {
        $account = $this->find($id);
        $provider = $this->providers->forWorkspace($account->workspace_id, $account->provider)
            ?? throw Problem::conflict('courier-unavailable', 'This courier is not available any more.');
        $clean = $credentials === null ? null : $this->validCredentials($provider, $credentials);
        if ($clean !== null) {
            $this->check($provider, new CourierAccount($account->id, $account->provider, $clean));
        }
        $secret = $rotateSecret ? Str::random(40) : null;

        DB::transaction(function () use ($account, $label, $clean, $default, $secret): void {
            if ($default === true) {
                Account::query()->where('status', 'active')->whereKeyNot($account->id)->update(['is_default' => false]);
            }
            $account->fill(array_filter([
                'label' => $label,
                'credentials' => $clean,
                'webhook_secret' => $secret,
                'is_default' => $default,
                'last_error' => $clean !== null ? null : $account->last_error,
            ], fn (mixed $v): bool => $v !== null))->save();
        });
        $this->audit->workspace($account->workspace_id, 'couriers.account_updated', $actorId, null, [
            'account_id' => $account->id, 'credentials' => $clean !== null, 'secret_rotated' => $rotateSecret, 'default' => $default,
        ]);

        return [$account->refresh(), $secret];
    }

    /** Disconnects an account: its credentials are wiped; its shipments keep their history (polling stops). */
    public function disconnect(string $id, ?string $actorId): void
    {
        $account = $this->find($id);
        DB::transaction(function () use ($account): void {
            $account->forceFill(['status' => 'disconnected', 'is_default' => false, 'credentials' => null, 'webhook_secret' => null])->save();
            DB::table('couriers_shipments')->where('account_id', $account->id)->whereNotNull('next_poll_at')->update(['next_poll_at' => null]);
        });
        $this->audit->workspace($account->workspace_id, 'couriers.account_disconnected', $actorId, null, ['account_id' => $account->id, 'provider' => $account->provider]);
    }

    /** An active account of this workspace, or 404. */
    public function find(string $id): Account
    {
        return (Str::isUuid($id) ? Account::query()->whereKey($id)->where('status', 'active')->first() : null)
            ?? throw Problem::notFound('account-not-found', 'No such courier account.');
    }

    /**
     * The connector and account a booking goes through: the account asked for, the active account of the courier asked
     * for, or the default account. The fake courier also works without an account (tests and the System Lab).
     *
     * @return array{0: CourierProvider, 1: CourierAccount|null, 2: Account|null}
     */
    public function resolve(?string $accountId, ?string $providerKey): array
    {
        $ws = $this->tenant->require();
        $account = match (true) {
            $accountId !== null => $this->find($accountId),
            $providerKey !== null => Account::query()->where('provider', $providerKey)->where('status', 'active')->first(),
            default => Account::query()->where('status', 'active')->where('is_default', true)->first(),
        };
        if ($account === null && $providerKey === null) {
            throw Problem::invalid(['account_id' => ['Connect a courier account, or choose a courier.']]);
        }
        $key = $account !== null ? $account->provider : (string) $providerKey;
        $provider = $this->providers->forWorkspace($ws, $key) ?? throw Problem::invalid(['provider' => ['No such courier is available.']]);
        if ($account === null && $key !== 'fake') {
            throw Problem::invalid(['provider' => ['Connect your '.$provider->name().' account first.']]);
        }

        return [$provider, $account === null ? null : self::open($account), $account];
    }

    /** The account's credentials for a call: 409 `secret-unreadable` when no key reads them (after a key rotation). */
    public static function open(Account $account): CourierAccount
    {
        try {
            return $account->toAccount();
        } catch (UnreadableSecret) {
            throw Problem::conflict('secret-unreadable', 'This courier account\'s credentials can\'t be read any more. Enter them again.');
        }
    }

    /**
     * @param  array<string, mixed>  $credentials
     * @return array<string, string>
     */
    private function validCredentials(CourierProvider $provider, array $credentials): array
    {
        $rules = $provider->credentialRules();
        $validator = Validator::make($credentials, $rules);
        if ($validator->fails()) {
            $errors = [];
            foreach ($validator->errors()->messages() as $key => $messages) {
                $errors["credentials.{$key}"] = array_values(array_map('strval', $messages));
            }
            throw Problem::invalid($errors);
        }
        $clean = [];
        foreach (array_keys($rules) as $key) {
            if (is_scalar($credentials[$key] ?? null) && (string) $credentials[$key] !== '') {
                $clean[$key] = (string) $credentials[$key];
            }
        }

        return $clean;
    }

    private function check(CourierProvider $provider, CourierAccount $account): void
    {
        try {
            $provider->verifyAccount($account);
        } catch (CourierRequestFailed $e) {
            if ($e->unreachable) {
                throw Problem::make(502, 'courier-unavailable', 'The courier did not answer. Try again in a few minutes.');
            }
            throw Problem::unprocessable('invalid-credentials', 'The courier did not accept these credentials: '.$e->getMessage());
        }
    }
}
