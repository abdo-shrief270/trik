<?php

declare(strict_types=1);

use App\Support\Http\Problem;
use App\Support\Realtime\Realtime;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Modules\Addresses\Domain\Address;
use Modules\Addresses\Domain\Governorate;
use Modules\Contacts\Application\ContactConsents;
use Modules\Contacts\Application\SegmentCompiler;
use Modules\Contacts\Application\Segments;
use Modules\Contacts\Domain\ConsentPurpose;
use Modules\Contacts\Domain\ConsentSource;
use Modules\Orders\Application\OrderInput;
use Modules\Orders\Application\OrderItemInput;
use Modules\Orders\Application\RecordOrder;
use Modules\Orders\Domain\OrderSource;
use Modules\WhatsApp\Application\Jobs\SendOutgoingMessage;
use Modules\Workspaces\Domain\WorkspaceRole;

/** Dynamic segments (#75, #124): the DSL, its safe compile, live counts, members, and campaigns/automations audiences. */
function segContact(string $ws, string $phone, array $fields = []): string
{
    return (string) inWs($ws, function () use ($ws, $phone, $fields): string {
        $id = (string) Str::uuid7();
        DB::table('contacts_contacts')->insert([
            'id' => $id, 'workspace_id' => $ws, 'phone' => $phone, 'created_at' => now(), 'updated_at' => now(),
            ...array_map(fn ($v) => is_array($v) ? json_encode($v) : $v, $fields),
        ]);

        return $id;
    });
}

function segOrder(string $ws, string $phone, int $price, string $sku = 'SKU-1', ?string $status = null, string $governorate = 'C'): string
{
    return (string) inWs($ws, function () use ($phone, $price, $sku, $status, $governorate): string {
        $order = app(RecordOrder::class)->handle(new OrderInput(OrderSource::Shopify, (string) Str::uuid(), '#'.random_int(1000, 99999), $phone, 'Mona',
            new Address(raw: '12 التحرير', governorate: Governorate::from($governorate)), [new OrderItemInput('فستان', 1, $price, $sku)], now()->subDay()));
        if ($status !== null) {
            DB::table('orders_orders')->where('id', $order->id)->update(['status' => $status, 'delivered_at' => $status === 'delivered' ? now() : null]);
        }

        return $order->id;
    });
}

function segCount(string $ws, array $definition): int
{
    return (int) inWs($ws, fn () => app(Segments::class)->count(app(Segments::class)->check($definition)));
}

function segMembers(string $ws, array $definition): array
{
    $ids = inWs($ws, fn () => app(Segments::class)->page(app(Segments::class)->check($definition), null, 100));
    sort($ids);

    return $ids;
}

beforeEach(function (): void {
    Queue::fake([SendOutgoingMessage::class]);
    app()->instance(Realtime::class, new RecordingRealtime);
    $o = ownerWithWorkspace();
    $this->ws = $o['workspace'];
    $this->h = $o['headers'];
});

it('filters by attributes, custom fields, orders, products, governorate and consent, the same in both compile modes', function (): void {
    inWs($this->ws, fn () => DB::table('contacts_attributes')->insert([
        ['id' => (string) Str::uuid7(), 'workspace_id' => $this->ws, 'key' => 'size', 'label' => 'Size', 'type' => 'text', 'position' => 1, 'created_at' => now(), 'updated_at' => now()],
        ['id' => (string) Str::uuid7(), 'workspace_id' => $this->ws, 'key' => 'age', 'label' => 'Age', 'type' => 'number', 'position' => 2, 'created_at' => now(), 'updated_at' => now()],
    ]));
    $mona = segContact($this->ws, '201000000001', ['name' => 'Mona Ali', 'email' => 'mona@example.test', 'attributes' => ['size' => 'XL', 'age' => 31]]);
    $sara = segContact($this->ws, '201000000002', ['name' => 'Sara', 'attributes' => ['size' => 'm', 'age' => 22]]);
    $omar = segContact($this->ws, '201000000003', ['name' => 'Omar', 'language' => 'en']);
    segOrder($this->ws, '201000000001', 150_000, 'DRESS', 'delivered', 'ALX');
    segOrder($this->ws, '201000000001', 50_000, 'SCARF');
    segOrder($this->ws, '201000000002', 20_000, 'SCARF', 'cancelled');
    inWs($this->ws, fn () => app(ContactConsents::class)->revoke($omar, ConsentPurpose::Marketing, ConsentSource::Manual, null));

    $cases = [
        [['match' => 'all', 'rules' => []], [$mona, $sara, $omar]],
        [['match' => 'all', 'rules' => [['field' => 'name', 'op' => 'contains', 'value' => 'mona']]], [$mona]],
        [['match' => 'all', 'rules' => [['field' => 'email', 'op' => 'exists']]], [$mona]],
        [['match' => 'all', 'rules' => [['field' => 'attribute.size', 'op' => 'eq', 'value' => 'xl']]], [$mona]],
        [['match' => 'all', 'rules' => [['field' => 'attribute.age', 'op' => 'gte', 'value' => 25]]], [$mona]],
        [['match' => 'all', 'rules' => [['field' => 'orders.count', 'op' => 'gte', 'value' => 2]]], [$mona]],
        [['match' => 'all', 'rules' => [['field' => 'orders.count', 'op' => 'eq', 'value' => 0]]], [$sara, $omar]], // cancelled orders don't count
        [['match' => 'all', 'rules' => [['field' => 'orders.delivered_value', 'op' => 'gte', 'value' => 100_000]]], [$mona]],
        [['match' => 'all', 'rules' => [['field' => 'orders.product', 'op' => 'bought', 'value' => 'scarf']]], [$mona]], // Sara's scarf order was cancelled
        [['match' => 'all', 'rules' => [['field' => 'orders.product', 'op' => 'not_bought', 'value' => 'DRESS']]], [$sara, $omar]],
        [['match' => 'all', 'rules' => [['field' => 'orders.governorate', 'op' => 'in', 'value' => ['ALX']]]], [$mona]],
        [['match' => 'all', 'rules' => [['field' => 'orders.last_order', 'op' => 'within_days', 'value' => 7]]], [$mona]],
        [['match' => 'all', 'rules' => [['field' => 'consent.marketing', 'op' => 'is', 'value' => 'revoked']]], [$omar]],
        [['match' => 'all', 'rules' => [['field' => 'consent.marketing', 'op' => 'is_not', 'value' => 'revoked']]], [$mona, $sara]],
        [['match' => 'any', 'rules' => [['field' => 'language', 'op' => 'eq', 'value' => 'en'], ['match' => 'all', 'rules' => [
            ['field' => 'name', 'op' => 'exists'], ['field' => 'orders.product', 'op' => 'not_bought', 'value' => 'DRESS'],
        ]]]], [$sara, $omar]],
    ];
    foreach ($cases as $i => [$definition, $expected]) {
        sort($expected);
        expect(segMembers($this->ws, $definition))->toBe($expected, "case {$i}")
            ->and(segCount($this->ws, $definition))->toBe(count($expected), "count {$i}");
        $perRow = inWs($this->ws, fn () => app(Segments::class)->check($definition));
        $among = inWs($this->ws, function () use ($perRow, $mona, $sara, $omar): array {
            $s = app(Segments::class)->create(['name' => 'tmp '.Str::random(6), 'definition' => $perRow], null);
            $ids = app(Segments::class)->among($s->id, [$mona, $sara, $omar]);
            $contains = array_values(array_filter([$mona, $sara, $omar], fn ($c) => app(Segments::class)->contains($s->id, $c)));
            sort($ids);
            sort($contains);

            return [$ids, $contains];
        });
        expect($among[0])->toBe($expected, "among {$i}")->and($among[1])->toBe($expected, "contains {$i}");
    }
});

it('keeps raw input out of the SQL', function (): void {
    segContact($this->ws, '201000000001', ['name' => "x'); drop table contacts_contacts; --"]);
    $evil = ['match' => 'all', 'rules' => [['field' => 'name', 'op' => 'contains', 'value' => "'); drop table contacts_contacts; --"]]];
    [$sql, $bindings] = inWs($this->ws, fn () => app(SegmentCompiler::class)->compile(app(Segments::class)->check($evil)));

    expect($sql)->not->toContain('drop table')->and($bindings)->toContain("'); drop table contacts_contacts; --")
        ->and(segCount($this->ws, $evil))->toBe(1);
});

it('rejects definitions outside the allow-list', function (array $definition, string $key): void {
    inboxAs($this->h)->postJson('/v1/crm/segments/preview', ['definition' => $definition])->assertUnprocessable()->assertJsonValidationErrors([$key]);
})->with([
    'unknown field' => [['match' => 'all', 'rules' => [['field' => 'phone; drop', 'op' => 'eq', 'value' => 1]]], 'definition.rules.0'],
    'wrong operator' => [['match' => 'all', 'rules' => [['field' => 'orders.count', 'op' => 'contains', 'value' => 1]]], 'definition.rules.0'],
    'unknown custom field' => [['match' => 'all', 'rules' => [['field' => 'attribute.nope', 'op' => 'eq', 'value' => 1]]], 'definition'],
    'bad governorate' => [['match' => 'all', 'rules' => [['field' => 'orders.governorate', 'op' => 'in', 'value' => ['EG-ALX']]]], 'definition.rules.0'],
    'bad match' => [['match' => 'xor', 'rules' => []], 'definition.match'],
]);

it('saves segments with live counts, lists their members and gates by permission', function (): void {
    segContact($this->ws, '201000000001', ['name' => 'Mona']);
    segContact($this->ws, '201000000002', ['name' => 'Sara']);
    $definition = ['match' => 'all', 'rules' => [['field' => 'name', 'op' => 'contains', 'value' => 'a']]];

    $s = inboxAs($this->h)->withHeader('Idempotency-Key', (string) Str::uuid())
        ->postJson('/v1/crm/segments', ['name' => 'Everyone A', 'definition' => $definition])->assertCreated()->json('data');
    expect($s['count'])->toBe(2);
    inboxAs($this->h)->withHeader('Idempotency-Key', (string) Str::uuid())
        ->postJson('/v1/crm/segments', ['name' => 'everyone a', 'definition' => $definition])->assertConflict()->assertJsonPath('code', 'segment-name-taken');

    $page = inboxAs($this->h)->getJson("/v1/crm/segments/{$s['id']}/contacts?per_page=1")->assertOk();
    expect($page->json('data'))->toHaveCount(1)->and($page->json('meta.next_after'))->toBeString();
    inboxAs($this->h)->getJson("/v1/crm/segments/{$s['id']}/contacts?after=".$page->json('meta.next_after'))->assertOk()->assertJsonCount(1, 'data');
    inboxAs($this->h)->postJson('/v1/crm/segments/preview', ['definition' => $definition])->assertOk()->assertJsonPath('data.count', 2);
    inboxAs($this->h)->patchJson("/v1/crm/segments/{$s['id']}", ['definition' => ['match' => 'all', 'rules' => [['field' => 'name', 'op' => 'contains', 'value' => 'mon']]]])
        ->assertOk()->assertJsonPath('data.count', 1);

    $agent = teammate($this->ws, WorkspaceRole::Agent);
    inboxAs($agent['headers'])->getJson('/v1/crm/segments')->assertForbidden();
    $marketer = teammate($this->ws, WorkspaceRole::Marketer);
    inboxAs($marketer['headers'])->getJson('/v1/crm/segments')->assertOk()->assertJsonCount(1, 'data');

    $other = ownerWithWorkspace('Other');
    inboxAs($other['headers'])->getJson("/v1/crm/segments/{$s['id']}")->assertNotFound();
    inboxAs($other['headers'])->deleteJson("/v1/crm/segments/{$s['id']}")->assertNotFound();

    inboxAs($this->h)->deleteJson("/v1/crm/segments/{$s['id']}")->assertNoContent();
    inboxAs($this->h)->getJson('/v1/crm/segments')->assertOk()->assertJsonCount(0, 'data');
});

it('is off without the crm feature', function (): void {
    config(['trik.features.crm' => 'none']);
    inboxAs($this->h)->getJson('/v1/crm/segments')->assertNotFound();
});

it('answers 503 when a count runs past its time limit', function (): void {
    config(['contacts.segments.timeout_ms' => 100]);
    expect(fn () => inWs($this->ws, fn () => app(Segments::class)->bounded(fn () => DB::select('select pg_sleep(0.5)'))))
        ->toThrow(fn (Problem $e) => expect($e->status)->toBe(503)->and($e->problemCode)->toBe('segment-timeout'));
    // the previous limit is back for the rest of the request
    expect(DB::selectOne("select current_setting('statement_timeout') as t")->t)->not->toBe('100ms');
});

it('gives segment statements enough work_mem for their id sets to stay hashed, then puts it back', function (): void {
    config(['contacts.segments.work_mem_mb' => 48]);
    $before = DB::selectOne("select current_setting('work_mem') as m")->m;
    $inside = inWs($this->ws, fn () => app(Segments::class)->bounded(fn () => DB::selectOne("select current_setting('work_mem') as m")->m));
    expect($inside)->toBe('48MB');
    // inside a caller's transaction too: the caller's value is back after the segment's statement
    DB::transaction(function () use ($before): void {
        inWs($this->ws, fn () => app(Segments::class)->bounded(fn () => DB::select('select 1')));
        expect(DB::selectOne("select current_setting('work_mem') as m")->m)->toBe($before);
    });
});

it("bounds a campaign audience's count over a segment with the segments' time limit", function (): void {
    $s = inboxAs($this->h)->withHeader('Idempotency-Key', (string) Str::uuid())
        ->postJson('/v1/crm/segments', ['name' => 'Bounded', 'definition' => ['match' => 'all', 'rules' => [['field' => 'orders.count', 'op' => 'gte', 'value' => 1]]]])
        ->assertCreated()->json('data');
    $timeouts = [];
    DB::listen(function ($q) use (&$timeouts): void {
        if (str_contains($q->sql, 'statement_timeout')) {
            $timeouts[] = $q->sql;
        }
    });
    inWs($this->ws, function () use ($s): void {
        app(ContactConsents::class)->audienceCount(ConsentPurpose::Marketing, segmentId: $s['id']);
        app(ContactConsents::class)->audienceCount(ConsentPurpose::Utility, segmentId: $s['id']);
        app(ContactConsents::class)->audienceByCountryCode(ConsentPurpose::Marketing, ['20'], segmentId: $s['id']);
    });
    expect(count(array_filter($timeouts, fn (string $sql) => str_starts_with($sql, 'set local statement_timeout'))))->toBe(3);

    $timeouts = [];
    inWs($this->ws, fn () => app(ContactConsents::class)->audienceCount(ConsentPurpose::Marketing)); // no segment: as before
    expect($timeouts)->toBe([]);
});

it('counts saving a segment against the preview budget', function (): void {
    config(['contacts.segments.previews_per_minute' => 1]);
    $post = fn (string $name) => inboxAs($this->h)->withHeader('Idempotency-Key', (string) Str::uuid())
        ->postJson('/v1/crm/segments', ['name' => $name, 'definition' => ['match' => 'all', 'rules' => []]]);
    $post('One')->assertCreated();
    $post('Two')->assertStatus(429)->assertJsonPath('code', 'too-many-requests');
});
