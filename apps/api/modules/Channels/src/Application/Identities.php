<?php

declare(strict_types=1);

namespace Modules\Channels\Application;

use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Channels\Domain\Channel;
use Modules\Channels\Infrastructure\Models\Account;

/** Finds or creates the people of an account, set-based (one statement for a batch). */
final class Identities
{
    public function __construct(private readonly TenantContext $tenant) {}

    /**
     * @param  list<string>  $externalIds
     * @return array<string, array{id: string, created: bool}> external id => the identity
     */
    public function ensure(Account $account, array $externalIds): array
    {
        $externalIds = array_values(array_unique($externalIds));
        if ($externalIds === []) {
            return [];
        }
        sort($externalIds);
        $values = [];
        $bindings = [];
        foreach ($externalIds as $external) {
            $values[] = '(?::uuid, ?)';
            array_push($bindings, (string) Str::uuid7(), $external);
        }
        $rows = DB::select(sprintf(<<<'SQL'
            insert into channels_identities as i (id, workspace_id, account_id, channel, external_id, created_at, updated_at)
            select v.id, ?::uuid, ?::uuid, ?, v.external_id, now(), now() from (values %s) as v (id, external_id)
            on conflict (account_id, external_id) do update set updated_at = i.updated_at
            returning i.id, i.external_id, (old.id is null) as created
            SQL, implode(', ', $values)), [$this->tenant->require(), $account->id, $account->kind->value, ...$bindings]);

        $out = [];
        foreach ($rows as $row) {
            $out[(string) $row->external_id] = ['id' => (string) $row->id, 'created' => (bool) $row->created];
        }

        return $out;
    }

    /**
     * People for the inbox's conversations: name, username, the account, and the customer they are linked to.
     *
     * @param  list<string>  $ids
     * @return array<string, array{id: string, channel: string, account_id: string, name: string|null, username: string|null, contact_id: string|null, suggested_contact_id: string|null}>
     */
    public function forIds(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $out = [];
        foreach (DB::table('channels_identities')->whereIn('id', array_values(array_unique($ids)))->get(['id', 'channel', 'account_id', 'name', 'username', 'contact_id', 'suggested_contact_id']) as $r) {
            $out[(string) $r->id] = [
                'id' => (string) $r->id,
                'channel' => (string) $r->channel,
                'account_id' => (string) $r->account_id,
                'name' => $r->name === null ? null : (string) $r->name,
                'username' => $r->username === null ? null : (string) $r->username,
                'contact_id' => $r->contact_id === null ? null : (string) $r->contact_id,
                'suggested_contact_id' => $r->suggested_contact_id === null ? null : (string) $r->suggested_contact_id,
            ];
        }

        return $out;
    }

    /**
     * The customer linked to the person with this id on this account (a commenter is the same person as the one who
     * writes to that Page or Instagram account), or null: nobody, or not linked. Never a suggestion.
     */
    public function linkedContactOn(string $accountId, string $externalId): ?string
    {
        $id = DB::table('channels_identities')->where('account_id', $accountId)->where('external_id', $externalId)->value('contact_id');

        return $id === null ? null : (string) $id;
    }

    /**
     * Inbox search (#69, WP26): the people whose name or username contains the text (Arabic letter forms, diacritics
     * and case folded, as the customers' name search), and the people linked to these customers, newest first.
     *
     * @param  list<string>  $contactIds  customers the search found
     * @return list<string> identity ids
     */
    public function search(string $text, array $contactIds, int $limit = 200): array
    {
        $text = trim($text);
        if (mb_strlen($text) < 2) {
            return [];
        }
        $ids = DB::table('channels_identities')
            ->where(fn ($q) => $q->whereRaw('trik_search_normalize(name) like trik_search_pattern(?)', [$text])
                ->orWhereRaw('trik_search_normalize(username) like trik_search_pattern(?)', [$text])
                ->when($contactIds !== [], fn ($w) => $w->orWhereIn('contact_id', $contactIds)))
            ->orderByRaw('last_inbound_at desc nulls last, id desc')->limit(max(1, min($limit, 200)))->pluck('id')->all();

        return array_values(array_map('strval', $ids));
    }

    /** The customer a person is linked to (#81: linked by someone on the team, never automatically), or null. */
    public function linkedContact(string $identityId): ?string
    {
        $id = DB::table('channels_identities')->where('id', $identityId)->value('contact_id');

        return is_string($id) ? $id : null;
    }

    public static function channelOf(string $kind): Channel
    {
        return Channel::from($kind);
    }
}
