<?php

declare(strict_types=1);

use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Modules\Addresses\Domain\Address;
use Modules\Orders\Application\OrderInput;
use Modules\Orders\Application\OrderItemInput;
use Modules\Orders\Application\RecordOrder;
use Modules\Orders\Domain\OrderSource;
use Modules\Workspaces\Domain\WorkspaceRole;

/** Phone search on the contacts and orders lists (#91): local, international and Arabic-Indic input alike. */
function phoneOrder(string $ws, string $externalId, string $phone): void
{
    inWs($ws, fn () => app(RecordOrder::class)->handle(new OrderInput(OrderSource::Shopify, $externalId, '#'.$externalId, $phone, 'Mona',
        new Address(raw: '12 التحرير'), [new OrderItemInput('فستان', 1, 90000)], now()->subMinutes((int) $externalId))));
}

beforeEach(function (): void {
    $this->owner = ownerWithWorkspace();
    $this->ws = $this->owner['workspace'];
    // the orders create their customers' contacts
    phoneOrder($this->ws, '1', '01012345678');
    phoneOrder($this->ws, '2', '٠١٠٩٨٧٦٥٤٣٢');
    phoneOrder($this->ws, '3', '+966 50 123 4567');
});

it('finds contacts and orders by a phone number typed any way', function (string $typed, array $phones): void {
    $contacts = inboxAs($this->owner['headers'])->getJson('/v1/contacts?phone='.urlencode($typed))->assertOk()->json('data');
    $orders = inboxAs($this->owner['headers'])->getJson('/v1/orders?phone='.urlencode($typed))->assertOk()->json('data');

    expect(collect($contacts)->pluck('phone')->sort()->values()->all())->toBe($phones)
        ->and(collect($orders)->pluck('customer.phone')->sort()->values()->all())->toBe($phones);
})->with([
    'local' => ['01012345678', ['201012345678']],
    'Arabic-Indic local' => ['٠١٠١٢٣٤٥٦٧٨', ['201012345678']],
    'Persian with plus' => ['+۲۰ ۱۰ ۹۸۷۶ ۵۴۳۲', ['201098765432']],
    '0020' => ['0020 1012345678', ['201012345678']],
    'a local start' => ['010', ['201012345678', '201098765432']],
    'an international start' => ['+9665', ['966501234567']],
    'mixed digits' => ['٠1٠٩8', ['201098765432']],
    'nobody' => ['0111', []],
]);

it('refuses a phone search too short to be useful', function (): void {
    inboxAs($this->owner['headers'])->getJson('/v1/contacts?phone=01')->assertUnprocessable()->assertJsonValidationErrors('phone');
    inboxAs($this->owner['headers'])->getJson('/v1/orders?phone=abc')->assertUnprocessable()->assertJsonValidationErrors('phone');
    inboxAs($this->owner['headers'])->getJson('/v1/contacts?phone='.str_repeat('1', 41))->assertUnprocessable();
});

it('lists contacts newest first, a page at a time', function (): void {
    $first = inboxAs($this->owner['headers'])->getJson('/v1/contacts?per_page=2')->assertOk();
    expect($first->json('data'))->toHaveCount(2)
        ->and(array_keys($first->json('data.0')))->toBe(['id', 'name', 'phone', 'email', 'blocked', 'conversation_id', 'tag_ids', 'value', 'flags', 'created_at'])
        ->and($first->json('meta.next_cursor'))->toBeString();

    $second = inboxAs($this->owner['headers'])->getJson('/v1/contacts?per_page=2&cursor='.$first->json('meta.next_cursor'))->assertOk();
    expect(count($first->json('data')) + count($second->json('data')))->toBe(3);
    inboxAs($this->owner['headers'])->getJson('/v1/contacts?cursor=forged')->assertStatus(400);
});

it("never shows another workspace's contacts or orders", function (): void {
    $other = ownerWithWorkspace('Other');

    expect(inboxAs($other['headers'])->getJson('/v1/contacts?phone=010')->assertOk()->json('data'))->toBe([])
        ->and(inboxAs($other['headers'])->getJson('/v1/orders?phone=010')->assertOk()->json('data'))->toBe([]);
    // a member of the other workspace naming this one
    inboxAs([...$other['headers'], 'X-Workspace-Id' => $this->ws])->getJson('/v1/contacts')->assertForbidden();
});

it('needs the contacts permission', function (): void {
    $member = teammate($this->ws, WorkspaceRole::Custom);
    inboxAs($member['headers'])->getJson('/v1/contacts')->assertForbidden()->assertJsonPath('code', 'missing-permission');
});

it('searches with the prefix indexes, under row-level security', function (): void {
    // As the app runs (the trik_app role, RLS on): `like` is not leakproof, so RLS keeps it out of the index condition
    // and every row of the workspace is read; the pattern operators (~>=~, ~<~) are leakproof and reach the index.
    // With a handful of rows the planner's pick between indexes is a coin toss, so (inside the test's transaction,
    // rolled back) only the primary key and the prefix index are left.
    $appRole = (string) config('database.connections.pgsql.role');

    // on the workspace's shard (the two-shard suite places it on shard 2), inside the test's transaction
    $plans = inWs($this->ws, function () use ($appRole): array {
        DB::statement('set role "'.DB::scalar('select session_user').'"'); // the owner drops; the app role then plans
        foreach (['orders_orders' => 'orders_orders_phone_idx', 'contacts_contacts' => 'contacts_contacts_phone_prefix_idx'] as $table => $keep) {
            $others = DB::select('select i.relname as name, c.conname from pg_index x join pg_class i on i.oid = x.indexrelid
                left join pg_constraint c on c.conindid = x.indexrelid and c.conrelid = x.indrelid
                where x.indrelid = ?::regclass and not x.indisprimary and i.relname <> ?', [$table, $keep]);
            foreach ($others as $index) {
                DB::statement($index->conname !== null ? "alter table {$table} drop constraint \"{$index->conname}\" cascade" : "drop index \"{$index->name}\"");
            }
        }
        DB::statement('set role "'.$appRole.'"');
        DB::statement('set local enable_seqscan = off');
        $explain = fn (string $sql, array $bindings): string => (string) preg_replace('/\s+/', ' ',
            collect(DB::select('explain '.$sql, [$this->ws, ...$bindings]))->pluck('QUERY PLAN')->implode(' '));

        return [
            'orders' => $explain('select id from orders_orders where workspace_id = ? and customer_phone ~>=~ ? and customer_phone ~<~ ?', ['2010', '201:']),
            'contacts' => $explain('select id from contacts_contacts where workspace_id = ? and phone ~>=~ ? and phone ~<~ ?', ['2010', '201:']),
            'like' => $explain('select id from contacts_contacts where workspace_id = ? and phone like ?', ['2010%']),
            'role' => (string) DB::scalar('select current_user'),
        ];
    });

    expect($plans['orders'])->toContain('orders_orders_phone_idx')->toMatch('/Index Cond: (?:(?!Filter:).)*~>=~/')
        ->and($plans['contacts'])->toContain('contacts_contacts_phone_prefix_idx')->toMatch('/Index Cond: (?:(?!Filter:).)*~>=~/')
        ->and($plans['like'])->toMatch('/Filter: .*~~/') // why the controllers don't use like
        ->and($plans['role'])->toBe($appRole);
});

describe('on a second shard', function (): void {
    beforeEach(function (): void {
        useSecondShard();
        config(['shards.placement' => 2]);
        $this->owner2 = ownerWithWorkspace('Shard Two');
        $this->ws2 = $this->owner2['workspace'];
    });

    afterEach(function (): void {
        app(TenantContext::class)->forget();
        if (! secondShardIsConfigured()) {
            DB::connection('shard_2_owner')->statement('truncate workspaces, workspaces_organizations cascade');
        }
        leaveSecondShard();
    });

    it("searches the workspace's own shard", function (): void {
        expect(shardOf($this->ws2)->getName())->toBe('shard_2');
        phoneOrder($this->ws2, '7', '٠١٠٥٥٥٥٥٥٥٥');

        expect(inboxAs($this->owner2['headers'])->getJson('/v1/contacts?phone=٠١٠٥')->assertOk()->json('data.0.phone'))->toBe('201055555555')
            ->and(inboxAs($this->owner2['headers'])->getJson('/v1/orders?phone=01055555555')->assertOk()->json('data.0.customer.phone'))->toBe('201055555555')
            ->and(inboxAs($this->owner2['headers'])->getJson('/v1/orders?phone=01012345678')->assertOk()->json('data'))->toBe([]);
    });
});
