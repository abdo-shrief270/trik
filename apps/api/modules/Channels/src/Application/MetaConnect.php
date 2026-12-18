<?php

declare(strict_types=1);

namespace Modules\Channels\Application;

use App\Support\Features\Features;
use App\Support\Http\Problem;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Channels\Application\Exceptions\MetaRequestFailed;
use Modules\Channels\Domain\Channel;
use Modules\Channels\Domain\Meta\MetaPage;
use Modules\Channels\Infrastructure\Models\Account;
use Modules\Channels\Infrastructure\Models\ConnectSession;
use Modules\Workspaces\Application\AuditLog;

/**
 * Connecting a Facebook Page (Messenger) and its Instagram account (#81, #82) through Facebook Login for Business, the
 * same state rules as WhatsApp's signup: a random 48-character state (only its SHA-256 kept) that must come back, an
 * hour to finish, the session is the workspace's and the starting member's (another workspace, or another member of
 * this one, gets 404 even with the state: a forwarded login can't be finished by someone else).
 *
 *  1. start: the session and what the web app needs to open Meta's login (app id, configuration id, state);
 *  2. authorize: Meta's code for a user token (encrypted at rest), and the Pages it granted (shown without tokens);
 *  3. connect: one Page as Messenger and/or Instagram. Its token is read again with the user token, Trik's app is
 *     subscribed to the Page, and the accounts are written (a disconnected one comes back with its conversations).
 *
 * A Page or Instagram account already connected in another workspace (on any shard) is refused (409).
 */
final class MetaConnect
{
    public const int STATE_LENGTH = 48;

    public const int EXPIRES_MINUTES = 60;

    public function __construct(
        private readonly TenantContext $tenant,
        private readonly MetaClients $clients,
        private readonly MetaRouting $routing,
        private readonly AuditLog $audit,
    ) {}

    /** @return array<string, mixed> */
    public function start(?string $userId): array
    {
        $state = Str::random(self::STATE_LENGTH);
        $session = ConnectSession::query()->create([
            'state_hash' => hash('sha256', $state),
            'status' => 'pending',
            'created_by' => $userId,
            'expires_at' => now()->addMinutes(self::EXPIRES_MINUTES),
        ]);

        return [
            'id' => $session->id,
            'state' => $state,
            'status' => 'pending',
            'expires_at' => $session->expires_at->toIso8601String(),
            'launch' => [
                'type' => 'facebook_login_for_business',
                'app_id' => config('channels.meta.app_id'),
                'config_id' => config('channels.meta.login_config_id'),
                'redirect_uri' => config('channels.meta.redirect_uri'),
                'state' => $state,
            ],
        ];
    }

    /**
     * @return list<array{id: string, name: string, instagram: array{id: string, username: string|null}|null}>
     */
    public function authorize(string $sessionId, string $state, string $code, ?string $userId): array
    {
        $session = $this->open($sessionId, $state, ['pending', 'authorized'], $userId);
        $client = $this->clients->for($this->tenant->require());

        try {
            $token = $client->exchangeCode($code);
            $pages = $client->pages($token);
        } catch (MetaRequestFailed $e) {
            throw $this->problem($e);
        }

        $list = array_map(fn (MetaPage $p): array => $p->toArray(), $pages);
        $session->update(['status' => 'authorized', 'user_token' => $token, 'pages' => $list]);

        return $list;
    }

    /**
     * @param  list<string>  $channels  messenger, instagram
     * @return list<Account>
     */
    public function connect(string $sessionId, string $state, string $pageId, array $channels, ?string $userId): array
    {
        $workspaceId = $this->tenant->require();
        $session = $this->open($sessionId, $state, ['authorized', 'done'], $userId);
        $listed = null;
        foreach ($session->pages as $p) {
            if ($p['id'] === $pageId) {
                $listed = $p;
            }
        }
        if ($listed === null) {
            throw Problem::invalid(['page_id' => ['This Page was not granted in this login.']]);
        }
        foreach ($channels as $channel) {
            if (! Features::enabled($channel, $workspaceId)) {
                throw Problem::invalid(['channels' => ["The {$channel} channel is not available for this workspace yet."]]);
            }
        }
        if (in_array('instagram', $channels, true) && $listed['instagram'] === null) {
            throw Problem::unprocessable('no-instagram-account', 'This Page has no Instagram professional account linked to it.');
        }

        // the Page's token, read again now (never stored in the session); then nobody else may have it
        $client = $this->clients->for($workspaceId);
        try {
            $page = null;
            foreach ($client->pages((string) $session->user_token) as $p) {
                if ($p->id === $pageId) {
                    $page = $p;
                }
            }
            if ($page === null) {
                throw Problem::conflict('page-access-removed', 'Trik no longer has access to this Page. Log in with Facebook again.');
            }
            foreach ($channels as $channel) {
                $external = $channel === 'instagram' ? (string) $page->instagramId : $page->id;
                $route = $this->routing->route($channel, $external);
                if ($route !== null && $route['workspace_id'] !== $workspaceId) {
                    throw Problem::conflict('account-connected-elsewhere', 'This account is connected to another Trik workspace. Disconnect it there first.');
                }
            }
            $client->subscribe($page->id, $page->accessToken);
        } catch (MetaRequestFailed $e) {
            throw $this->problem($e);
        }

        try {
            return DB::transaction(function () use ($session, $page, $channels, $userId, $workspaceId): array {
                $accounts = [];
                foreach ($channels as $channel) {
                    $kind = Channel::from($channel);
                    $external = $kind === Channel::Instagram ? (string) $page->instagramId : $page->id;
                    $account = Account::query()->where('kind', $kind->value)->where('external_id', $external)->orderByRaw("status = 'active' desc")->lockForUpdate()->first() ?? new Account(['kind' => $kind, 'external_id' => $external]);
                    $account->fill([
                        'page_id' => $page->id,
                        'name' => $kind === Channel::Instagram ? ($page->instagramUsername ?? $page->name) : $page->name,
                        'username' => $kind === Channel::Instagram ? $page->instagramUsername : null,
                        'credentials' => ['page_token' => $page->accessToken],
                        'status' => 'active',
                        'connected_by' => $userId,
                        'connected_at' => now(),
                        'disconnected_at' => null,
                    ])->save();
                    $accounts[] = $account;
                    $this->audit->workspace($workspaceId, 'channels.account_connected', $userId, data: ['account_id' => $account->id, 'kind' => $kind->value, 'name' => $account->name]);
                }
                $session->update(['status' => 'done']);

                return $accounts;
            });
        } catch (UniqueConstraintViolationException) {
            throw Problem::conflict('account-connected-elsewhere', 'This account is connected to another Trik workspace. Disconnect it there first.');
        }
    }

    /** @param list<string> $statuses */
    private function open(string $sessionId, string $state, array $statuses, ?string $userId): ConnectSession
    {
        $session = Str::isUuid($sessionId) ? ConnectSession::query()->find($sessionId) : null;
        // bound to the member who started it (like the store consents, #566): another member gets the same 404
        if ($session === null || $session->created_by === null || $session->created_by !== $userId) {
            throw Problem::notFound();
        }
        if (! hash_equals($session->state_hash, hash('sha256', $state))) {
            throw Problem::forbidden('connect-state-invalid', 'This login does not belong to this connection. Start again.');
        }
        if ($session->expires_at->isPast()) {
            throw Problem::make(410, 'connect-expired', 'This connection took too long and expired. Start again.');
        }
        if (! in_array($session->status, $statuses, true)) {
            throw Problem::conflict('connect-closed', 'This connection is not at that step. Start again.');
        }

        return $session;
    }

    private function problem(MetaRequestFailed $e): Problem
    {
        return match (true) {
            $e->retryable => new Problem(503, 'meta-unavailable', 'Service Unavailable', 'Meta did not answer. Try again in a moment.', [], ['Retry-After' => '30']),
            $e->errorCode === 'meta-not-configured' => Problem::make(503, 'meta-not-configured', 'Instagram and Messenger are not set up on this server yet.'),
            $e->errorCode === 'token-invalid' => Problem::unprocessable('connect-token-invalid', 'Meta did not accept this login. Log in with Facebook again.'),
            default => Problem::unprocessable('connect-failed', 'Meta refused the connection: '.Str::limit($e->getMessage(), 200)),
        };
    }
}
