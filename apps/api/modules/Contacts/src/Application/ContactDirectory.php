<?php

declare(strict_types=1);

namespace Modules\Contacts\Application;

use App\Support\Database\Kept;
use App\Support\Privacy\PersonalDataMask;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Contacts\Infrastructure\Models\Contact;
use Modules\WhatsApp\Domain\PhoneNumber;
use Modules\Workspaces\Application\WorkspaceLocale;

/**
 * Finds or creates the workspace's contacts, for other modules. A contact created for an erased customer's number gets
 * their opt-outs back (OptOutTombstones, through ContactConsents::reapplyTombstones).
 */
final class ContactDirectory
{
    public function __construct(private readonly TenantContext $tenant, private readonly ContactConsents $consents, private readonly OptOutTombstones $tombstones) {}

    /**
     * The contact of each phone, created when new, in two queries whatever the count.
     * A name fills an empty name (WhatsApp profile names never overwrite one the team typed).
     *
     * @param  array<string, string|null>  $phones  phone digits => profile name
     * @return array<string, string> phone => contact id
     */
    public function resolve(array $phones): array
    {
        if ($phones === []) {
            return [];
        }

        $workspace = $this->tenant->require();
        $ids = [];
        $names = [];
        ksort($phones); // a stable lock order between concurrent batches

        foreach ($phones as $name) {
            $ids[] = (string) Str::uuid7();
            $names[] = $name === null ? null : Str::limit($name, 250, '');
        }
        $bindings = [$workspace, Kept::array($ids), Kept::array(array_map('strval', array_keys($phones))), Kept::array($names)];

        // erased customers' "do not message" tombstones (owner decision 2026-12-18), looked up in the same statement (the
        // webhook drain's statement count stays the same): their sealed forms under every tombstone key, computed here
        // (none in production without TOMBSTONE_KEY and the legacy fallback off: an empty list matches nothing)
        $hashes = $this->tombstones->hashesOf(array_map('strval', array_keys($phones)));

        // `xmax = 0`: the row was inserted, not updated (the new contacts, announced as contact.created for webhooks).
        // The lookup is contacts_tombstone_hits(): volatile, and given the insert's row count, so it runs once the insert
        // is done, on a fresh snapshot. An erasure that held this number's contact (locked, deleted, tombstone written)
        // made the insert wait; the contact is created again when it commits, and its tombstone is seen here (#588: a
        // plain select would read the statement's first snapshot and miss it).
        // The insert and the opt-outs given back to a re-created contact commit together (follow-up 2026-12-22): outside a
        // transaction the contact would be visible, and reachable by a campaign, for the moment between the two
        // statements, and lost its opt-out for good if the process died there. Inside the caller's transaction (the
        // webhook drain) nothing is added: no savepoint, the same statement count.
        $write = function () use ($bindings, $hashes): array {
            $written = Kept::select(
                'with w as (insert into contacts_contacts (id, workspace_id, phone, name, created_at, updated_at)'
                .' select g.id, ?::uuid, g.phone, g.name, now(), now() from unnest(?::uuid[], ?::text[], ?::text[]) with ordinality as g (id, phone, name, place) order by g.place'
                .' on conflict (workspace_id, phone) do update set name = excluded.name, updated_at = now()'
                .' where contacts_contacts.name is null and excluded.name is not null'
                .' returning id, phone, name, (xmax = 0) as inserted)'
                .' select id::text as id, phone::text as phone, name::text as name, inserted, null::text as hash from w'
                .' union all select null, null, null, null, h from contacts_tombstone_hits(?::text[], (select count(*) from w)) as h',
                [...$bindings, '{'.implode(',', array_filter(array_keys($hashes), fn (string $h): bool => ctype_xdigit($h))).'}'],
            );
            $created = [];
            $tombstoned = [];
            foreach ($written as $row) {
                $r = (array) $row;
                if (is_string($r['hash'] ?? null)) {
                    $tombstoned[$hashes[$r['hash']]] = true;
                } elseif ((bool) ($r['inserted'] ?? false)) {
                    $created[] = ['id' => (string) $r['id'], 'phone' => (string) $r['phone'], 'name' => is_string($r['name'] ?? null) ? $r['name'] : null];
                }
            }
            $again = array_values(array_filter(array_column($created, 'phone'), fn (string $phone): bool => isset($tombstoned[$phone])));
            if ($again !== []) {
                // an erased customer who opted out comes back opted out (rare: only then another statement)
                $this->consents->reapplyTombstones($again);
            }

            return $created;
        };
        /** @var list<array{id: string, phone: string, name: string|null}> $created */
        $created = DB::transactionLevel() > 0 ? $write() : DB::transaction($write);
        PublicContact::announceCreated($workspace, $created);

        return $this->redirected(array_map('strval', array_keys($phones)));
    }

    /**
     * phone => contact id, a merged contact's phone (#273) giving the contact it was merged into.
     *
     * @param  list<string>  $phones
     * @return array<string, string>
     */
    private function redirected(array $phones): array
    {
        $out = [];
        // planned each time: a plan kept from a small shop could read all of a big one's contacts (Kept)
        foreach (DB::select('select id, phone, merged_into_id from contacts_contacts where workspace_id = ? and phone = any(?::text[])', [$this->tenant->require(), Kept::array($phones)]) as $c) {
            $out[(string) $c->phone] = (string) ($c->merged_into_id ?? $c->id);
        }

        return $out;
    }

    /**
     * Every phone of a customer: theirs first, then those of the contacts merged into them (#273, #236), so the
     * conversation reads the messages of every number the customer wrote from.
     *
     * @return list<string>
     */
    public function phonesOf(string $contactId): array
    {
        $rows = Contact::withMerged()->where(fn ($q) => $q->whereKey($contactId)->orWhere('merged_into_id', $contactId))
            ->orderByRaw('(id = ?::uuid) desc, merged_at', [$contactId])->pluck('phone')->all();

        return array_values(array_map('strval', $rows));
    }

    /** The placeholder's phone: no real number (it never parses), so nothing is ever sent to it. */
    public const string ERASED_PHONE = '0';

    /**
     * The workspace's "erased customer" (#293): orders of people who asked to be forgotten move to it (the seller's books
     * keep the order, no longer anyone's), so the real contact can be deleted. Blocked, nameless; created once.
     */
    public function erasedPlaceholder(): string
    {
        DB::statement(
            'insert into contacts_contacts (id, workspace_id, phone, name, blocked_at, created_at, updated_at) values (?::uuid, ?::uuid, ?, null, now(), now(), now())'
            .' on conflict (workspace_id, phone) do nothing',
            [(string) Str::uuid7(), $this->tenant->require(), self::ERASED_PHONE],
        );

        return (string) Contact::query()->where('phone', self::ERASED_PHONE)->value('id');
    }

    /** The contact with these phone digits in the active workspace, if any (never creates one). */
    public function idForPhone(string $digits): ?string
    {
        return $this->redirected([$digits])[$digits] ?? null;
    }

    /**
     * Contacts whose name contains the text, or whose phone starts with it (as people type numbers, #91), newest first
     * (#69). Names: contacts_search_names (a narrow definer function on the trigram index: under row-level security
     * `like` would never reach it), Arabic letter forms and diacritics ignored. Phones: the leakproof prefix range.
     *
     * @return list<string> contact ids, at most $limit
     */
    public function search(string $text, int $limit = 200): array
    {
        $ids = [];
        // people who see phones masked search names only (#85: a prefix search would unmask a number digit by digit)
        $prefix = preg_match('/^[\s\d٠-٩۰-۹+()\-]+$/u', $text) === 1 && PersonalDataMask::reveals()
            ? PhoneNumber::searchPrefix($text, WorkspaceLocale::localCallingCode())
            : null;

        if ($prefix !== null) {
            $ids = Contact::query()->whereRaw('phone ~>=~ ? and phone ~<~ ?', [$prefix, $prefix.':'])
                ->orderByDesc('created_at')->limit($limit)->pluck('id')->map(fn (mixed $id): string => (string) $id)->all();
        }

        foreach (DB::select('select id from contacts_search_names(?, ?) as id', [$text, $limit]) as $row) {
            $ids[] = (string) $row->id;
        }

        return array_slice(array_values(array_unique($ids)), 0, $limit);
    }

    /**
     * The contacts of these phone digits (never creates any).
     *
     * @param  list<string>  $phones
     * @return list<string>
     */
    public function idsForPhones(array $phones): array
    {
        return $phones === [] ? [] : array_values(array_unique($this->redirected($phones)));
    }

    /**
     * The contact of each of these phone digits (never creates any): phone => id.
     *
     * @param  list<string>  $phones
     * @return array<string, string>
     */
    public function idsByPhone(array $phones): array
    {
        /** @var array<string, string> */
        return $phones === [] ? [] : Contact::query()->whereIn('phone', array_values(array_unique($phones)))->pluck('id', 'phone')->all();
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, array{id: string, name: string|null, phone: string}>
     */
    public function find(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $out = [];
        // merged contacts too (#273): older records (a campaign's recipients, a run) may still name them
        foreach (Contact::withMerged()->whereIn('id', array_values(array_unique($ids)))->get(['id', 'name', 'phone']) as $c) {
            $out[$c->id] = ['id' => $c->id, 'name' => $c->name, 'phone' => $c->phone];
        }

        return $out;
    }

    /**
     * One contact with what an automation reads (WP21): name, phone, language, custom attributes and the block. One query.
     *
     * @return array{id: string, name: string|null, phone: string, language: string|null, attributes: array<string, mixed>, blocked: bool}|null
     */
    public function details(string $id): ?array
    {
        $c = Contact::query()->find($id);

        return $c === null ? null : [
            'id' => $c->id, 'name' => $c->name, 'phone' => $c->phone, 'language' => $c->language,
            'attributes' => $c->customAttributes(), 'blocked' => $c->blocked_at !== null,
        ];
    }

    /**
     * The ids of the workspace's blocked contacts (#72), as a subquery for other modules' lists (the inbox): a few rows,
     * on contacts_contacts_blocked_idx.
     */
    public function blockedIds(): QueryBuilder
    {
        return Contact::query()->whereNotNull('blocked_at')->select('id')->toBase();
    }
}
