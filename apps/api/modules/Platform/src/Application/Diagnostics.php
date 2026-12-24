<?php

declare(strict_types=1);

namespace Modules\Platform\Application;

use App\Support\Sharding\Catalog;
use App\Support\Sharding\ShardDirectory;
use Illuminate\Support\Carbon;

/**
 * "What happened?" for one workspace (#421), from the metadata-only definer functions: a timeline of milestones,
 * problems, team events and staff actions; and diagnostics per number (recent sends, recipient masked, no text), per
 * store (problem deliveries, no payload) and for confirmations (failed and escalated runs).
 */
final class Diagnostics
{
    /** Events from catalog tables (membership, team and staff audit logs); the rest come from the workspace's shard. */
    private const array CATALOG_KINDS = ['workspace.created', 'owner.signed_up'];

    /** The timeline's groups (ui-refresh H29), for its filter chips. */
    public const array GROUPS = ['setup', 'problem', 'team', 'staff'];

    private const array SETUP_KINDS = ['workspace.created', 'owner.signed_up', 'number.connected', 'store.connected', 'store.backfill', 'order.first', 'confirmation.first'];

    private const array PROBLEM_KINDS = ['confirmation.failed', 'messages.failed', 'store.problems', 'number.disconnected', 'store.uninstalled'];

    public function __construct(private readonly ShardDirectory $shards) {}

    /** Which group a timeline kind belongs to: setup milestones, problems, the team's events or staff actions. */
    public static function group(string $kind): string
    {
        return match (true) {
            str_starts_with($kind, 'staff.') => 'staff',
            str_starts_with($kind, 'team.') => 'team',
            in_array($kind, self::PROBLEM_KINDS, true) => 'problem',
            in_array($kind, self::SETUP_KINDS, true) => 'setup',
            default => 'other',
        };
    }

    /** @return list<array{at: string, kind: string, group: string, detail: object}> */
    public function timeline(string $workspaceId, ?string $group = null): array
    {
        $sql = 'select at, kind, detail from admin_workspace_timeline(?)';
        $shard = $this->shards->connection($workspaceId);
        $rows = $shard->select($sql, [$workspaceId]);
        $catalog = Catalog::connection();
        if ($shard->getName() !== $catalog->getName()) { // two databases (ADR 0015): each event from the one that has it
            $fromCatalog = fn (\stdClass $r): bool => in_array($r->kind, self::CATALOG_KINDS, true)
                || str_starts_with((string) $r->kind, 'team.') || str_starts_with((string) $r->kind, 'staff.');
            $rows = [
                ...array_filter($rows, fn (\stdClass $r): bool => ! $fromCatalog($r)),
                ...array_filter($catalog->select($sql, [$workspaceId]), $fromCatalog),
            ];
            usort($rows, fn (\stdClass $a, \stdClass $b): int => strcmp((string) $b->at, (string) $a->at));
            $rows = array_slice($rows, 0, 300);
        }

        $events = array_map(fn (\stdClass $r): array => [
            'at' => Carbon::parse((string) $r->at)->toIso8601String(),
            'kind' => (string) $r->kind,
            'group' => self::group((string) $r->kind),
            'detail' => (object) json_decode((string) $r->detail, true), // {} when there is nothing to say, never []
        ], $rows);

        return array_values($group === null ? $events : array_filter($events, fn (array $e): bool => $e['group'] === $group));
    }

    /**
     * The workspace's developer keys (prefix, scopes, limits, requests this month and last) and webhooks (host, events,
     * failures), from admin_developer_usage() on its shard (#286). Never a key, a secret or a full address.
     *
     * @return array{keys: list<array<string, mixed>>, webhooks: list<array<string, mixed>>}
     */
    public function developer(string $workspaceId): array
    {
        /** @var array{keys?: list<array<string, mixed>>, webhooks?: list<array<string, mixed>>} $d */
        $d = (array) json_decode((string) $this->shards->connection($workspaceId)->selectOne('select admin_developer_usage(?) as d', [$workspaceId])->d, true);

        return ['keys' => $d['keys'] ?? [], 'webhooks' => $d['webhooks'] ?? []];
    }

    /** @return array<string, mixed> */
    public function diagnostics(string $workspaceId): array
    {
        $db = $this->shards->connection($workspaceId); // its shard's data (ADR 0015)
        /** @var array<string, mixed> $detail */
        $detail = json_decode((string) $db->selectOne('select admin_workspace_detail(?) as d', [$workspaceId])->d, true);
        $json = fn (string $sql, array $args): array => (array) json_decode((string) $db->selectOne($sql, $args)->j, true);

        $numbers = array_map(fn (array $n): array => [
            'id' => $n['id'],
            'display_phone_number' => $n['display_phone_number'],
            'provider' => $n['provider'],
            'status' => $n['status'],
            'last_webhook_at' => $n['last_webhook_at'],
            'sends' => $json('select admin_number_sends(?, ?, 50) as j', [$workspaceId, $n['id']]),
        ], is_array($detail['numbers'] ?? null) ? $detail['numbers'] : []);

        $stores = array_map(fn (array $s): array => [
            'id' => $s['id'],
            'platform' => $s['platform'],
            'shop_domain' => $s['shop_domain'],
            'status' => $s['status'],
            'last_webhook_at' => $s['last_webhook_at'],
            'problems' => $json('select admin_store_problems(?, ?, 50) as j', [$workspaceId, $s['id']]),
        ], is_array($detail['stores'] ?? null) ? $detail['stores'] : []);

        return [
            'numbers' => array_values($numbers),
            'stores' => array_values($stores),
            'confirmation_problems' => $json('select admin_confirmation_problems(?, 50) as j', [$workspaceId]),
            'confirmations_30d' => (object) ($detail['confirmations_30d'] ?? []),
        ];
    }
}
