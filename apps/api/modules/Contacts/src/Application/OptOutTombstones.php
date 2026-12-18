<?php

declare(strict_types=1);

namespace Modules\Contacts\Application;

use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Modules\Contacts\Domain\ConsentChannel;
use Modules\Contacts\Domain\ConsentPurpose;
use Modules\Contacts\Domain\ConsentSource;

/**
 * "Do not message" tombstones (owner decision 2026-12-18). Erasing a customer (#293) deletes their contact and consent
 * ledger; an opt-out must outlive it, or re-importing the number would make it reachable again. So before the contact
 * goes, each opt-out it had (the newest entry per channel and purpose is a revocation) is kept as a tombstone: a keyed
 * one-way hash of the number, the purpose, where it came from and the day. Nothing readable: the hash is an HMAC-SHA256
 * of the workspace and the number under a secret derived from the app key (a plain hash of a phone number is reversed
 * by trying every number; the workspace in the message keeps two sellers' tombstones of one person unrelated).
 *
 * ContactConsents::reapplyTombstones() gives the opt-out back to a contact created again for that number (every path
 * that creates contacts calls it: ContactDirectory::resolve, the CSV import, the consent bulk writes), so everything that
 * reads the ledger (campaign audiences, automations, back-in-stock alerts, welcome and away messages, the public API)
 * skips it, as before the erasure. blocks() answers for a number that has no contact (the public API's utility sends).
 *
 * After an APP_KEY rotation the previous keys (APP_PREVIOUS_KEYS) still find a tombstone; a match by an old key writes a
 * copy under the current key, so keep the previous keys until every tombstone has been met once, or accept that an
 * unmet one is lost (docs/runbooks/app-key-rotation.md). Rows are never updated or deleted by the app; the workspace's
 * deletion removes them (on delete cascade), retention never does.
 */
final class OptOutTombstones
{
    /** Phones per lookup statement. */
    private const int CHUNK = 1000;

    public function __construct(private readonly TenantContext $tenant) {}

    /**
     * Keeps a tombstone for every opt-out of the contacts with these phones (a merged contact's opt-outs are its
     * customer's), before an erasure deletes them. A contact who never opted out leaves nothing.
     *
     * @param  list<string>  $phones  digits, wa_id format
     * @return int tombstones written (an existing one is kept as it is)
     */
    public function bury(array $phones): int
    {
        $phones = array_values(array_unique(array_diff(array_map('strval', $phones), [ContactDirectory::ERASED_PHONE])));
        if ($phones === []) {
            return 0;
        }
        $workspace = $this->tenant->require();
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
                    'phone_hash' => $this->hash((string) $r['phone']),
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
     * The tombstones of these phones: phone => its opt-outs. A match found under a previous app key is copied under the
     * current one.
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
        $keys = self::keys();
        $out = [];
        foreach (array_chunk($phones, self::CHUNK) as $chunk) {
            $byHash = [];
            foreach ($chunk as $phone) {
                foreach ($keys as $i => $key) {
                    $byHash[self::digest($workspace, $phone, $key)] = [$phone, $i];
                }
            }
            $rows = DB::table('contacts_optout_tombstones')->where('workspace_id', $workspace)->whereIn('phone_hash', array_keys($byHash))
                ->get(['phone_hash', 'channel', 'purpose', 'source', 'opted_out_on']);
            $carry = [];
            foreach ($rows as $row) {
                [$phone, $keyIndex] = $byHash[(string) $row->phone_hash];
                $entry = [
                    'channel' => ConsentChannel::from((string) $row->channel),
                    'purpose' => ConsentPurpose::from((string) $row->purpose),
                    'source' => ConsentSource::from((string) $row->source),
                    'opted_out_on' => substr((string) $row->opted_out_on, 0, 10),
                ];
                $out[$phone][$entry['channel']->value.':'.$entry['purpose']->value] = $entry;
                if ($keyIndex > 0) {
                    $carry[] = ['workspace_id' => $workspace, 'phone_hash' => self::digest($workspace, $phone, $keys[0]), 'channel' => $entry['channel']->value,
                        'purpose' => $entry['purpose']->value, 'source' => $entry['source']->value, 'opted_out_on' => $entry['opted_out_on'], 'created_at' => now()];
                }
            }
            if ($carry !== []) {
                DB::table('contacts_optout_tombstones')->insertOrIgnore($carry);
            }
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
     * Every hash a tombstone of these numbers may have in the active workspace (one per app key, current and previous),
     * for a caller that looks them up within its own statement (ContactDirectory::resolve); find() does the rest.
     *
     * @param  list<string>  $phones  digits, wa_id format
     * @return array<string, string> hash => phone
     */
    public function hashesOf(array $phones): array
    {
        $workspace = $this->tenant->require();
        $out = [];
        foreach (self::keys() as $key) {
            foreach ($phones as $phone) {
                $out[self::digest($workspace, $phone, $key)] = $phone;
            }
        }

        return $out;
    }

    /** The tombstone hash of a number in the active workspace, under the current app key. */
    public function hash(string $digits): string
    {
        return self::digest($this->tenant->require(), $digits, self::keys()[0]);
    }

    private static function digest(string $workspaceId, string $digits, string $secret): string
    {
        return hash_hmac('sha256', 'optout|'.$workspaceId.'|'.$digits, $secret);
    }

    /**
     * The secrets: one per app key, the current one first. Derived (HMAC of a fixed label), so the app key itself is
     * never the HMAC key of anything stored.
     *
     * @return non-empty-list<string>
     */
    private static function keys(): array
    {
        $keys = [(string) config('app.key')];
        foreach ((array) config('app.previous_keys', []) as $previous) {
            if (is_string($previous) && $previous !== '') {
                $keys[] = $previous;
            }
        }

        return array_values(array_map(fn (string $key): string => hash_hmac('sha256', 'trik:contacts:optout-tombstone:v1', $key, true), array_unique($keys)));
    }
}
