<?php

declare(strict_types=1);

namespace Modules\Payments\Application;

use App\Support\Encryption\UnreadableSecret;
use App\Support\Http\Problem;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Modules\Payments\Application\Contracts\GatewayAccount;
use Modules\Payments\Application\Contracts\GatewayRequestFailed;
use Modules\Payments\Application\Contracts\PaymentGateway;
use Modules\Payments\Infrastructure\Models\Account;
use Modules\Workspaces\Application\AuditLog;

/**
 * The seller's payment gateway accounts (#205, ADR 0005: the money goes to the seller's own account): one active account
 * per gateway per workspace, one of them the default. The credentials are checked with the gateway before they are kept
 * (encrypted), and each account gets its own webhook URL and secret (shown once). Runs inside the workspace.
 */
final class GatewayAccounts
{
    public function __construct(
        private readonly PaymentGateways $gateways,
        private readonly TenantContext $tenant,
        private readonly AuditLog $audit,
    ) {}

    /** @return list<Account> */
    public function all(): array
    {
        return array_values(Account::query()->where('status', 'active')->orderByDesc('is_default')->orderBy('created_at')->get()->all());
    }

    /**
     * Connects an account. 422 for an unknown gateway or credentials it refuses (`invalid-credentials`), 409
     * `account-exists` when that gateway is connected already.
     *
     * @param  array<string, mixed>  $credentials
     * @return array{0: Account, 1: string} the account, and its webhook secret (shown this once)
     */
    public function connect(string $providerKey, ?string $label, array $credentials, bool $default, ?string $actorId): array
    {
        $ws = $this->tenant->require();
        $provider = $this->gateways->forWorkspace($ws, $providerKey) ?? throw Problem::invalid(['provider' => ['No such payment gateway is available here.']]);
        $clean = $this->validCredentials($provider, $credentials);
        if (Account::query()->where('provider', $provider->key())->where('status', 'active')->exists()) {
            throw Problem::conflict('account-exists', 'This gateway is connected already. Change its credentials instead.');
        }
        $this->check($provider, new GatewayAccount('new', $provider->key(), $clean, ''));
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
        $this->audit->workspace($ws, 'payments.account_connected', $actorId, null, ['account_id' => $account->id, 'provider' => $account->provider]);

        return [$account, $secret];
    }

    /**
     * Changes the label, the default, or the credentials (checked with the gateway again), or makes a new webhook secret.
     *
     * @param  array<string, mixed>|null  $credentials
     * @return array{0: Account, 1: string|null} the account, and the new webhook secret when one was made
     */
    public function update(string $id, ?string $label, ?array $credentials, ?bool $default, bool $rotateSecret, ?string $actorId): array
    {
        $account = $this->find($id);
        $provider = $this->gateways->forWorkspace($account->workspace_id, $account->provider)
            ?? throw Problem::conflict('gateway-unavailable', 'This payment gateway is not available any more.');
        $clean = $credentials === null ? null : $this->validCredentials($provider, $credentials);
        if ($clean !== null) {
            $this->check($provider, new GatewayAccount($account->id, $account->provider, $clean, ''));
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
        $this->audit->workspace($account->workspace_id, 'payments.account_updated', $actorId, null, [
            'account_id' => $account->id, 'credentials' => $clean !== null, 'secret_rotated' => $rotateSecret, 'default' => $default,
        ]);

        return [$account->refresh(), $secret];
    }

    /** Disconnects an account: its credentials are wiped; its paid links keep their history, open ones are cancelled. */
    public function disconnect(string $id, ?string $actorId): void
    {
        $account = $this->find($id);
        DB::transaction(function () use ($account): void {
            $account->forceFill(['status' => 'disconnected', 'is_default' => false, 'credentials' => null, 'webhook_secret' => null])->save();
            // open links on it can't be paid any more (the webhook URL stops answering)
            DB::table('payments_links')->where('account_id', $account->id)->where('status', 'open')->update(['status' => 'cancelled', 'updated_at' => now()]);
        });
        $this->audit->workspace($account->workspace_id, 'payments.account_disconnected', $actorId, null, ['account_id' => $account->id, 'provider' => $account->provider]);
    }

    /** An active account of this workspace, or 404. */
    public function find(string $id): Account
    {
        return (Str::isUuid($id) ? Account::query()->whereKey($id)->where('status', 'active')->first() : null)
            ?? throw Problem::notFound('account-not-found', 'No such payment gateway account.');
    }

    /**
     * The gateway and account a link goes through: the account asked for, or the default account. 409
     * `no-gateway-account` when none is connected.
     *
     * @return array{0: PaymentGateway, 1: GatewayAccount, 2: Account}
     */
    public function resolve(?string $accountId): array
    {
        $ws = $this->tenant->require();
        $account = $accountId !== null ? $this->find($accountId)
            : (Account::query()->where('status', 'active')->where('is_default', true)->first()
                ?? throw Problem::conflict('no-gateway-account', 'Connect your payment gateway account first (Settings › Payments).'));
        $gateway = $this->gateways->forWorkspace($ws, $account->provider)
            ?? throw Problem::conflict('gateway-unavailable', 'This payment gateway is not available any more.');

        return [$gateway, self::open($account), $account];
    }

    /** The account's credentials for a call: 409 `secret-unreadable` when no key reads them (after a key rotation). */
    public static function open(Account $account): GatewayAccount
    {
        try {
            return $account->toAccount();
        } catch (UnreadableSecret) {
            throw Problem::conflict('secret-unreadable', 'This gateway account\'s credentials can\'t be read any more. Enter them again.');
        }
    }

    /**
     * @param  array<string, mixed>  $credentials
     * @return array<string, string>
     */
    private function validCredentials(PaymentGateway $provider, array $credentials): array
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

    private function check(PaymentGateway $provider, GatewayAccount $account): void
    {
        try {
            $provider->verifyAccount($account);
        } catch (GatewayRequestFailed $e) {
            if ($e->unreachable) {
                throw Problem::make(502, 'gateway-unavailable', 'The gateway did not answer. Try again in a few minutes.');
            }
            throw Problem::unprocessable('invalid-credentials', 'The gateway did not accept these credentials: '.$e->getMessage());
        }
    }
}
