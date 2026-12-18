<?php

declare(strict_types=1);

namespace Modules\Profit\Application\Jobs;

use App\Support\Queue\UniqueWhenQueued;
use App\Support\Tenancy\TenantContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Modules\Profit\Application\AdAccounts;

/**
 * Reads one ad account's spend (#222), in its workspace. Unique per account while queued or running; a temporary
 * failure (rate limit, the platform down) is retried with backoff, a token problem is kept on the account.
 * The unique lock is taken only when a queue really holds the job (UniqueWhenQueued: not on `sync` or `null`).
 */
final class SyncAdAccount implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable;
    use Queueable;
    use UniqueWhenQueued;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [60, 600];

    public int $uniqueFor = 1800;

    public function __construct(
        public readonly string $workspaceId,
        public readonly string $accountId,
        public readonly ?string $from = null,
        public readonly ?string $to = null,
    ) {}

    public function uniqueId(): string
    {
        return $this->workspaceId.'|'.$this->accountId;
    }

    public function handle(AdAccounts $accounts, TenantContext $tenant): void
    {
        $tenant->run($this->workspaceId, fn () => $accounts->sync($this->accountId, $this->from, $this->to));
    }
}
