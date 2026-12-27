<?php

declare(strict_types=1);

namespace Modules\Contacts\Application;

use App\Support\Tenancy\TenantContext;
use Generator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Modules\Contacts\Domain\ConsentChannel;
use Modules\Contacts\Domain\ConsentPurpose;
use Modules\Contacts\Domain\ConsentRules;
use Modules\Contacts\Domain\ConsentSource;
use Modules\Contacts\Domain\ConsentStatus;
use Modules\Contacts\Infrastructure\Models\Contact;

/**
 * The consent ledger (#76), for other modules and the consent API. Every method works in the active workspace.
 *
 * The ledger is append-only: a change adds an entry, and only when it changes the current state (the newest entry),
 * so repeating a grant or a revocation writes nothing. Grants need the seller's attestation that they hold the
 * customer's opt-in. Who may receive what is ConsentRules (marketing: opted in; utility: everyone except opt-outs).
 */
final class ContactConsents
{
    public const AUDIENCE_CHUNK = 1000;

    /** Phones per statement in the bulk writes. */
    private const BULK_CHUNK = 1000;

    private const FIRST_ID = '00000000-0000-0000-0000-000000000000';

    public function __construct(private readonly TenantContext $tenant, private readonly OptOutTombstones $tombstones) {}

    /**
     * A contact's current state for every purpose on the channel (one query).
     *
     * @return array<value-of<ConsentPurpose>, ConsentState>
     */
    public function current(string $contactId, ConsentChannel $channel = ConsentChannel::WhatsApp): array
    {
        $rows = DB::select(
            'select distinct on (purpose) purpose, status, source, attested, actor_id, created_at from contacts_consents'
            .' where workspace_id = ?::uuid and channel = ? and contact_id = ?::uuid order by purpose, id desc',
            [$this->tenant->require(), $channel->value, $contactId],
        );

        $out = [];
        foreach (ConsentPurpose::cases() as $purpose) {
            $out[$purpose->value] = new ConsentState($channel, $purpose, ConsentStatus::None);
        }
        foreach ($rows as $row) {
            $purpose = ConsentPurpose::from((string) $row->purpose);
            $out[$purpose->value] = new ConsentState(
                $channel,
                $purpose,
                ConsentStatus::from((string) $row->status),
                ConsentSource::from((string) $row->source),
                (bool) $row->attested,
                $row->actor_id === null ? null : (string) $row->actor_id,
                Carbon::parse((string) $row->created_at),
            );
        }

        return $out;
    }

    /** May this contact receive a message for this purpose (ConsentRules)? */
    public function mayReceive(string $contactId, ConsentPurpose $purpose, ConsentChannel $channel = ConsentChannel::WhatsApp): bool
    {
        $state = $this->current($contactId, $channel);

        return ConsentRules::mayReceive($purpose, $state['marketing']->status, $state['utility']->status);
    }

    /**
     * Records the contact's opt-in. The seller attests they hold it (`$attested` must be true).
     *
     * @return bool true when the state changed (false: already granted, nothing written)
     */
    public function grant(string $contactId, ConsentPurpose $purpose, ConsentSource $source, ?string $actorId, bool $attested, ConsentChannel $channel = ConsentChannel::WhatsApp): bool
    {
        if (! $attested) {
            throw new InvalidArgumentException('A grant needs the seller to attest the customer opted in.');
        }
        if ($source === ConsentSource::StopWord) {
            throw new InvalidArgumentException('A stop word only ever revokes consent.');
        }

        return $this->append($contactId, $channel, $purpose, ConsentStatus::Granted, $source, true, $actorId);
    }

    /** @return bool true when the state changed (false: already revoked, nothing written) */
    public function revoke(string $contactId, ConsentPurpose $purpose, ConsentSource $source, ?string $actorId, ConsentChannel $channel = ConsentChannel::WhatsApp): bool
    {
        return $this->append($contactId, $channel, $purpose, ConsentStatus::Revoked, $source, false, $actorId);
    }

    /**
     * Revokes consent for these phones (digits, wa_id format), creating the contacts that don't exist yet: one
     * statement per 1,000 phones, whatever their state. Phones already revoked are left alone. A contact created here
     * for an erased customer's number gets their other opt-outs back too (OptOutTombstones), unless `$tombstones` is
     * false: a stop word revokes every purpose at once, so a tombstone could add nothing (and the webhook drain's
     * stop-word path keeps one statement per purpose).
     *
     * @param  list<string>  $phones
     * @return int entries written
     */
    public function revokePhones(array $phones, ConsentPurpose $purpose, ConsentSource $source, ?string $actorId = null, ConsentChannel $channel = ConsentChannel::WhatsApp, bool $tombstones = true): int
    {
        if ($tombstones) {
            $this->reapplyToNew($phones);
        }

        return $this->writeRevocations($phones, $purpose, $source, $actorId, $channel);
    }

    /**
     * Gives the opt-outs of erased customers back to the contacts of these numbers (OptOutTombstones, owner decision
     * 2026-12-18): for contacts just created (ContactDirectory::resolve, the CSV import). One indexed lookup; nothing is
     * written when no number has a tombstone. Each opt-out comes back as a revocation with its original source and no
     * actor.
     *
     * @param  list<string>  $phones  digits, wa_id format
     * @return int entries written
     */
    public function reapplyTombstones(array $phones): int
    {
        return $phones === [] ? 0 : $this->writeTombstoned($this->tombstones->find($phones));
    }

    /**
     * reapplyTombstones() for the numbers among these that have no contact yet (a bulk write is about to create them):
     * a contact that exists keeps its ledger (a team member may have granted consent again since).
     *
     * @param  list<string>  $phones
     */
    private function reapplyToNew(array $phones): void
    {
        $found = $this->tombstones->find($phones);
        if ($found === []) {
            return;
        }
        $known = array_map('strval', Contact::withMerged()->whereIn('phone', array_map('strval', array_keys($found)))->pluck('phone')->all());
        $this->writeTombstoned(array_diff_key($found, array_flip($known)));
    }

    /** @param array<array-key, list<array{channel: ConsentChannel, purpose: ConsentPurpose, source: ConsentSource, opted_out_on: string}>> $found */
    private function writeTombstoned(array $found): int
    {
        $groups = [];
        foreach ($found as $phone => $entries) {
            foreach ($entries as $e) {
                $groups[$e['channel']->value.'|'.$e['purpose']->value.'|'.$e['source']->value][] = (string) $phone;
            }
        }
        $written = 0;
        foreach ($groups as $key => $phones) {
            [$channel, $purpose, $source] = explode('|', (string) $key);
            $written += $this->writeRevocations($phones, ConsentPurpose::from($purpose), ConsentSource::from($source), null, ConsentChannel::from($channel));
        }

        return $written;
    }

    /**
     * revokePhones() without the tombstones: one statement per 1,000 phones.
     *
     * @param  list<string>  $phones
     */
    private function writeRevocations(array $phones, ConsentPurpose $purpose, ConsentSource $source, ?string $actorId, ConsentChannel $channel): int
    {
        $written = 0;
        foreach (array_chunk(array_values(array_unique($phones)), self::BULK_CHUNK) as $chunk) {
            [$cte, $bindings] = $this->contactsFor($chunk);
            $row = DB::selectOne(
                $cte.$this->latestOfBatch($channel, $purpose, false).','
                .' ins as (insert into contacts_consents (id, workspace_id, contact_id, channel, purpose, status, source, attested, actor_id, created_at)'
                .' select uuidv7(), ?::uuid, id, ?, ?, ?, ?, false, ?::uuid, now() from latest where status is distinct from ? returning 1)'
                .' select count(*) as n from ins',
                [...$bindings, $this->tenant->require(), $this->tenant->require(), $channel->value, $purpose->value, ConsentStatus::Revoked->value, $source->value, $actorId, ConsentStatus::Revoked->value],
            );
            $written += (int) ($row->n ?? 0);
        }

        return $written;
    }

    /**
     * Grants consent for these phones (an import), creating the contacts that don't exist yet: one statement per
     * 1,000 phones. Never grants again where consent was revoked (the customer said stop, or the team revoked it):
     * only a team member can, one contact at a time. For utility, a marketing opt-out with no utility choice counts
     * as an opt-out too (ConsentRules keeps such a contact out of utility sends; an import must not let them back in).
     *
     * @param  list<string>  $phones  digits, wa_id format
     */
    public function grantPhones(array $phones, ConsentPurpose $purpose, ConsentSource $source, ?string $actorId, bool $attested, ConsentChannel $channel = ConsentChannel::WhatsApp): ConsentImportResult
    {
        if (! $attested) {
            throw new InvalidArgumentException('A grant needs the seller to attest the customers opted in.');
        }
        if ($source === ConsentSource::StopWord) {
            throw new InvalidArgumentException('A stop word only ever revokes consent.');
        }

        // an erased customer's number that comes back (an import) comes back opted out: before the grant, which then
        // counts it as opted out
        $this->reapplyToNew($phones);

        // utility: a marketing opt-out (a stop word) with no utility choice is an opt-out (ConsentRules)
        $utility = $purpose === ConsentPurpose::Utility;
        $optedOut = $utility ? "status = 'revoked' or (status is null and marketing = 'revoked')" : "status = 'revoked'";

        $result = new ConsentImportResult;
        foreach (array_chunk(array_values(array_unique($phones)), self::BULK_CHUNK) as $chunk) {
            [$cte, $bindings] = $this->contactsFor($chunk);
            $row = DB::selectOne(
                $cte.$this->latestOfBatch($channel, $purpose, $utility).','
                .' ins as (insert into contacts_consents (id, workspace_id, contact_id, channel, purpose, status, source, attested, actor_id, created_at)'
                ." select uuidv7(), ?::uuid, id, ?, ?, ?, ?, true, ?::uuid, now() from latest where status is null and ({$optedOut}) is not true returning 1)"
                .' select (select count(*) from ins) as granted,'
                ." count(*) filter (where status = 'granted') as already, count(*) filter (where {$optedOut}) as opted_out from latest",
                [...$bindings, $this->tenant->require(), $this->tenant->require(), $channel->value, $purpose->value, ConsentStatus::Granted->value, $source->value, $actorId],
            );
            $result = $result->plus(new ConsentImportResult((int) ($row->granted ?? 0), (int) ($row->already ?? 0), (int) ($row->opted_out ?? 0)));
        }

        return $result;
    }

    /**
     * The contacts that may receive a message for this purpose (ConsentRules), streamed in chunks: one query per
     * chunk, memory flat whatever the audience size. Iterate it inside the workspace (each chunk is read when asked
     * for). Revoked, blocked (#72) and merged (#273) contacts are never in it; with a segment (#124) only its members are. Order: unspecified (stable for one run).
     *
     * Each query works on one page (materialized, at most $chunk rows) and reaches the other table through an array
     * of ids, so a chunk costs at most one pass over each table even when the planner's statistics are stale (a big
     * import that autovacuum hasn't analysed yet): a stale plan can't turn into a nested loop over 100,000 rows.
     * Utility chunks may hold fewer than $chunk contacts (opt-outs are dropped from each page); empty ones are skipped.
     *
     * @return Generator<int, list<array{contact_id: string, phone: string}>>
     */
    public function audience(ConsentPurpose $purpose, int $chunk = self::AUDIENCE_CHUNK, ConsentChannel $channel = ConsentChannel::WhatsApp, ?string $segmentId = null): Generator
    {
        $after = null;
        do {
            ['members' => $members, 'next' => $after] = $this->audiencePage($purpose, $after, $chunk, $channel, $segmentId);
            if ($members !== []) {
                yield $members;
            }
        } while ($after !== null);
    }

    /**
     * One page of audience(): the members after the cursor `$after` (null: from the start) and the cursor of the next
     * page (null: this was the last). The cursor is an opaque string (a contact id or a phone), stable across
     * transactions, so a caller can read the audience a page per transaction (StartCampaign's preparation, #554).
     *
     * @return array{members: list<array{contact_id: string, phone: string}>, next: string|null}
     */
    public function audiencePage(ConsentPurpose $purpose, ?string $after, int $chunk = self::AUDIENCE_CHUNK, ConsentChannel $channel = ConsentChannel::WhatsApp, ?string $segmentId = null): array
    {
        $chunk = max(1, min(10_000, $chunk));
        $workspace = $this->tenant->require();
        $after ??= $purpose === ConsentPurpose::Marketing ? self::FIRST_ID : '';

        if ($purpose === ConsentPurpose::Marketing) {
            $rows = DB::select(
                'with page as materialized (select contact_id from ('
                .'select distinct on (contact_id) contact_id, status from contacts_consents'
                .' where workspace_id = ?::uuid and channel = ? and purpose = ? and contact_id > ?::uuid order by contact_id, id desc'
                .") s where status = 'granted' order by contact_id limit ?)"
                .' select c.id, c.phone, (c.blocked_at is not null or c.merged_into_id is not null) as blocked, null as m, null as u from contacts_contacts c'
                .' where c.workspace_id = ?::uuid and c.id = any(array(select contact_id from page)) order by c.id',
                [$workspace, $channel->value, ConsentPurpose::Marketing->value, $after, $chunk, $workspace],
            );
        } else {
            $rows = DB::select(
                'with page as materialized (select id, phone, (blocked_at is not null or merged_into_id is not null) as blocked from contacts_contacts where workspace_id = ?::uuid and phone > ? order by phone limit ?),'
                .' latest as materialized (select contact_id, '.$this->pivot().' from ('
                .'select distinct on (contact_id, purpose) contact_id, purpose, status from contacts_consents'
                .' where workspace_id = ?::uuid and channel = ? and contact_id = any(array(select id from page)) order by contact_id, purpose, id desc'
                .') l group by contact_id)'
                .' select p.id, p.phone, p.blocked, latest.m, latest.u from page p left join latest on latest.contact_id = p.id order by p.phone',
                [$workspace, $after, $chunk, $workspace, $channel->value],
            );
        }

        $members = [];
        foreach ($rows as $row) {
            if ($row->blocked) {
                continue; // blocked contacts (#72) get no campaign; filtered here so a page keeps its size
            }
            if ($purpose === ConsentPurpose::Marketing || ConsentRules::mayReceive($purpose, self::status($row->m), self::status($row->u))) {
                $members[] = ['contact_id' => (string) $row->id, 'phone' => (string) $row->phone];
            }
        }
        if ($segmentId !== null && $members !== []) {
            // a campaign's segment (#124): the page's members checked per row (one statement), so the page keeps its cursor
            $in = array_flip(app(Segments::class)->among($segmentId, array_column($members, 'contact_id')));
            $members = array_values(array_filter($members, fn (array $m): bool => isset($in[$m['contact_id']])));
        }
        $last = $rows === [] ? null : $rows[count($rows) - 1];
        $next = $last === null ? null : (string) ($purpose === ConsentPurpose::Marketing ? $last->id : $last->phone);

        return ['members' => $members, 'next' => count($rows) < $chunk ? null : $next];
    }

    /**
     * Which of these contacts may still receive a message for this purpose (ConsentRules, now): a campaign sent in parts
     * re-checks each later part's recipients, so a customer who opted out, was blocked (#72) or deleted after the start gets
     * nothing more. One query; at most 10,000 ids at a time.
     *
     * @param  list<string>  $contactIds
     * @return array<string, true> the allowed ids
     */
    public function allowedAmong(array $contactIds, ConsentPurpose $purpose, ConsentChannel $channel = ConsentChannel::WhatsApp): array
    {
        $ids = array_values(array_filter(array_unique($contactIds), static fn (string $id): bool => Str::isUuid($id)));
        if ($ids === []) {
            return [];
        }
        if (count($ids) > 10_000) {
            throw new InvalidArgumentException('At most 10,000 contacts at a time.');
        }
        $workspace = $this->tenant->require();
        $array = '{'.implode(',', $ids).'}';
        $rows = DB::select(
            'select c.id, latest.m, latest.u from contacts_contacts c left join (select contact_id, '.$this->pivot().' from ('
            .'select distinct on (contact_id, purpose) contact_id, purpose, status from contacts_consents'
            .' where workspace_id = ?::uuid and channel = ? and contact_id = any(?::uuid[]) order by contact_id, purpose, id desc'
            .') l group by contact_id) latest on latest.contact_id = c.id'
            .' where c.workspace_id = ?::uuid and c.id = any(?::uuid[]) and c.blocked_at is null and c.merged_into_id is null',
            [$workspace, $channel->value, $array, $workspace, $array],
        );

        $allowed = [];
        foreach ($rows as $row) {
            if (ConsentRules::mayReceive($purpose, self::status($row->m), self::status($row->u))) {
                $allowed[(string) $row->id] = true;
            }
        }

        return $allowed;
    }

    /** How many contacts audience() would stream (one query, no join: robust to stale statistics like audience()). */
    public function audienceCount(ConsentPurpose $purpose, ConsentChannel $channel = ConsentChannel::WhatsApp, ?string $segmentId = null): int
    {
        $workspace = $this->tenant->require();
        $segment = $this->segment($segmentId);
        $member = fn (string $column): string => $segment === null ? '' : " and {$column} in (select c.id from contacts_contacts c where c.workspace_id = ?::uuid and c.merged_into_id is null and {$segment[0]})";
        $segmentBindings = $segment === null ? [] : [$workspace, ...$segment[1]];
        $row = $this->bounded($segment, fn (): mixed => $purpose === ConsentPurpose::Marketing
            ? DB::selectOne(
                'select count(*) as n from (select distinct on (contact_id) contact_id, status from contacts_consents'
                ." where workspace_id = ?::uuid and channel = ? and purpose = ? order by contact_id, id desc) s where status = 'granted'"
                .' and s.contact_id <> all(array(select id from contacts_contacts where workspace_id = ?::uuid and (blocked_at is not null or merged_into_id is not null)))'
                .$member('s.contact_id'),
                [$workspace, $channel->value, ConsentPurpose::Marketing->value, $workspace, ...$segmentBindings],
            )
            // everyone, less the opt-outs (ConsentRules: utility revoked, or nothing for utility and marketing revoked)
            : DB::selectOne(
                'select (select count(*) from contacts_contacts c where c.workspace_id = ?::uuid and c.blocked_at is null and c.merged_into_id is null'.($segment !== null ? ' and '.$segment[0] : '').')'
                .' - (select count(*) from (select contact_id, '.$this->pivot().' from ('
                .'select distinct on (contact_id, purpose) contact_id, purpose, status from contacts_consents'
                .' where workspace_id = ?::uuid and channel = ? order by contact_id, purpose, id desc'
                .") l group by contact_id) st where (st.u = 'revoked' or (st.u is null and st.m = 'revoked'))"
                .' and st.contact_id <> all(array(select id from contacts_contacts where workspace_id = ?::uuid and (blocked_at is not null or merged_into_id is not null)))'
                .$member('st.contact_id').') as n',
                [$workspace, ...($segment[1] ?? []), $workspace, $channel->value, $workspace, ...$segmentBindings],
            ));

        return (int) ($row->n ?? 0);
    }

    /**
     * The audience of audienceCount() grouped by the country code its phones start with (a campaign's cost estimate,
     * #125): the longest matching code, or '' for none of them. One query.
     *
     * @param  list<string>  $codes  country calling codes (digits)
     * @return array<string, int> code ('' for the rest) => contacts
     */
    public function audienceByCountryCode(ConsentPurpose $purpose, array $codes, ConsentChannel $channel = ConsentChannel::WhatsApp, ?string $segmentId = null): array
    {
        $workspace = $this->tenant->require();
        $segment = $this->segment($segmentId);
        $segmentWhere = $segment === null ? '' : ' and '.$segment[0];
        $codes = array_values(array_filter(array_unique($codes), static fn (string $c): bool => preg_match('/^\d{1,4}$/', $c) === 1));
        usort($codes, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));
        $case = 'case '.implode(' ', array_map(static fn (): string => "when c.phone like ? || '%' then ?", $codes)).($codes === [] ? "when false then '' " : ' ')."else '' end";
        $caseBindings = [];
        foreach ($codes as $code) {
            array_push($caseBindings, $code, $code);
        }

        $rows = $this->bounded($segment, fn (): array => $purpose === ConsentPurpose::Marketing
            ? DB::select(
                "select {$case} as code, count(*) as n from (select distinct on (contact_id) contact_id, status from contacts_consents"
                .' where workspace_id = ?::uuid and channel = ? and purpose = ? order by contact_id, id desc) s'
                ." join contacts_contacts c on c.id = s.contact_id where s.status = 'granted' and c.blocked_at is null and c.merged_into_id is null".$segmentWhere.' group by 1',
                [...$caseBindings, $workspace, $channel->value, ConsentPurpose::Marketing->value, ...($segment[1] ?? [])],
            )
            : DB::select(
                "select {$case} as code, count(*) as n from contacts_contacts c where c.workspace_id = ?::uuid and c.blocked_at is null and c.merged_into_id is null".$segmentWhere
                .' and c.id not in (select contact_id from (select contact_id, '.$this->pivot().' from ('
                .'select distinct on (contact_id, purpose) contact_id, purpose, status from contacts_consents'
                .' where workspace_id = ?::uuid and channel = ? order by contact_id, purpose, id desc'
                .") l group by contact_id) st where st.u = 'revoked' or (st.u is null and st.m = 'revoked')) group by 1",
                [...$caseBindings, $workspace, ...($segment[1] ?? []), $workspace, $channel->value],
            ));

        $out = [];
        foreach ($rows as $row) {
            $out[(string) $row->code] = (int) $row->n;
        }

        return $out;
    }

    /**
     * A count over a segment runs under the segments' statement timeout (Segments::bounded(): 503 `segment-timeout`),
     * like the segment's own count: a heavy definition can't hold a worker through a campaign's preview or send.
     *
     * @template T
     *
     * @param  array{0: string, 1: list<mixed>}|null  $segment
     * @param  callable(): T  $query
     * @return T
     */
    private function bounded(?array $segment, callable $query): mixed
    {
        return $segment === null ? $query() : app(Segments::class)->bounded($query);
    }

    /**
     * A segment's set condition on `contacts_contacts c` (null: no segment; an unknown one matches nobody).
     *
     * @return array{0: string, 1: list<mixed>}|null
     */
    private function segment(?string $segmentId): ?array
    {
        return $segmentId === null ? null : (app(Segments::class)->condition($segmentId) ?? ['false', []]);
    }

    /** The newest marketing (m) and utility (u) status per contact, over rows already reduced to one per purpose. */
    private function pivot(): string
    {
        return "min(status) filter (where purpose = 'marketing') as m, min(status) filter (where purpose = 'utility') as u";
    }

    private static function status(mixed $value): ConsentStatus
    {
        return is_string($value) ? ConsentStatus::from($value) : ConsentStatus::None;
    }

    /** One entry when the newest one has another status (one statement). */
    private function append(string $contactId, ConsentChannel $channel, ConsentPurpose $purpose, ConsentStatus $status, ConsentSource $source, bool $attested, ?string $actorId): bool
    {
        if (! Str::isUuid($contactId)) {
            return false;
        }

        return DB::affectingStatement(
            'insert into contacts_consents (id, workspace_id, contact_id, channel, purpose, status, source, attested, actor_id, created_at)'
            .' select uuidv7(), c.workspace_id, c.id, ?, ?, ?, ?, ?, ?::uuid, now() from contacts_contacts c'
            .' where c.workspace_id = ?::uuid and c.id = ?::uuid'
            .' and ('.$this->latestOf('c', $channel, $purpose).') is distinct from ?',
            [$channel->value, $purpose->value, $status->value, $source->value, $attested, $actorId, $this->tenant->require(), $contactId, $status->value],
        ) > 0;
    }

    /**
     * `, k as materialized (…), latest as (…)` after contactsFor()'s `t`: each contact's newest status for the purpose
     * (`status`) and, with $withMarketing, for marketing (`marketing`; else null). One binding: the workspace id.
     *
     * Set-based on purpose: one pass over the batch's consents through an array of its ids (the leading columns of
     * contacts_consents_current_idx), then hash joins. A correlated `order by id desc limit 1` per contact let a stale
     * plan (a bulk import autovacuum hasn't analysed: the table looks empty) walk the primary key backwards over every
     * consent written so far, for each contact: O(n²), 130 s for a 50,000-row import in CI instead of 4 s.
     *
     * With the same stale plan even this one pass reads all of the shop's consents (contacts_consents_recent_idx), so it isn't made for contacts this
     * very statement created, which have none (`new`): the greater part of an import, whose chunks cost more with each one before.
     */
    private function latestOfBatch(ConsentChannel $channel, ConsentPurpose $purpose, bool $withMarketing): string
    {
        $purposes = array_values(array_unique([$purpose->value, ...($withMarketing ? [ConsentPurpose::Marketing->value] : [])]));

        return ', k as materialized (select distinct on (c.contact_id, c.purpose) c.contact_id, c.purpose, c.status from contacts_consents c'
            ." where c.workspace_id = ?::uuid and c.channel = '{$channel->value}' and c.purpose in ('".implode("', '", $purposes)."')"
            .' and (select not bool_and(new) from t) and c.contact_id = any(array(select id from t where not new)) order by c.contact_id, c.purpose, c.id desc),'
            .' latest as (select t.id, p.status, '.($withMarketing ? 'm.status' : 'null::varchar').' as marketing from t'
            ." left join k p on p.contact_id = t.id and p.purpose = '{$purpose->value}'"
            .($withMarketing ? " left join k m on m.contact_id = t.id and m.purpose = '".ConsentPurpose::Marketing->value."'" : '').')';
    }

    /** The newest status of a contact, as a scalar subquery (null: none recorded); $contacts aliases a row with `id` and `workspace_id`. */
    private function latestOf(string $contacts, ConsentChannel $channel, ConsentPurpose $purpose): string
    {
        return "select k.status from contacts_consents k where k.workspace_id = {$contacts}.workspace_id and k.channel = '{$channel->value}'"
            ." and k.purpose = '{$purpose->value}' and k.contact_id = {$contacts}.id order by k.id desc limit 1";
    }

    /**
     * A `with t as (…)` CTE: the contacts of these phones (id, workspace_id), created when new (`new`). The no-op update makes
     * an existing row come back too, even one a concurrent transaction just created.
     *
     * @param  list<string>  $phones
     * @return array{0: string, 1: list<mixed>}
     */
    private function contactsFor(array $phones): array
    {
        $workspace = $this->tenant->require();
        sort($phones); // a stable lock order between concurrent writers
        $values = [];
        $bindings = [];
        foreach ($phones as $phone) {
            $values[] = '(?::uuid, ?::uuid, ?, now(), now())';
            array_push($bindings, (string) Str::uuid7(), $workspace, $phone);
        }

        return [
            // a merged contact's phone (#273) stands for the contact it was merged into: a STOP from either number opts
            // the customer out
            'with t0 as (insert into contacts_contacts (id, workspace_id, phone, created_at, updated_at) values '.implode(', ', $values)
            .' on conflict (workspace_id, phone) do update set updated_at = contacts_contacts.updated_at'
            .' returning coalesce(contacts_contacts.merged_into_id, contacts_contacts.id) as id, contacts_contacts.workspace_id, old.id is null as new),'
            .' t as (select id, workspace_id, bool_and(new) as new from t0 group by id, workspace_id)',
            $bindings,
        ];
    }
}
