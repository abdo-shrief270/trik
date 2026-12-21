<?php

declare(strict_types=1);

namespace Modules\Contacts\Infrastructure\Console;

use App\Support\Sharding\Shards;
use Illuminate\Console\Command;
use Illuminate\Database\Connection;
use Modules\Contacts\Application\TombstoneKeyMissing;
use Modules\Contacts\Application\TombstoneKeys;
use Modules\Contacts\Domain\TombstoneToken;
use stdClass;

/**
 * Tombstone key rotation (docs/runbooks/app-key-rotation.md, "Tombstone key"): every "do not message" tombstone sealed
 * with one of TOMBSTONE_PREVIOUS_KEYS is sealed again with TOMBSTONE_KEY (TombstoneToken::reseal: no phone number
 * needed), so the previous key can then be removed.
 *
 *  - Each shard's owner connection (the app role can't update or delete a tombstone), every workspace, keyset batches
 *    by primary key; each batch is one transaction of two set-based statements (#589): the new rows are inserted
 *    (`on conflict do nothing`: a lookup may have copied one already) and the old ones deleted.
 *  - Idempotent and resumable: a row the current key opens is left alone.
 *  - A row no configured key opens is counted, never touched: a tombstone written before the dedicated key (#588,
 *    matched through the legacy APP_KEY fallback while `contacts.tombstones.legacy_app_key` is on; it can't be moved
 *    without the number), or one sealed with a key already dropped.
 *  - Prints counts only, never a key or a token.
 */
final class RekeyTombstonesCommand extends Command
{
    protected $signature = 'trik:tombstones:rekey
        {--batch=1000 : Rows per batch (one transaction each)}
        {--dry-run : Count what would change; write nothing}';

    protected $description = 'Re-seal "do not message" tombstones written with a previous TOMBSTONE_KEY (TOMBSTONE_PREVIOUS_KEYS) with TOMBSTONE_KEY';

    public function handle(Shards $shards): int
    {
        $batch = filter_var($this->option('batch'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 10000]]);
        if ($batch === false) {
            $this->components->error('--batch must be a number from 1 to 10000.');

            return self::INVALID;
        }
        try {
            $current = TombstoneKeys::current();
        } catch (TombstoneKeyMissing $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }
        $previous = TombstoneKeys::previous();
        if ($previous === []) {
            $this->components->warn('TOMBSTONE_PREVIOUS_KEYS is empty: nothing can be re-keyed, only checked against TOMBSTONE_KEY.');
        }
        $dry = (bool) $this->option('dry-run');

        $rows = [];
        $other = 0;
        foreach ($shards->eachOwner(fn (Connection $db, int $id): array => ['id' => $id, ...$this->rekey($db, $batch, $dry, $current, $previous)]) as $counts) {
            $rows[] = [$counts['id'], $counts['rows'], $counts['current'], $counts['rekeyed'], $counts['other']];
            $other += $counts['other'];
        }
        $this->table(['Shard', 'Tombstones', 'Already current', $dry ? 'Would re-key' : 'Re-keyed', 'No configured key'], $rows);

        if ($other > 0) {
            $this->components->warn("{$other} tombstone(s) no tombstone key opens: written before TOMBSTONE_KEY (matched through the APP_KEY fallback while "
                .'TOMBSTONE_LEGACY_APP_KEY is on), or sealed with a key already removed. Left as they are.');
        } else {
            $this->components->info('No legacy tombstone: TOMBSTONE_LEGACY_APP_KEY can be turned off.');
        }
        $this->components->info($dry ? 'Dry run: nothing was written.' : 'Every tombstone a configured key opens is now sealed with TOMBSTONE_KEY.');

        return self::SUCCESS;
    }

    /**
     * @param  list<string>  $previous
     * @return array{rows: int, current: int, rekeyed: int, other: int}
     */
    private function rekey(Connection $db, int $batch, bool $dry, string $current, array $previous): array
    {
        $counts = ['rows' => 0, 'current' => 0, 'rekeyed' => 0, 'other' => 0];
        $after = null;
        // the rows this run wrote, in the workspace being read: further on in the key order, not to be counted again
        $fresh = [];
        $freshWorkspace = null;
        do {
            $page = $db->table('contacts_optout_tombstones')
                ->select(['workspace_id', 'phone_hash', 'channel', 'purpose', 'source', 'opted_out_on', 'created_at'])
                ->when($after !== null, fn ($q) => $q->whereRaw('(workspace_id, phone_hash, channel, purpose) > (?::uuid, ?, ?, ?)', $after ?? []))
                ->orderBy('workspace_id')->orderBy('phone_hash')->orderBy('channel')->orderBy('purpose')
                ->limit($batch)
                ->get();

            /** @var list<array{0: stdClass, 1: string}> $moves */
            $moves = [];
            foreach ($page as $row) {
                /** @var stdClass $row */
                $ws = (string) $row->workspace_id;
                $token = (string) $row->phone_hash;
                if ($ws !== $freshWorkspace) {
                    [$fresh, $freshWorkspace] = [[], $ws];
                }
                if (isset($fresh[$token])) {
                    continue;
                }
                $counts['rows']++;
                if (TombstoneToken::open($ws, $token, $current) !== null) {
                    $counts['current']++;

                    continue;
                }
                $resealed = null;
                foreach ($previous as $key) {
                    $resealed = TombstoneToken::reseal($ws, $token, $key, $current);
                    if ($resealed !== null) {
                        break;
                    }
                }
                if ($resealed === null) {
                    $counts['other']++;

                    continue;
                }
                $counts['rekeyed']++;
                $moves[] = [$row, $resealed];
                $fresh[$resealed] = true;
            }

            if (! $dry && $moves !== []) {
                // set-based: one insert and one delete for the whole batch, in one transaction. phone_hash is char(64), as
                // the column: compared as text, the delete couldn't use the primary key and read the whole table per batch
                $db->transaction(function () use ($db, $moves): void {
                    $db->insert(
                        'insert into contacts_optout_tombstones (workspace_id, phone_hash, channel, purpose, source, opted_out_on, created_at)'
                        .' select m.workspace_id, m.phone_hash, m.channel, m.purpose, m.source, m.opted_out_on, m.created_at'
                        .' from jsonb_to_recordset(?::jsonb) as m (workspace_id uuid, phone_hash char(64), channel text, purpose text, source text, opted_out_on date, created_at timestamptz)'
                        .' on conflict do nothing',
                        [json_encode(array_map(fn (array $move): array => [
                            'workspace_id' => (string) $move[0]->workspace_id, 'phone_hash' => $move[1], 'channel' => (string) $move[0]->channel,
                            'purpose' => (string) $move[0]->purpose, 'source' => (string) $move[0]->source,
                            'opted_out_on' => substr((string) $move[0]->opted_out_on, 0, 10), 'created_at' => (string) $move[0]->created_at,
                        ], $moves), JSON_THROW_ON_ERROR)],
                    );
                    $db->delete(
                        'delete from contacts_optout_tombstones t using jsonb_to_recordset(?::jsonb) as m (workspace_id uuid, phone_hash char(64), channel text, purpose text)'
                        .' where t.workspace_id = m.workspace_id and t.phone_hash = m.phone_hash and t.channel = m.channel and t.purpose = m.purpose',
                        [json_encode(array_map(fn (array $move): array => [
                            'workspace_id' => (string) $move[0]->workspace_id, 'phone_hash' => (string) $move[0]->phone_hash,
                            'channel' => (string) $move[0]->channel, 'purpose' => (string) $move[0]->purpose,
                        ], $moves), JSON_THROW_ON_ERROR)],
                    );
                });
            }

            $last = $page->last();
            $after = $last instanceof stdClass ? [(string) $last->workspace_id, (string) $last->phone_hash, (string) $last->channel, (string) $last->purpose] : null;
        } while ($page->count() === $batch);

        return $counts;
    }
}
