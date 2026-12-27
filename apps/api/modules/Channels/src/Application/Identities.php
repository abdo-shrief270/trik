<?php

declare(strict_types=1);

namespace Modules\Channels\Application;

use App\Support\Tenancy\TenantContext;
use Closure;
use Illuminate\Database\Query\Builder;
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
     * The customers linked to a commenter on this account, or none: nobody, or not linked. Never a suggestion. On
     * Instagram a commenter's id is the id the person writes with; a Facebook comment names its author by another id,
     * so the Page-scoped id Meta gave when Trik answered one of their comments privately (`channels_commenter_links`) is
     * looked up too. With neither, nothing is found and the comment is treated as any stranger's.
     *
     * @return list<string> contact ids
     */
    public function linkedContactsOfCommenter(string $accountId, string $commenterId): array
    {
        // two key lookups (the link's primary key, then (account_id, external_id)): an OR with a subquery would read
        // every person of the account
        $recipient = DB::table('channels_commenter_links')->where('account_id', $accountId)->where('commenter_id', $commenterId)->value('recipient_id');
        $ids = DB::table('channels_identities')->where('account_id', $accountId)->whereNotNull('contact_id')
            ->whereIn('external_id', array_values(array_unique([$commenterId, ...($recipient === null ? [] : [(string) $recipient])])))
            ->distinct()->pluck('contact_id')->all();

        return array_values(array_map('strval', $ids));
    }

    /**
     * Remembers the id a commenter has on the account's messages (Meta's answer to a private reply names it), so their
     * later comments find their Messenger person. Only when it differs from the comment's author id (Facebook);
     * the newest answer wins.
     */
    public function rememberCommenter(Account $account, string $commenterId, string $recipientId, string $commentId): void
    {
        if ($commenterId === $recipientId || $commenterId === '' || $recipientId === '') {
            return;
        }
        DB::statement(<<<'SQL'
            insert into channels_commenter_links (workspace_id, account_id, commenter_id, recipient_id, comment_id, created_at, updated_at)
            values (?::uuid, ?::uuid, ?, ?, ?, now(), now())
            on conflict (account_id, commenter_id) do update set recipient_id = excluded.recipient_id, comment_id = excluded.comment_id, updated_at = now()
            SQL, [$this->tenant->require(), $account->id, mb_substr($commenterId, 0, 128), mb_substr($recipientId, 0, 128), mb_substr($commentId, 0, 100)]);
    }

    /**
     * Inbox search (#69, WP26): the people whose name or username contains the text (Arabic letter forms, diacritics
     * and case folded, as the customers' name search), and the people linked to these customers, newest first. Names
     * and usernames go through channels_search_identities (a narrow definer function on the trigram indexes: under
     * row-level security `like` can't use an index); the final read is the app's own, under the policies.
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
        $limit = max(1, min($limit, 200));
        $named = array_map(fn (\stdClass $r): string => (string) $r->id, DB::select('select id from channels_search_identities(?, ?) as id', [$text, $limit]));
        if ($named === [] && $contactIds === []) {
            return [];
        }
        $ids = DB::table('channels_identities')
            ->where(fn ($q) => $q->when($named !== [], fn ($w) => $w->whereIn('id', $named))
                ->when($contactIds !== [], fn ($w) => $w->orWhereIn('contact_id', $contactIds)))
            ->orderByRaw('last_inbound_at desc nulls last, id desc')->limit($limit)->pluck('id')->all();

        return array_values(array_map('strval', $ids));
    }

    /**
     * The person of one conversation, when the customer they are linked to matches: for a correlated `exists` (the
     * inbox's order filter).
     *
     * @param  string  $identityColumn  the outer query's column with the person's id, table included
     * @param  Closure(string): Builder  $customer  given the column with the customer's id, a correlated query
     */
    public function linkedWhere(string $identityColumn, Closure $customer): Builder
    {
        return DB::table('channels_identities')->selectRaw('1')->where('channels_identities.workspace_id', $this->tenant->require())
            ->whereColumn('channels_identities.id', $identityColumn)->whereExists($customer('channels_identities.contact_id'));
    }

    /** Each person and the customer they are linked to (`id`, `contact_id`), for a join. */
    public function linked(): Builder
    {
        return DB::table('channels_identities')->where('channels_identities.workspace_id', $this->tenant->require())->whereNotNull('contact_id')->select(['id', 'contact_id']);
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
