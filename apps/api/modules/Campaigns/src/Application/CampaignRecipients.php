<?php

declare(strict_types=1);

namespace Modules\Campaigns\Application;

use Generator;
use Illuminate\Support\Facades\DB;
use Modules\Contacts\Application\ContactConsents;
use Modules\Contacts\Domain\ConsentPurpose;

/**
 * The recipients a campaign sent in parts still has to send (`campaigns_pending_recipients`): frozen at the start, in
 * order. A part takes the next ones (take()), re-checking each against the consent rules as they are then (a customer
 * who opted out or was deleted after the start is skipped), and forget() deletes what it took, in the part's
 * transaction. Every method works in the active workspace (row-level security) and keeps memory flat.
 */
final class CampaignRecipients
{
    private const int CHUNK = 1_000;

    public function __construct(private readonly ContactConsents $consents) {}

    /**
     * Stores the rest of a campaign's audience after today's part, numbered from `$after` + 1 (a start in steps, #554,
     * stores a chunk at a time).
     *
     * @param  iterable<list<array{contact_id: string, phone: string}>>  $chunks
     * @return int recipients stored
     */
    public function store(string $workspaceId, string $campaignId, iterable $chunks, int $after = 0): int
    {
        $n = $after;
        foreach ($chunks as $chunk) {
            foreach (array_chunk($chunk, self::CHUNK) as $part) {
                $rows = [];
                foreach ($part as $r) {
                    $rows[] = ['workspace_id' => $workspaceId, 'campaign_id' => $campaignId, 'ordinal' => ++$n, 'contact_id' => $r['contact_id'], 'phone' => $r['phone']];
                }
                DB::table('campaigns_pending_recipients')->insert($rows);
            }
        }

        return $n - $after;
    }

    /**
     * The next recipients, up to `$limit` who may still receive the campaign: their phones, a chunk at a time. Once it
     * has run, `$progress` holds how many rows it went through (`consumed`: sent and skipped) and the last one's
     * `ordinal`, for forget().
     *
     * @param  array{consumed: int, ordinal: int, skipped: int}  $progress
     * @return Generator<int, list<string>>
     */
    public function take(string $campaignId, ConsentPurpose $purpose, int $limit, array &$progress): Generator
    {
        $progress = ['consumed' => 0, 'ordinal' => 0, 'skipped' => 0];
        $sent = 0;
        while ($sent < $limit) {
            $rows = DB::table('campaigns_pending_recipients')->where('campaign_id', $campaignId)->where('ordinal', '>', $progress['ordinal'])
                ->orderBy('ordinal')->limit(self::CHUNK)->get(['ordinal', 'contact_id', 'phone']);
            if ($rows->isEmpty()) {
                return;
            }
            $allowed = $this->consents->allowedAmong(array_values($rows->pluck('contact_id')->map(fn (mixed $id): string => (string) $id)->all()), $purpose);
            $phones = [];
            foreach ($rows as $row) {
                if ($sent >= $limit) {
                    break;
                }
                $progress['consumed']++;
                $progress['ordinal'] = (int) $row->ordinal;
                if (isset($allowed[(string) $row->contact_id])) {
                    $phones[] = (string) $row->phone;
                    $sent++;
                } else {
                    $progress['skipped']++;
                }
            }
            if ($phones !== []) {
                yield $phones;
            }
            if ($rows->count() < self::CHUNK) {
                return;
            }
        }
    }

    /** Deletes the recipients a part went through (ordinal up to `$ordinal`); returns how many. */
    public function forget(string $campaignId, int $ordinal): int
    {
        return $ordinal <= 0 ? 0 : DB::table('campaigns_pending_recipients')->where('campaign_id', $campaignId)->where('ordinal', '<=', $ordinal)->delete();
    }

    /** Deletes every recipient left (the remaining parts are cancelled or stopped); returns how many. */
    public function clear(string $campaignId): int
    {
        return DB::table('campaigns_pending_recipients')->where('campaign_id', $campaignId)->delete();
    }
}
