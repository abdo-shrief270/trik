<?php

declare(strict_types=1);

use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Contacts\Application\ContactDirectory;
use Modules\WhatsApp\Application\MessageHistory;

/** Inbox search (#69): names, phones and message text, Arabic letter forms aside, index-backed and workspace-safe. */
beforeEach(function (): void {
    $this->inbox = inboxWithConversation('Search Store', '201012345678');
    $this->ws = $this->inbox['workspace'];
    $n = $this->inbox['number'];
    deliver($n, customerWrites(from: '201012345678', text: 'عايز أغيّر عنوان المدرسة', id: 'wamid.s1', pnid: $n->external_id));
    deliver($n, customerWrites(from: '201099999999', text: 'Where is my ORDER?', id: 'wamid.s2', pnid: $n->external_id));
    deliver($n, customerWrites(from: '966501234567', text: 'شكراً', id: 'wamid.s3', pnid: $n->external_id));
    inWs($this->ws, function (): void {
        DB::table('contacts_contacts')->where('phone', '201099999999')->update(['name' => 'أحمد إبراهيم']);
        DB::table('contacts_contacts')->where('phone', '966501234567')->update(['name' => 'Sara Khaled']);
    });
});

function searchInbox(array $headers, string $q): array
{
    return collect(inboxAs($headers)->getJson('/v1/inbox/conversations?q='.urlencode($q))->assertOk()->json('data'))->pluck('contact.phone')->sort()->values()->all();
}

it('finds conversations by name, phone and message text, whatever the Arabic letter forms', function (string $q, array $phones): void {
    expect(searchInbox($this->inbox['headers'], $q))->toBe($phones);
})->with([
    'a name without hamza' => ['احمد', ['201099999999']],
    'a name with other forms' => ['ابراهيم', ['201099999999']],
    'a Latin name, any case' => ['sara', ['966501234567']],
    'message text, ta marbuta as ha' => ['المدرسه', ['201012345678']],
    'message text without the shadda' => ['اغير عنوان', ['201012345678']],
    'English message text' => ['my order', ['201099999999']],
    'a local phone' => ['01099', ['201099999999']],
    'Arabic-Indic digits' => ['٠١٠١٢٣', ['201012345678']],
    'an international start' => ['+9665', ['966501234567']],
    'like wildcards are plain text' => ['%_%', []],
    'nobody' => ['zzzz', []],
]);

it('finds message text written with Arabic-Indic digits, from either kind of digit', function (): void {
    $n = $this->inbox['number'];
    // digits no customer's phone holds, so only the message text can match
    deliver($n, customerWrites(from: '201055555555', text: 'رقم الطلب ٧٣٨٢٤ لو سمحت', id: 'wamid.s5', pnid: $n->external_id));
    deliver($n, customerWrites(from: '201066666666', text: 'order 98765 please', id: 'wamid.s6', pnid: $n->external_id));

    expect(searchInbox($this->inbox['headers'], '٧٣٨٢'))->toBe(['201055555555'])
        ->and(searchInbox($this->inbox['headers'], '73824'))->toBe(['201055555555'])
        ->and(searchInbox($this->inbox['headers'], '٩٨٧٦'))->toBe(['201066666666']);
    $match = collect(inboxAs($this->inbox['headers'])->getJson('/v1/inbox/conversations?q='.urlencode('٧٣٨'))->json('data'))->firstWhere('contact.phone', '201055555555')['match'];
    expect($match['in'])->toBe('message')->and($match['snippet']['text'])->toBe('٧٣٨');
    // the database keeps the digits too
    expect(inWs($this->ws, fn () => DB::selectOne("select trik_search_normalize('طلب ٠١٢') as t")->t))->toBe('طلب 012');
});

it('combines the search with the other filters', function (): void {
    inboxAs($this->inbox['headers'])->patchJson('/v1/inbox/conversations/'.$this->inbox['conversation'], ['status' => 'closed'])->assertOk();

    expect(searchInbox($this->inbox['headers'], 'المدرسة'))->toBe([])
        ->and(collect(inboxAs($this->inbox['headers'])->getJson('/v1/inbox/conversations?status=closed&q='.urlencode('المدرسة'))->json('data'))->pluck('id')->all())->toBe([$this->inbox['conversation']]);
});

it('refuses searches too short or too long, and limits how often', function (): void {
    inboxAs($this->inbox['headers'])->getJson('/v1/inbox/conversations?q=a')->assertUnprocessable();
    inboxAs($this->inbox['headers'])->getJson('/v1/inbox/conversations?q='.str_repeat('a', 101))->assertUnprocessable();

    for ($i = 1; $i <= 30; $i++) {
        inboxAs($this->inbox['headers'])->getJson('/v1/inbox/conversations?q=xyz')->assertOk();
    }
    inboxAs($this->inbox['headers'])->getJson('/v1/inbox/conversations?q=xyz')->assertStatus(429);
    inboxAs($this->inbox['headers'])->getJson('/v1/inbox/conversations')->assertOk(); // listing without a search is not limited
});

it("never finds another workspace's customers", function (): void {
    $other = inboxWithConversation('Other Store', '201055555555');

    expect(searchInbox($other['headers'], 'احمد'))->toBe([])
        ->and(searchInbox($other['headers'], 'المدرسة'))->toBe([])
        ->and(searchInbox($other['headers'], '01012'))->toBe([]);

    // the definer functions read the active workspace, never a parameter: nothing without one, nothing of another
    $ctx = app(TenantContext::class);
    $ctx->forget();
    expect(DB::select("select * from contacts_search_names('احمد', 10)"))->toBe([])
        ->and(DB::select("select * from whatsapp_search_message_phones('المدرسة', now() - interval '1 day', 10)"))->toBe([]);
    inWs($other['workspace'], fn () => expect(app(ContactDirectory::class)->search('احمد'))->toBe([])
        ->and(app(MessageHistory::class)->searchContactPhones('المدرسة'))->toBe([]));
    inWs($this->ws, fn () => expect(app(MessageHistory::class)->searchContactPhones('المدرسة'))->toBe(['201012345678']));
});

it('searches names and messages with the trigram indexes', function (): void {
    // As the definer functions run: the owner (row-level security doesn't apply to it), the workspace as a plain
    // equality, so the GIN (workspace, text) index can take both. With a handful of rows the planner's pick is a coin
    // toss, so (inside the test's transaction, rolled back) only the primary key and the search index are left.
    $appRole = (string) config('database.connections.pgsql.role');
    $plans = inWs($this->ws, function () use ($appRole): array {
        DB::statement('set role "'.DB::scalar('select session_user').'"');
        foreach (['contacts_contacts' => 'contacts_contacts_name_search_idx', 'whatsapp_messages' => 'whatsapp_messages_search_idx'] as $table => $keep) {
            $others = DB::select("select i.relname as name, c.conname from pg_index x join pg_class i on i.oid = x.indexrelid
                left join pg_constraint c on c.conindid = x.indexrelid and c.conrelid = x.indrelid
                where x.indrelid = ?::regclass and not x.indisprimary and i.relname <> ? and i.relname not like '%_pkey'", [$table, $keep]);
            foreach ($others as $index) {
                DB::statement($index->conname !== null ? "alter table {$table} drop constraint \"{$index->conname}\" cascade" : "drop index \"{$index->name}\"");
            }
        }
        DB::statement('set local enable_seqscan = off');
        $explain = fn (string $sql, array $bindings): string => (string) preg_replace('/\s+/', ' ',
            collect(DB::select('explain '.$sql, [$this->ws, ...$bindings]))->pluck('QUERY PLAN')->implode(' '));
        $plans = [
            'names' => $explain('select c.id from contacts_contacts c where c.workspace_id = ? and trik_search_normalize(c.name) like trik_search_pattern(?)', ['احمد']),
            // the function also bounds created_at (partition pruning); on a few rows that bound alone would steer the
            // planner to the primary key, so the plan is checked for the text and the workspace
            'messages' => $explain('select m.contact_phone from whatsapp_messages m where m.workspace_id = ? and whatsapp_message_search_text(m.body) like trik_search_pattern(?)', ['المدرسة']),
        ];
        DB::statement('set role "'.$appRole.'"');

        return $plans;
    });

    // each monthly partition has its own copy of the index (named after the partition)
    expect($plans['names'])->toMatch('/Index Scan on contacts_contacts_name_search_idx .*Index Cond: \(\(workspace_id = .*~~/')
        ->and($plans['messages'])->toMatch('/Index Scan on whatsapp_messages_\S+ .*Index Cond: \(\(workspace_id = .*whatsapp_message_search_text\(body\) ~~/');
});

describe('on a second shard', function (): void {
    beforeEach(function (): void {
        useSecondShard();
        config(['shards.placement' => 2]);
    });

    afterEach(function (): void {
        app(TenantContext::class)->forget();
        if (! secondShardIsConfigured()) {
            DB::connection('shard_2_owner')->statement('truncate workspaces, workspaces_organizations cascade');
        }
        leaveSecondShard();
    });

    it("searches the workspace's own shard", function (): void {
        $two = inboxWithConversation('Shard Two '.Str::random(4), '201077777777');
        expect(shardOf($two['workspace'])->getName())->toBe('shard_2');
        deliver($two['number'], customerWrites(from: '201077777777', text: 'الطلبية اتأخرت', id: 'wamid.two', pnid: $two['number']->external_id));

        expect(searchInbox($two['headers'], 'الطلبيه'))->toBe(['201077777777'])
            ->and(searchInbox($two['headers'], 'المدرسة'))->toBe([]);
    });
});

it('says where each result matched, with a plain-text snippet of the message (#548)', function (): void {
    $rows = collect(inboxAs($this->inbox['headers'])->getJson('/v1/inbox/conversations?q='.urlencode('المدرسه'))->assertOk()->json('data'));
    $match = $rows->firstWhere('contact.phone', '201012345678')['match'];
    expect($match['in'])->toBe('message')->and($match['message_id'])->toBeString()->and($match['at'])->toBeString()
        ->and($match['snippet'])->toBe(['before' => 'عايز أغيّر عنوان ', 'text' => 'المدرسة', 'after' => '']);

    // found by name: no message to show
    $byName = collect(inboxAs($this->inbox['headers'])->getJson('/v1/inbox/conversations?q='.urlencode('sara'))->json('data'));
    expect($byName->firstWhere('contact.phone', '966501234567')['match'])->toBe(['in' => 'contact']);

    // the newest matching message, and none of another customer's
    deliver($this->inbox['number'], customerWrites(from: '201012345678', text: 'المدرسة الجديدة <script>', id: 'wamid.s4', pnid: $this->inbox['number']->external_id));
    $match = collect(inboxAs($this->inbox['headers'])->getJson('/v1/inbox/conversations?q='.urlencode('المدرسة'))->json('data'))->firstWhere('contact.phone', '201012345678')['match'];
    expect($match['snippet'])->toBe(['before' => '', 'text' => 'المدرسة', 'after' => ' الجديدة <script>']);

    // without a search, no match field
    expect(inboxAs($this->inbox['headers'])->getJson('/v1/inbox/conversations')->json('data.0'))->not->toHaveKey('match');
});
