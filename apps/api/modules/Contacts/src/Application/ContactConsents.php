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

    public function __construct(private readonly TenantContext $tenant) {}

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
     * statement per 1,000 phones, whatever their state. Phones already revoked are left alone.
     *
     * @param  list<string>  $phones
     * @return int entries written
     */
    public function revokePhones(array $phones, ConsentPurpose $purpose, ConsentSource $source, ?string $actorId = null, ConsentChannel $channel = ConsentChannel::WhatsApp): int
    {
        $written = 0;
        foreach (array_chunk(array_values(array_unique($phones)), self::BULK_CHUNK) as $chunk) {
            [$cte, $bindings] = $this->contactsFor($chunk);
            $row = DB::selectOne(
                $cte.', latest as (select t.id, ('.$this->latestOf('t', $channel, $purpose).') as status from t),'
                .' ins as (insert into contacts_consents (id, workspace_id, contact_id, channel, purpose, status, source, attested, actor_id, created_at)'
                .' select uuidv7(), ?::uuid, id, ?, ?, ?, ?, false, ?::uuid, now() from latest where status is distinct from ? returning 1)'
                .' select count(*) as n from ins',
                [...$bindings, $this->tenant->require(), $channel->value, $purpose->value, ConsentStatus::Revoked->value, $source->value, $actorId, ConsentStatus::Revoked->value],
            );
            $written += (int) ($row->n ?? 0);
        }

        return $written;
    }

    /**
     * Grants consent for these phones (an import), creating the contacts that don't exist yet: one statement per
     * 1,000 phones. Never grants again where consent was revoked (the customer said stop, or the team revoked it):
     * only a team member can, one contact at a time.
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

        $result = new ConsentImportResult;
        foreach (array_chunk(array_values(array_unique($phones)), self::BULK_CHUNK) as $chunk) {
            [$cte, $bindings] = $this->contactsFor($chunk);
            $row = DB::selectOne(
                $cte.', latest as (select t.id, ('.$this->latestOf('t', $channel, $purpose).') as status from t),'
                .' ins as (insert into contacts_consents (id, workspace_id, contact_id, channel, purpose, status, source, attested, actor_id, created_at)'
                .' select uuidv7(), ?::uuid, id, ?, ?, ?, ?, true, ?::uuid, now() from latest where status is null returning 1)'
                .' select (select count(*) from ins) as granted,'
                ." count(*) filter (where status = 'granted') as already, count(*) filter (where status = 'revoked') as opted_out from latest",
                [...$bindings, $this->tenant->require(), $channel->value, $purpose->value, ConsentStatus::Granted->value, $source->value, $actorId],
            );
            $result = $result->plus(new ConsentImportResult((int) ($row->granted ?? 0), (int) ($row->already ?? 0), (int) ($row->opted_out ?? 0)));
        }

        return $result;
    }

    /**
     * The contacts that may receive a message for this purpose (ConsentRules), streamed in chunks: one query per
     * chunk, memory flat whatever the audience size. Iterate it inside the workspace (each chunk is read when asked
     * for). Revoked contacts are never in it. Order: unspecified (stable for one run).
     *
     * @return Generator<int, list<array{contact_id: string, phone: string}>>
     */
    public function audience(ConsentPurpose $purpose, int $chunk = self::AUDIENCE_CHUNK, ConsentChannel $channel = ConsentChannel::WhatsApp): Generator
    {
        $chunk = max(1, min(10_000, $chunk));
        $workspace = $this->tenant->require();
        $after = $purpose === ConsentPurpose::Marketing ? self::FIRST_ID : '';

        while (true) {
            $rows = $purpose === ConsentPurpose::Marketing
                ? DB::select(
                    'select c.id, c.phone from ('
                    .'select distinct on (k.contact_id) k.contact_id, k.status from contacts_consents k'
                    .' where k.workspace_id = ?::uuid and k.channel = ? and k.purpose = ? and k.contact_id > ?::uuid'
                    .' order by k.contact_id, k.id desc'
                    .") s join contacts_contacts c on c.id = s.contact_id where s.status = 'granted' order by s.contact_id limit ?",
                    [$workspace, $channel->value, ConsentPurpose::Marketing->value, $after, $chunk],
                )
                : DB::select(
                    'select c.id, c.phone from contacts_contacts c'
                    .' left join lateral ('.$this->latestOf('c', $channel, ConsentPurpose::Marketing).') m on true'
                    .' left join lateral ('.$this->latestOf('c', $channel, ConsentPurpose::Utility).') u on true'
                    ." where c.workspace_id = ?::uuid and c.phone > ? and (u.status = 'granted' or (u.status is null and m.status is distinct from 'revoked'))"
                    .' order by c.phone limit ?',
                    [$workspace, $after, $chunk],
                );

            if ($rows === []) {
                return;
            }

            $members = [];
            foreach ($rows as $row) {
                $members[] = ['contact_id' => (string) $row->id, 'phone' => (string) $row->phone];
            }
            $last = $members[count($members) - 1];
            $after = $purpose === ConsentPurpose::Marketing ? $last['contact_id'] : $last['phone'];

            yield $members;

            if (count($rows) < $chunk) {
                return;
            }
        }
    }

    /** How many contacts audience() would stream (one query). */
    public function audienceCount(ConsentPurpose $purpose, ConsentChannel $channel = ConsentChannel::WhatsApp): int
    {
        $workspace = $this->tenant->require();
        $row = $purpose === ConsentPurpose::Marketing
            ? DB::selectOne(
                'select count(*) as n from (select distinct on (contact_id) status from contacts_consents'
                ." where workspace_id = ?::uuid and channel = ? and purpose = ? order by contact_id, id desc) s where status = 'granted'",
                [$workspace, $channel->value, ConsentPurpose::Marketing->value],
            )
            : DB::selectOne(
                'select count(*) as n from contacts_contacts c'
                .' left join lateral ('.$this->latestOf('c', $channel, ConsentPurpose::Marketing).') m on true'
                .' left join lateral ('.$this->latestOf('c', $channel, ConsentPurpose::Utility).') u on true'
                ." where c.workspace_id = ?::uuid and (u.status = 'granted' or (u.status is null and m.status is distinct from 'revoked'))",
                [$workspace],
            );

        return (int) ($row->n ?? 0);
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

    /** The newest status of a contact, as a scalar subquery (null: none recorded); $contacts aliases a row with `id` and `workspace_id`. */
    private function latestOf(string $contacts, ConsentChannel $channel, ConsentPurpose $purpose): string
    {
        return "select k.status from contacts_consents k where k.workspace_id = {$contacts}.workspace_id and k.channel = '{$channel->value}'"
            ." and k.purpose = '{$purpose->value}' and k.contact_id = {$contacts}.id order by k.id desc limit 1";
    }

    /**
     * A `with t as (…)` CTE: the contacts of these phones (id, workspace_id), created when new. The no-op update makes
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
            'with t as (insert into contacts_contacts (id, workspace_id, phone, created_at, updated_at) values '.implode(', ', $values)
            .' on conflict (workspace_id, phone) do update set updated_at = contacts_contacts.updated_at returning id, workspace_id)',
            $bindings,
        ];
    }
}
