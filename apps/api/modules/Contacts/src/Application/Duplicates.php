<?php

declare(strict_types=1);

namespace Modules\Contacts\Application;

use App\Support\Http\Problem;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Contacts\Domain\PhoneKey;
use Modules\Contacts\Infrastructure\Models\Contact;
use stdClass;

/**
 * Duplicate detection (#273, #236: the same customer across numbers and channels). Three signals, each a group of
 * contacts sharing one key (merged contacts left out):
 *  - `phone`: the same national number (Domain\PhoneKey: `+20`, `0020`, `0` and bare forms of one number), score 60;
 *  - `email`: the same address, case aside, score 50;
 *  - `name`: the same name once folded like the inbox search (Arabic letter forms, diacritics, case), at least two words,
 *    shared by at most `contacts.merge.name_group_max` (5) contacts (a common name is no evidence), score 30.
 * A pair's score is the sum (at most 100). The scan (a queued job, ScanDuplicates) writes the pairs to
 * contacts_duplicates: open ones are refreshed, ones no longer found are dropped, dismissed ones are never suggested
 * again. `forContact()` finds one customer's candidates live with indexed lookups (the profile's "possible duplicates").
 */
final class Duplicates
{
    private const array SCORES = ['phone' => 60, 'email' => 50, 'name' => 30];

    public function __construct(private readonly TenantContext $tenant) {}

    /** Scans the active workspace. Returns the open pairs written. */
    public function scan(): int
    {
        $ws = $this->tenant->require();
        $cc = self::countryCode();
        $groupMax = max(2, (int) config('contacts.merge.name_group_max', 5));
        $groups = DB::select(<<<'SQL'
            with c as materialized (
                select id, nullif(lower(email), '') as email,
                    case when btrim(coalesce(name, '')) like '% %' and length(name) >= 5 then btrim(regexp_replace(trik_search_normalize(name), '\s+', ' ', 'g')) end as name,
                    case when phone ~ ('^(00)?' || ?::text || '[1-9][0-9]{7,}$') then regexp_replace(phone, '^(00)?' || ?::text, '')
                         when phone ~ '^00[1-9]' then substr(phone, 3)
                         when phone ~ '^0[1-9][0-9]{7,}$' then substr(phone, 2)
                         else phone end as key
                from contacts_contacts where workspace_id = ?::uuid and merged_into_id is null
            )
            select 'phone' as reason, array_agg(id order by id)::text as ids from c group by key having count(*) between 2 and 10
            union all
            select 'email', array_agg(id order by id)::text from c where email is not null group by email having count(*) between 2 and 10
            union all
            select 'name', array_agg(id order by id)::text from c where name is not null group by name having count(*) between 2 and ?
            SQL, [$cc, $cc, $ws, $groupMax]);

        $pairs = [];
        foreach ($groups as $group) {
            $ids = array_values(array_filter(explode(',', trim((string) $group->ids, '{}')), fn (string $id): bool => Str::isUuid($id)));
            sort($ids);
            for ($i = 0; $i < count($ids); $i++) {
                for ($j = $i + 1; $j < count($ids); $j++) {
                    $pairs[$ids[$i].'|'.$ids[$j]][(string) $group->reason] = true;
                }
            }
        }
        uasort($pairs, fn (array $a, array $b): int => self::score($b) <=> self::score($a));
        $pairs = array_slice($pairs, 0, max(1, (int) config('contacts.merge.max_pairs', 5000)), true);

        return DB::transaction(function () use ($pairs, $ws): int {
            $started = (string) DB::selectOne('select now()::text as t')->t;
            foreach (array_chunk($pairs, 500, true) as $chunk) {
                $values = [];
                $bindings = [];
                foreach ($chunk as $key => $reasons) {
                    [$a, $b] = explode('|', (string) $key);
                    $values[] = '(?::uuid, ?::uuid, ?::uuid, ?::uuid, ?::jsonb, ?, now())';
                    array_push($bindings, (string) Str::uuid7(), $ws, $a, $b, json_encode(array_keys($reasons), JSON_THROW_ON_ERROR), self::score($reasons));
                }
                DB::statement(
                    'insert into contacts_duplicates (id, workspace_id, contact_a, contact_b, reasons, score, found_at) values '.implode(', ', $values)
                    .' on conflict (workspace_id, contact_a, contact_b) do update set reasons = excluded.reasons, score = excluded.score, found_at = now()'
                    ." where contacts_duplicates.status = 'open'",
                    $bindings,
                );
            }
            // open pairs this scan no longer finds (a number or a name changed since)
            DB::delete("delete from contacts_duplicates where workspace_id = ?::uuid and status = 'open' and found_at < ?::timestamptz", [$ws, $started]);

            DB::statement('insert into contacts_duplicate_scans (workspace_id, scanned_at, customers)'
                .' select ?::uuid, now(), count(*) from contacts_contacts where workspace_id = ?::uuid and merged_into_id is null'
                .' on conflict (workspace_id) do update set scanned_at = excluded.scanned_at, customers = excluded.customers', [$ws, $ws]);

            return (int) DB::selectOne("select count(*) as n from contacts_duplicates where workspace_id = ?::uuid and status = 'open'", [$ws])->n;
        });
    }

    /**
     * The workspaces of a shard whose customers changed since their last scan (or were never scanned), longest ago first.
     * Ids only, on the shard's owner connection. A change within ten minutes of the scan counts as one after it: a
     * customer saved while the scan ran, in a transaction it could not see yet.
     *
     * @return list<string>
     */
    public function due(ConnectionInterface $shard): array
    {
        return array_map(fn (object $row): string => (string) ($row->id ?? ''), array_values($shard->select(<<<'SQL'
            select w.id from workspaces w
              left join contacts_duplicate_scans s on s.workspace_id = w.id
             where w.suspended_at is null
               and exists (select 1 from contacts_contacts c where c.workspace_id = w.id and c.merged_into_id is null
                            and (s.scanned_at is null or c.updated_at >= s.scanned_at - interval '10 minutes'))
             order by s.scanned_at nulls first, w.id
            SQL)));
    }

    /**
     * The numbers of the duplicates page (W63): pairs per tab, and when the customers were last scanned (null: never, or
     * not since this is recorded).
     *
     * @return array{totals: array{open: int, merged: int, dismissed: int}, last_scan: array{at: string, customers: int}|null}
     */
    public function overview(): array
    {
        $ws = $this->tenant->require();
        $totals = ['open' => 0, 'merged' => 0, 'dismissed' => 0];
        foreach (DB::table('contacts_duplicates')->where('workspace_id', $ws)->groupBy('status')->selectRaw('status, count(*) as n')->get() as $r) {
            if (array_key_exists((string) $r->status, $totals)) {
                $totals[(string) $r->status] = (int) $r->n;
            }
        }
        $scan = DB::table('contacts_duplicate_scans')->where('workspace_id', $ws)->first(['scanned_at', 'customers']);

        return ['totals' => $totals, 'last_scan' => $scan === null ? null : ['at' => (string) CrmPresenter::at($scan->scanned_at), 'customers' => (int) $scan->customers]];
    }

    /** The team says a suggested pair is two different people: it is never suggested again. */
    public function dismiss(string $pairId, ?string $actorId): void
    {
        $updated = Str::isUuid($pairId) ? DB::update(
            "update contacts_duplicates set status = 'dismissed', decided_by = ?, decided_at = now() where workspace_id = ?::uuid and id = ?::uuid and status = 'open'",
            [$actorId, $this->tenant->require(), $pairId],
        ) : 0;
        if ($updated === 0 && ! (Str::isUuid($pairId) && DB::table('contacts_duplicates')->where('id', $pairId)->exists())) {
            throw Problem::notFound('duplicate-not-found', 'No such suggestion in this workspace.');
        }
    }

    /**
     * One customer's possible duplicates now: other contacts with the same national number, the same email or the same
     * folded name (two words or more). Indexed lookups (phone forms on the unique index, the email index, the name
     * search function), at most 20.
     *
     * @return list<array{contact_id: string, reasons: list<string>, score: int}>
     */
    public function forContact(Contact $contact): array
    {
        $found = [];
        $variants = array_values(array_filter(PhoneKey::variants($contact->phone, self::countryCode()), fn (string $p): bool => $p !== $contact->phone));
        if ($variants !== []) {
            foreach (Contact::query()->whereIn('phone', $variants)->pluck('id') as $id) {
                $found[(string) $id]['phone'] = true;
            }
        }
        if ($contact->email !== null && $contact->email !== '') {
            foreach (Contact::query()->whereRaw('lower(email) = lower(?)', [$contact->email])->whereKeyNot($contact->id)->limit(20)->pluck('id') as $id) {
                $found[(string) $id]['email'] = true;
            }
        }
        $name = trim((string) $contact->name);
        if (str_contains($name, ' ') && mb_strlen($name) >= 5) {
            $ids = array_map(fn (stdClass $r): string => (string) $r->id, DB::select('select id from contacts_search_names(?, ?) as id', [$name, 50]));
            $same = $ids === [] ? [] : DB::select(
                'select id from contacts_contacts where workspace_id = ?::uuid and id = any(?::uuid[]) and id <> ?::uuid and merged_into_id is null'
                .' and btrim(regexp_replace(trik_search_normalize(name), \'\s+\', \' \', \'g\')) = btrim(regexp_replace(trik_search_normalize(?), \'\s+\', \' \', \'g\'))',
                [$this->tenant->require(), '{'.implode(',', array_filter($ids, fn (string $id): bool => Str::isUuid($id))).'}', $contact->id, $name],
            );
            foreach ($same as $row) {
                $found[(string) $row->id]['name'] = true;
            }
        }
        unset($found[$contact->id]);
        $out = [];
        foreach ($found as $id => $reasons) {
            $out[] = ['contact_id' => $id, 'reasons' => array_keys($reasons), 'score' => self::score($reasons)];
        }
        usort($out, fn (array $a, array $b): int => $b['score'] <=> $a['score'] ?: strcmp($a['contact_id'], $b['contact_id']));

        return array_slice($out, 0, 20);
    }

    /** @param array<string, true> $reasons */
    private static function score(array $reasons): int
    {
        return min(100, array_sum(array_intersect_key(self::SCORES, $reasons)));
    }

    private static function countryCode(): string
    {
        $cc = preg_replace('/\D+/', '', (string) config('whatsapp.default_country_code', '20')) ?? '';

        return $cc === '' ? '20' : $cc;
    }
}
