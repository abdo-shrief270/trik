<?php

declare(strict_types=1);

namespace Modules\Platform\Application\Alerts;

use Modules\Platform\Domain\AlertLevel;

/**
 * One family of operational signals that `platform:watch` keeps (OpsWatch), each key a row in platform_alerts.
 *
 * - keys(): from configuration only, never a read (an unreadable source still names the keys it would have kept);
 *   each is `<family>` or `<family>.<subject>` (a queue's name, a Redis role).
 * - read(): one reading per key, counts and names only (it is stored, shown in HQ and sent to the alert URL). It must be
 *   cheap and bounded. It throws when it can't read: every key of the source is then unknown, neither ok nor alert.
 * - rule(): the key's next level from its current one and a reading (a stored one too: HQ's `held`).
 */
interface AlertSource
{
    /** e.g. `queue.lag`: the keys' prefix; HQ shows it as `queue_lag` */
    public function family(): string;

    /** @return list<string> */
    public function keys(): array;

    /**
     * @return array<string, array<string, mixed>> key => reading (a key left out is unknown)
     *
     * @throws SourceUnreadable|\Throwable
     */
    public function read(): array;

    /** @param array<string, mixed> $reading */
    public function rule(string $key, AlertLevel $current, array $reading): AlertLevel;

    /** How long an alert someone was told about stays open after its last notice, whatever the readings. */
    public function holdSeconds(string $key): int;

    /** How often a notice is repeated while the alert stays open. */
    public function remindSeconds(string $key): int;

    /** A line for the email only, read when one is sent (the newest failure's exception class); null for most. */
    public function latestError(string $key): ?string;

    /**
     * A stored reading as HQ shows it: known fields only.
     *
     * @param  array<string, mixed>  $reading
     * @return array<string, mixed>
     */
    public function present(array $reading): array;
}
