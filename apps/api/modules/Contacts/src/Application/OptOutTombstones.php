<?php

declare(strict_types=1);

namespace Modules\Contacts\Application;

use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Modules\Contacts\Domain\ConsentChannel;
use Modules\Contacts\Domain\ConsentPurpose;
use Modules\Contacts\Domain\ConsentSource;
use Modules\Contacts\Domain\TombstoneToken;

/**
 * "Do not message" tombstones (owner decision 2026-12-18). Erasing a customer (#293) deletes their contact and consent
 * ledger; an opt-out must outlive it, or re-importing the number would make it reachable again. So before the contact
 * goes, each opt-out it had (the newest entry per channel and purpose is a revocation) is kept as a tombstone: a sealed
 * digest of the workspace and the number (TombstoneToken: unreadable without the tombstone key; the workspace in it
 * keeps two sellers' tombstones of one person unrelated), the purpose, where it came from and the day. Nothing readable.
 *
 * ContactConsents::reapplyTombstones() gives the opt-out back to a contact created again for that number (every path
 * that creates contacts calls it: ContactDirectory::resolve, the CSV import, the consent bulk writes), so everything that
 * reads the ledger (campaign audiences, automations, back-in-stock alerts, welcome and away messages, the public API)
 * skips it, as before the erasure. blocks() answers for a number that has no contact (the public API's utility sends).
 *
 * Keys (TombstoneKeys): the dedicated TOMBSTONE_KEY, never APP_KEY, so an APP_KEY rotation doesn't touch them. A lookup
 * tries the current key, TOMBSTONE_PREVIOUS_KEYS and, while the documented fallback is on, the APP_KEY-derived HMAC of
 * tombstones written before the dedicated key (#588; each lookup matching through it logs a warning, and production
 * alerts while it is on); a match by any but the current key writes a copy under the current one. `trik:tombstones:rekey` moves every tombstone of a previous key to the current one (docs/runbooks/
 * app-key-rotation.md). bury() refuses without a current key in production (TombstoneKeyMissing: the erasure waits);
 * lookups then still match what the other keys sealed. Rows are never updated or deleted by the app (only the re-key
 * command, as the owner, replaces a row); the workspace's deletion removes them (on delete cascade), retention never does.
 */
final class OptOutTombstones
{
    /** Phones per lookup statement. */
    private const int CHUNK = 1000;

    private const string CURRENT = 'current';

    private const string PREVIOUS = 'previous';

    private const string LEGACY = 'legacy';

    public function __construct(private readonly TenantContext $tenant) {}

    /**
     * Keeps a tombstone for every opt-out of the contacts with these phones (a merged contact's opt-outs are its
     * customer's), before an erasure deletes them. A contact who never opted out leaves nothing.
     *
     * @param  list<string>  $phones  digits, wa_id format
     * @return int tombstones written (an existing one is kept as it is)
     *
     * @throws TombstoneKeyMissing in production without TOMBSTONE_KEY, before reading anything
     */
    public function bury(array $phones): int
    {
        $phones = array_values(array_unique(array_diff(array_map('strval', $phones), [ContactDirectory::ERASED_PHONE])));
        if ($phones === []) {
            return 0;
        }
        $workspace = $this->tenant->require();
        $key = TombstoneKeys::current();
        $written = 0;
        foreach (array_chunk($phones, self::CHUNK) as $chunk) {
            $rows = DB::select(
                'select c.phone, k.channel, k.purpose, k.source, (k.created_at at time zone \'UTC\')::date as opted_out_on from contacts_contacts c'
                .' cross join lateral (select distinct on (channel, purpose) channel, purpose, status, source, created_at from contacts_consents'
                .'   where workspace_id = c.workspace_id and contact_id = coalesce(c.merged_into_id, c.id) order by channel, purpose, id desc) k'
                .' where c.workspace_id = ?::uuid and c.phone in ('.implode(', ', array_fill(0, count($chunk), '?')).") and k.status = 'revoked'",
                [$workspace, ...$chunk],
            );
            $insert = [];
            foreach ($rows as $row) {
                $r = (array) $row;
                $insert[] = [
                    'workspace_id' => $workspace,
                    'phone_hash' => TombstoneToken::seal($workspace, (string) $r['phone'], $key),
                    'channel' => (string) $r['channel'],
                    'purpose' => (string) $r['purpose'],
                    'source' => (string) $r['source'],
                    'opted_out_on' => (string) $r['opted_out_on'],
                    'created_at' => now(),
                ];
            }
            if ($insert !== []) {
                $written += DB::table('contacts_optout_tombstones')->insertOrIgnore($insert);
            }
        }

        return $written;
    }

    /**
     * The tombstones of these phones: phone => its opt-outs. A match found under a previous key (or the legacy APP_KEY
     * fallback) is copied under the current one, when there is one.
     *
     * @param  list<string>  $phones  digits, wa_id format
     * @return array<string, list<array{channel: ConsentChannel, purpose: ConsentPurpose, source: ConsentSource, opted_out_on: string}>>
     */
    public function find(array $phones): array
    {
        $phones = array_values(array_unique(array_map('strval', $phones)));
        if ($phones === []) {
            return [];
        }
        $workspace = $this->tenant->require();
        $current = TombstoneKeys::currentOrNull();
        $out = [];
        $legacyMatches = 0;
        foreach (array_chunk($phones, self::CHUNK) as $chunk) {
            $byHash = self::candidates($workspace, $chunk, $current);
            $rows = DB::table('contacts_optout_tombstones')->where('workspace_id', $workspace)->whereIn('phone_hash', array_keys($byHash))
                ->get(['phone_hash', 'channel', 'purpose', 'source', 'opted_out_on']);
            $carry = [];
            foreach ($rows as $row) {
                [$phone, $kind] = $byHash[(string) $row->phone_hash];
                if ($kind === self::LEGACY) {
                    $legacyMatches++;
                }
                $entry = [
                    'channel' => ConsentChannel::from((string) $row->channel),
                    'purpose' => ConsentPurpose::from((string) $row->purpose),
                    'source' => ConsentSource::from((string) $row->source),
                    'opted_out_on' => substr((string) $row->opted_out_on, 0, 10),
                ];
                $out[$phone][$entry['channel']->value.':'.$entry['purpose']->value] = $entry;
                if ($kind !== self::CURRENT && $current !== null) {
                    $carry[] = ['workspace_id' => $workspace, 'phone_hash' => TombstoneToken::seal($workspace, $phone, $current), 'channel' => $entry['channel']->value,
                        'purpose' => $entry['purpose']->value, 'source' => $entry['source']->value, 'opted_out_on' => $entry['opted_out_on'], 'created_at' => now()];
                }
            }
            if ($carry !== []) {
                DB::table('contacts_optout_tombstones')->insertOrIgnore($carry);
            }
        }

        if ($legacyMatches > 0) {
            // the one-time fallback is still doing work: never silent (counts only; the log carries the workspace).
            // Ops turn TOMBSTONE_LEGACY_APP_KEY off once the re-key dry run counts no legacy row; production alerts
            // while it is on (secrets.tombstone_key).
            Log::warning('Opt-out tombstones matched through the legacy APP_KEY fallback (copied under TOMBSTONE_KEY when set).', [
                'tombstone_legacy_matches' => $legacyMatches,
            ]);
        }

        return array_map(array_values(...), $out);
    }

    /**
     * Whether a tombstone forbids this purpose to a number (for a send to a number without a contact). Utility follows
     * ConsentRules: an opt-out of marketing (a stop word) keeps a customer out of utility messages too.
     */
    public function blocks(string $digits, ConsentPurpose $purpose, ConsentChannel $channel = ConsentChannel::WhatsApp): bool
    {
        foreach ($this->find([$digits])[$digits] ?? [] as $entry) {
            if ($entry['channel'] === $channel && ($purpose === ConsentPurpose::Utility || $entry['purpose'] === $purpose)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Every hash a tombstone of these numbers may have in the active workspace (current key, previous keys, the legacy
     * fallback), for a caller that looks them up within its own statement (ContactDirectory::resolve); find() does the
     * rest.
     *
     * @param  list<string>  $phones  digits, wa_id format
     * @return array<string, string> hash => phone
     */
    public function hashesOf(array $phones): array
    {
        return array_map(fn (array $c): string => $c[0], self::candidates($this->tenant->require(), array_map('strval', $phones), TombstoneKeys::currentOrNull()));
    }

    /**
     * The tombstone hash of a number in the active workspace, under the current key.
     *
     * @throws TombstoneKeyMissing
     */
    public function hash(string $digits): string
    {
        return TombstoneToken::seal($this->tenant->require(), $digits, TombstoneKeys::current());
    }

    /**
     * @param  list<string>  $phones
     * @return array<string, array{0: string, 1: 'current'|'previous'|'legacy'}> hash => [phone, which key sealed it]
     */
    private static function candidates(string $workspace, array $phones, ?string $current): array
    {
        $previous = TombstoneKeys::previous();
        $legacy = TombstoneKeys::legacy();
        $out = [];
        foreach ($phones as $phone) {
            foreach ($legacy as $secret) {
                $out[TombstoneToken::legacy($workspace, $phone, $secret)] = [$phone, self::LEGACY];
            }
            foreach ($previous as $key) {
                $out[TombstoneToken::seal($workspace, $phone, $key)] = [$phone, self::PREVIOUS];
            }
            if ($current !== null) {
                $out[TombstoneToken::seal($workspace, $phone, $current)] = [$phone, self::CURRENT];
            }
        }

        return $out;
    }
}
