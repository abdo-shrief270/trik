<?php

declare(strict_types=1);

namespace Modules\Commerce\Application\Sheets;

use App\Support\Authorization\PermissionRegistry;
use App\Support\Authorization\WorkspacePermissions;
use App\Support\Cache\Durable;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Str;
use Modules\Commerce\Application\Shopify\InstallFailed;
use Modules\Commerce\Application\Shopify\ShopifyInstall;
use Modules\Commerce\Application\StoreCallFailed;
use Modules\Commerce\Domain\Platform;
use Modules\Commerce\Domain\StoreStatus;
use Modules\Commerce\Infrastructure\Models\Store;

/**
 * Connecting Google Sheets (#120): Google's consent page, then GET /webhooks/google/oauth/callback with a code and our
 * state (random, single use, 10 minutes, tied to the workspace and the member, whose permission is checked again).
 * The refresh token is stored encrypted on a new Sheets store; the spreadsheet is chosen next (SheetSetup).
 */
final class SheetsInstall
{
    public function __construct(
        private readonly SheetsClient $client,
        private readonly TenantContext $tenant,
        private readonly WorkspacePermissions $permissions,
        private readonly PermissionRegistry $registry,
    ) {}

    public static function redirectUri(): string
    {
        return ShopifyInstall::publicUrl().'/webhooks/google/oauth/callback';
    }

    public function configured(): bool
    {
        return $this->client->configured();
    }

    public function start(string $workspaceId, string $userId): string
    {
        $state = Str::random(48);
        Durable::store()->put(self::key($state), ['workspace_id' => $workspaceId, 'user_id' => $userId], (int) config('commerce.sheets.oauth_max_age_seconds', 600));

        return $this->client->authorizeUrl($state, self::redirectUri());
    }

    /** @throws InstallFailed expired, denied, forbidden, google-error */
    public function finish(string $state, ?string $code, ?string $error): Store
    {
        $pending = strlen($state) === 48 ? Durable::store()->pull(self::key($state)) : null; // single use
        if (! is_array($pending)) {
            throw new InstallFailed('expired');
        }
        if ($error !== null || $code === null || $code === '' || strlen($code) > 512) {
            throw new InstallFailed('denied');
        }
        $workspaceId = (string) $pending['workspace_id'];
        $userId = (string) $pending['user_id'];
        $access = $this->permissions->access($workspaceId, $userId);
        if ($access === null || ! $this->registry->allows($access->grants, ShopifyInstall::PERMISSION)) {
            throw new InstallFailed('forbidden');
        }

        try {
            $granted = $this->client->exchangeCode($code, self::redirectUri());
        } catch (StoreCallFailed $e) {
            report($e);

            throw new InstallFailed('google-error');
        }

        return $this->tenant->run($workspaceId, fn (): Store => Store::query()->create([
            'platform' => Platform::Sheets,
            'shop_domain' => 'sheet:'.Str::uuid(),
            'name' => 'Google Sheets',
            'access_token' => $granted['refresh_token'],
            'scopes' => (string) config('commerce.sheets.scope'),
            'status' => StoreStatus::Active,
            'installed_by' => $userId,
            'installed_at' => now(),
            'config' => array_filter(['account' => $granted['account']]),
            'backfill' => ['status' => 'none'],
        ]));
    }

    private static function key(string $state): string
    {
        return 'commerce:sheets:oauth:'.hash('sha256', $state);
    }
}
