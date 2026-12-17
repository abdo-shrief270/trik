<?php

declare(strict_types=1);

use App\Support\Http\HostResolver;
use App\Support\Http\StaticHostResolver;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Modules\Addresses\Domain\Address;
use Modules\Automations\Application\Jobs\AdvanceRun;
use Modules\Contacts\Application\ContactConsents;
use Modules\Contacts\Application\ContactDirectory;
use Modules\Contacts\Domain\ConsentPurpose;
use Modules\Contacts\Domain\ConsentSource;
use Modules\Orders\Application\ManageOrder;
use Modules\Orders\Application\OrderInput;
use Modules\Orders\Application\OrderItemInput;
use Modules\Orders\Application\RecordOrder;
use Modules\Orders\Domain\OrderSource;
use Modules\Orders\Domain\OrderStatus;
use Modules\Workspaces\Domain\WorkspaceRole;
use Modules\Workspaces\Infrastructure\Models\WorkspaceMember;

require_once __DIR__.'/../AutomationsHelpers.php';
require_once __DIR__.'/../../../Commerce/tests/StoreApiHelpers.php';

/** Records an order and returns its id. */
function autoOrder(string $ws, string $id, string $phone, ?DateTimeInterface $placedAt = null): string
{
    $input = new OrderInput(OrderSource::Shopify, $id, '#'.$id, $phone, 'Mona Ali', new Address(raw: '12 شارع التحرير، الدقي، الجيزة'),
        [new OrderItemInput('فستان', 1, 90000, 'DRESS-1')], $placedAt ?? now(), shipping: 5000);

    return (string) inWs($ws, fn () => app(RecordOrder::class)->handle($input)->id);
}

function autoMove(string $ws, string $orderId, OrderStatus ...$to): void
{
    foreach ($to as $status) {
        inWs($ws, fn () => app(ManageOrder::class)->moveById($orderId, $status, null, 'agent'));
    }
}

function autoMarketingOk(string $ws, string $phone): string
{
    return (string) inWs($ws, function () use ($phone): string {
        $id = (string) app(ContactDirectory::class)->idForPhone($phone);
        app(ContactConsents::class)->grant($id, ConsentPurpose::Marketing, ConsentSource::Manual, null, true);

        return $id;
    });
}

beforeEach(function (): void {
    config(['campaigns.quiet_hours' => '22:00-09:00', 'campaigns.timezone' => 'Africa/Cairo']);
    $this->travelTo(CarbonImmutable::parse('2026-12-15 12:00', 'Africa/Cairo')); // noon in Cairo
    $this->a = autoWorkspace();
});

it('messages a customer when their order ships: a utility template outside the window, its cost estimated', function (): void {
    $id = autoLive($this->a['headers'], ['trigger' => ['type' => 'order_shipped'], 'steps' => [
        ['id' => 'tell', 'type' => 'send_template', 'template' => ['name' => 'order_update', 'language' => 'ar', 'params' => ['{{contact.first_name}}', '{{order.number}}']]],
    ]], 'Shipping updates');
    $order = autoOrder($this->a['ws'], 'AU-S1', '01022220001');
    expect(autoRuns($this->a['ws']))->toBe([]);

    autoMove($this->a['ws'], $order, OrderStatus::Confirmed, OrderStatus::Shipped);

    $sent = autoSent($this->a['ws'], '201022220001');
    expect($sent)->toHaveCount(1)
        ->and($sent[0]['body']['template']['name'])->toBe('order_update')
        ->and($sent[0]['body']['template']['components'][0]['parameters'])->toEqual([['type' => 'text', 'text' => 'Mona'], ['type' => 'text', 'text' => '#AU-S1']]);
    $run = autoRuns($this->a['ws'], $id)[0];
    $step = autoSteps($this->a['ws'], $run->id)[0];
    expect($run->status)->toBe('completed')->and($run->trigger_key)->toBe("order:{$order}:order_shipped")
        ->and((int) $step->cost_micros)->toBeGreaterThan(0)
        ->and(json_decode((string) $step->outcome, true))->toMatchArray(['category' => 'utility', 'template' => 'order_update']);

    // the same event again (a retry) starts nothing new
    inWs($this->a['ws'], fn () => DB::table('orders_orders')->where('id', $order)->update(['status' => 'confirmed']));
    autoMove($this->a['ws'], $order, OrderStatus::Shipped);
    expect(autoRuns($this->a['ws'], $id))->toHaveCount(1);
});

it('waits, then sends; a new order ends the journey before it speaks', function (): void {
    $id = autoLive($this->a['headers'], ['trigger' => ['type' => 'order_delivered'], 'exit' => ['on_order' => true], 'settings' => ['purpose' => 'marketing'],
        'steps' => [
            ['id' => 'wait', 'type' => 'wait', 'minutes' => 4320],
            ['id' => 'back', 'type' => 'send_template', 'template' => ['name' => 'come_back', 'language' => 'ar', 'params' => ['{{contact.first_name}}']]],
        ]], 'Re-order');
    $one = autoOrder($this->a['ws'], 'AU-R1', '01022220002');
    $two = autoOrder($this->a['ws'], 'AU-R2', '01022220003');
    autoMarketingOk($this->a['ws'], '201022220002');
    autoMarketingOk($this->a['ws'], '201022220003');
    autoMove($this->a['ws'], $one, OrderStatus::Confirmed, OrderStatus::Shipped, OrderStatus::Delivered);
    autoMove($this->a['ws'], $two, OrderStatus::Confirmed, OrderStatus::Shipped, OrderStatus::Delivered);

    $runs = autoRuns($this->a['ws'], $id);
    expect(array_column($runs, 'status'))->toBe(['waiting', 'waiting']);

    $this->travel(1)->day();
    autoOrder($this->a['ws'], 'AU-R3', '01022220003'); // the second customer orders again
    autoTick($this->a['ws']); // nothing is due yet
    expect(autoSent($this->a['ws'], '201022220002'))->toBe([]);

    $this->travel(2)->days();
    $this->travel(1)->minutes();
    autoTick($this->a['ws']);

    expect(autoSent($this->a['ws'], '201022220002'))->toHaveCount(1)
        ->and(autoSent($this->a['ws'], '201022220003'))->toBe([]);
    $after = collect(autoRuns($this->a['ws'], $id))->keyBy('id');
    expect($after[$runs[0]->id]->status)->toBe('completed')
        ->and($after[$runs[1]->id]->status)->toBe('exited')->and($after[$runs[1]->id]->exit_reason)->toBe('ordered')
        ->and(array_column(autoSteps($this->a['ws'], $runs[0]->id), 'status'))->toBe(['done', 'done']);

    // a tick again does nothing (each step once)
    autoTick($this->a['ws']);
    expect(autoSent($this->a['ws'], '201022220002'))->toHaveCount(1);
});

it('holds marketing until quiet hours end, skips it without consent, and stops at the budget', function (): void {
    $id = autoLive($this->a['headers'], ['trigger' => ['type' => 'keyword', 'keywords' => ['offers']], 'settings' => ['purpose' => 'marketing'],
        'steps' => [['id' => 'offer', 'type' => 'send_template', 'template' => ['name' => 'come_back', 'language' => 'ar', 'params' => ['{{contact.first_name}}']]]]], 'Offers');

    // no consent: skipped, and said why
    autoWrites($this->a['number'], '201022220004', 'offers');
    $run = autoRuns($this->a['ws'], $id)[0];
    expect(autoSteps($this->a['ws'], $run->id)[0]->code)->toBe('opted-out')->and(autoSent($this->a['ws'], '201022220004'))->toBe([]);

    // 23:00 in Cairo: held until 09:00
    autoMarketingOk($this->a['ws'], '201022220004');
    $this->travelTo(CarbonImmutable::parse('2026-12-15 23:00', 'Africa/Cairo'));
    autoWrites($this->a['number'], '201022220004', 'any offers?');
    $held = autoRuns($this->a['ws'], $id)[1];
    expect($held->status)->toBe('waiting')
        ->and(CarbonImmutable::parse($held->next_at)->setTimezone('Africa/Cairo')->format('Y-m-d H:i'))->toBe('2026-12-16 09:00')
        ->and(autoSent($this->a['ws'], '201022220004'))->toBe([]);
    $this->travelTo(CarbonImmutable::parse('2026-12-16 09:01', 'Africa/Cairo'));
    autoTick($this->a['ws']);
    expect(autoSent($this->a['ws'], '201022220004'))->toHaveCount(1);

    // the marketing budget's hard stop (#560)
    inboxAs($this->a['headers'])->putJson('/v1/message-costs/budget', ['categories' => ['marketing' => 1], 'hard_stop_marketing' => true])->assertOk();
    autoMarketingOk($this->a['ws'], '201022220004');
    $this->travel(1)->day();
    autoWrites($this->a['number'], '201022220004', 'offers please');
    $last = collect(autoRuns($this->a['ws'], $id))->last();
    expect(autoSteps($this->a['ws'], $last->id)[0]->code)->toBe('message-budget-reached')
        ->and(autoSent($this->a['ws'], '201022220004'))->toHaveCount(1);
});

it('tags, notes and hands off; tags it adds never start another automation', function (): void {
    $vip = inboxAs($this->a['headers'])->postJson('/v1/inbox/tags', ['name' => 'VIP', 'color' => 'purple'])->assertCreated()->json('data.id');
    $warm = inboxAs($this->a['headers'])->postJson('/v1/inbox/tags', ['name' => 'Warm', 'color' => 'red'])->assertCreated()->json('data.id');
    $onVip = autoLive($this->a['headers'], ['trigger' => ['type' => 'contact_tagged', 'tag_id' => $vip], 'steps' => [
        ['id' => 'thanks', 'type' => 'send_text', 'text' => ['ar' => 'شكراً يا {{contact.first_name}}']],
        ['id' => 'warm', 'type' => 'tag', 'tag_id' => $warm],
        ['id' => 'note', 'type' => 'create_note', 'text' => 'VIP: call {{contact.name}} this week'],
    ]], 'VIP thanks');
    $onWarm = autoLive($this->a['headers'], ['trigger' => ['type' => 'contact_tagged', 'tag_id' => $warm], 'steps' => [
        ['id' => 'x', 'type' => 'send_text', 'text' => ['ar' => 'storm']],
    ]], 'Warm');
    autoWrites($this->a['number'], '201022220005', 'السلام عليكم');
    $conversation = inboxAs($this->a['headers'])->getJson('/v1/inbox/conversations')->json('data.0.id');

    inboxAs($this->a['headers'])->patchJson("/v1/inbox/conversations/{$conversation}", ['tag_ids' => [$vip]])->assertOk();

    expect(array_map(fn (array $m): string => $m['body']['text']['body'], autoSent($this->a['ws'], '201022220005')))->toBe(['شكراً يا Mona'])
        ->and(autoRuns($this->a['ws'], $onWarm))->toBe([])
        ->and(inboxAs($this->a['headers'])->getJson("/v1/inbox/conversations/{$conversation}")->json('data.tags.*.id'))->toEqualCanonicalizing([$vip, $warm]);
    $notes = inWs($this->a['ws'], fn () => DB::table('inbox_notes')->where('conversation_id', $conversation)->pluck('body')->all());
    expect($notes)->toBe(['[VIP thanks] VIP: call Mona Ali this week'])
        ->and(autoRuns($this->a['ws'], $onVip)[0]->status)->toBe('completed');
});

it('calls a webhook once through the safe client, with the phone only for a publisher who sees phones', function (): void {
    app()->instance(HostResolver::class, new StaticHostResolver(['*' => ['93.184.216.34']]));
    Http::fake(['hooks.seller.example/*' => Http::response(['ok' => true])]);
    $id = autoLive($this->a['headers'], ['trigger' => ['type' => 'keyword', 'keywords' => ['refund']], 'steps' => [
        ['id' => 'hook', 'type' => 'webhook', 'url' => 'https://hooks.seller.example/trik'],
        ['id' => 'ok', 'type' => 'send_text', 'text' => ['en' => 'We got it']],
    ]], 'Refund hook');

    autoWrites($this->a['number'], '201022220006', 'refund please');

    Http::assertSentCount(1);
    Http::assertSent(fn (HttpRequest $r): bool => $r->url() === 'https://hooks.seller.example/trik'
        && $r['automation']['id'] === $id && $r['keyword'] === 'refund' && $r['contact']['phone'] === '201022220006' && $r->hasHeader('Trik-Run-Id'));
    $run = autoRuns($this->a['ws'], $id)[0];
    expect(array_column(autoSteps($this->a['ws'], $run->id), 'status'))->toBe(['done', 'done'])
        ->and($run->status)->toBe('completed');

    // a private address is refused at publish time
    app()->instance(HostResolver::class, new StaticHostResolver(['*' => ['10.0.0.7']]));
    $bad = autoCreate($this->a['headers'], ['trigger' => ['type' => 'keyword', 'keywords' => ['x']], 'steps' => [['id' => 'hook', 'type' => 'webhook', 'url' => 'https://internal.example/']]])->json('data.id');
    inboxAs($this->a['headers'])->postJson("/v1/automations/{$bad}/publish")->assertUnprocessable()->assertJsonPath('code', 'definition-invalid')
        ->assertJsonStructure(['errors' => ['definition.steps.0.url']]);
});

it('reminds abandoned carts from the tick once each, and exits when the cart is bought', function (): void {
    config(['trik.features.commerce' => 'all', 'trik.features.commerce_custom' => 'all']);
    [, $key] = customStore($this->a);
    $id = autoLive($this->a['headers'], ['trigger' => ['type' => 'cart_abandoned', 'after_minutes' => 60], 'steps' => [
        ['id' => 'remind', 'type' => 'send_template', 'template' => ['name' => 'order_update', 'language' => 'ar', 'params' => ['{{contact.first_name}}', '{{cart.url}}']]],
    ]], 'Carts');
    storeApi($key, 'POST', 'carts', ['carts' => [
        ['external_id' => 'cart-1', 'phone' => '01022220007', 'name' => 'Mona Ali', 'total' => 47500, 'items' => [['title' => 'Linen dress', 'quantity' => 1]], 'recovery_url' => 'https://shop.example/cart/1'],
        ['external_id' => 'cart-2', 'total' => 1000, 'items' => [['title' => 'Scarf', 'quantity' => 1]]], // no phone: nobody to remind
    ]])->assertSuccessful();
    inWs($this->a['ws'], fn () => DB::table('commerce_carts')->update(['source_updated_at' => now()])); // the test's clock, not the database's

    autoTick($this->a['ws']); // too early
    expect(autoRuns($this->a['ws'], $id))->toBe([]);

    $this->travel(90)->minutes();
    autoTick($this->a['ws']);
    autoTick($this->a['ws']);

    $sent = autoSent($this->a['ws'], '201022220007');
    expect($sent)->toHaveCount(1)
        ->and($sent[0]['body']['template']['components'][0]['parameters'][1]['text'])->toBe('https://shop.example/cart/1')
        ->and(autoRuns($this->a['ws'], $id))->toHaveCount(1);
});

it('starts a win-back journey for customers whose last order was the given days ago, once a day', function (): void {
    $id = autoLive($this->a['headers'], ['trigger' => ['type' => 'customer_inactive', 'days' => 30], 'settings' => ['once_per_contact' => true], 'steps' => [
        ['id' => 'miss', 'type' => 'send_template', 'template' => ['name' => 'order_update', 'language' => 'ar', 'params' => ['{{contact.first_name}}', 'x']]],
    ]], 'Win-back');
    autoOrder($this->a['ws'], 'AU-W1', '01022220008', now()->subDays(30)->startOfDay()->addHours(3));
    autoOrder($this->a['ws'], 'AU-W2', '01022220009', now()->subDays(30)->startOfDay()->addHours(3));
    autoOrder($this->a['ws'], 'AU-W3', '01022220009', now()->subDays(2)); // ordered since

    autoTick($this->a['ws']);
    autoTick($this->a['ws']);

    expect(autoSent($this->a['ws'], '201022220008'))->toHaveCount(1)
        ->and(autoSent($this->a['ws'], '201022220009'))->toBe([])
        ->and(autoRuns($this->a['ws'], $id))->toHaveCount(1);
});

it('starts a win-back run for every customer of the day, not only the first (one trigger key each)', function (): void {
    $id = autoLive($this->a['headers'], ['trigger' => ['type' => 'customer_inactive', 'days' => 30], 'steps' => [
        ['id' => 'miss', 'type' => 'send_template', 'template' => ['name' => 'order_update', 'language' => 'ar', 'params' => ['{{contact.first_name}}', 'x']]],
    ]], 'Win-back');
    foreach (['01022220021', '01022220022', '01022220023'] as $i => $phone) {
        autoOrder($this->a['ws'], 'AU-WB'.$i, $phone, now()->subDays(30)->startOfDay()->addHours(3));
    }

    autoTick($this->a['ws']);
    autoTick($this->a['ws']);

    expect(autoRuns($this->a['ws'], $id))->toHaveCount(3);
    foreach (['201022220021', '201022220022', '201022220023'] as $phone) {
        expect(autoSent($this->a['ws'], $phone))->toHaveCount(1);
    }
});

it('pages a big win-back day through jobs instead of stopping at a cap', function (): void {
    config(['automations.scheduled_batch' => 2]);
    $id = autoLive($this->a['headers'], ['trigger' => ['type' => 'customer_inactive', 'days' => 30], 'steps' => [
        ['id' => 'tag', 'type' => 'wait', 'minutes' => 60],
    ]], 'Win-back');
    foreach (['01022220031', '01022220032', '01022220033', '01022220034', '01022220035'] as $i => $phone) {
        autoOrder($this->a['ws'], 'AU-WP'.$i, $phone, now()->subDays(30)->startOfDay()->addHours(3));
    }

    autoTick($this->a['ws']);
    autoTick($this->a['ws']);

    expect(autoRuns($this->a['ws'], $id))->toHaveCount(5);
});

it('starts a "contact tagged" run for each customer tagged in the same minute', function (): void {
    $vip = inboxAs($this->a['headers'])->postJson('/v1/inbox/tags', ['name' => 'VIP', 'color' => 'purple'])->assertCreated()->json('data.id');
    $id = autoLive($this->a['headers'], ['trigger' => ['type' => 'contact_tagged', 'tag_id' => $vip], 'steps' => [
        ['id' => 'thanks', 'type' => 'send_text', 'text' => ['ar' => 'شكراً']],
    ]], 'VIP thanks');
    autoWrites($this->a['number'], '201022220041', 'السلام عليكم');
    autoWrites($this->a['number'], '201022220042', 'السلام عليكم');
    foreach (inboxAs($this->a['headers'])->getJson('/v1/inbox/conversations')->json('data.*.id') as $conversation) {
        inboxAs($this->a['headers'])->patchJson("/v1/inbox/conversations/{$conversation}", ['tag_ids' => [$vip]])->assertOk();
    }

    expect(autoRuns($this->a['ws'], $id))->toHaveCount(2)
        ->and(autoSent($this->a['ws'], '201022220041'))->toHaveCount(1)
        ->and(autoSent($this->a['ws'], '201022220042'))->toHaveCount(1);
});

it('acts within the publisher\'s permissions as they are now: a publisher who left fails the step, and loses the phone', function (): void {
    app()->instance(HostResolver::class, new StaticHostResolver(['*' => ['93.184.216.34']]));
    Http::fake(['hooks.seller.example/*' => Http::response(['ok' => true])]);
    $admin = teammate($this->a['ws'], WorkspaceRole::Admin);
    $vip = inboxAs($this->a['headers'])->postJson('/v1/inbox/tags', ['name' => 'VIP', 'color' => 'purple'])->assertCreated()->json('data.id');
    $tagger = autoLive($admin['headers'], ['trigger' => ['type' => 'keyword', 'keywords' => ['vip']], 'steps' => [
        ['id' => 'tag', 'type' => 'tag', 'tag_id' => $vip],
    ]], 'Tagger');
    autoLive($admin['headers'], ['trigger' => ['type' => 'keyword', 'keywords' => ['refund']], 'steps' => [
        ['id' => 'hook', 'type' => 'webhook', 'url' => 'https://hooks.seller.example/trik'],
    ]], 'Hook');

    // demoted to marketer: no longer sees phones, can't tag by hand
    WorkspaceMember::query()->where('workspace_id', $this->a['ws'])->where('user_id', $admin['user']->id)->update(['role' => WorkspaceRole::Marketer->value]);
    autoWrites($this->a['number'], '201022220051', 'refund');
    Http::assertSent(fn (HttpRequest $r): bool => $r['contact']['id'] !== null && ! array_key_exists('phone', $r['contact']));

    // left the workspace
    WorkspaceMember::query()->where('workspace_id', $this->a['ws'])->where('user_id', $admin['user']->id)->delete();
    autoWrites($this->a['number'], '201022220052', 'vip');
    $run = autoRuns($this->a['ws'], $tagger)[0];
    expect($run->status)->toBe('failed')
        ->and(autoSteps($this->a['ws'], $run->id)[0]->code)->toBe('publisher-missing-permission')
        ->and(inWs($this->a['ws'], fn () => DB::table('inbox_conversation_tags')->count()))->toBe(0)
        ->and(inboxAs($this->a['headers'])->getJson("/v1/automations/{$tagger}")->json('data.last_error.code'))->toBe('publisher-missing-permission');
});

it('fails a run whose job gave up instead of waking it for ever', function (): void {
    $id = autoLive($this->a['headers'], ['trigger' => ['type' => 'keyword', 'keywords' => ['hello']], 'steps' => [
        ['id' => 'w', 'type' => 'wait', 'minutes' => 10],
        ['id' => 'hi', 'type' => 'send_text', 'text' => ['en' => 'Hi there']],
    ]], 'Rule');
    autoWrites($this->a['number'], '201022220053', 'hello');
    $run = autoRuns($this->a['ws'], $id)[0];
    expect($run->status)->toBe('waiting');

    inWs($this->a['ws'], fn () => (new AdvanceRun($run->id))->failed(new RuntimeException('provider down')));

    $run = autoRuns($this->a['ws'], $id)[0];
    expect($run->status)->toBe('failed')
        ->and(json_decode((string) $run->error, true)['code'])->toBe('error');
    $this->travel(11)->minutes();
    autoTick($this->a['ws']);
    expect(autoSent($this->a['ws'], '201022220053'))->toBe([]);
});

describe('on a second shard', function (): void {
    beforeEach(function (): void {
        $this->shard2 = useSecondShard();
        config(['shards.placement' => 2]);
        $this->b = autoWorkspace('Shard Two');
    });

    afterEach(function (): void {
        app(TenantContext::class)->forget();
        if (! secondShardIsConfigured()) {
            DB::connection('shard_2_owner')->statement('truncate workspaces, workspaces_organizations cascade');
        }
        leaveSecondShard();
    });

    it('keeps automations and runs on the workspace\'s shard, answers there and wakes waits there', function (): void {
        expect(shardOf($this->b['ws'])->getName())->toBe('shard_2');
        $id = autoLive($this->b['headers'], ['trigger' => ['type' => 'keyword', 'keywords' => ['hello']], 'steps' => [
            ['id' => 'w', 'type' => 'wait', 'minutes' => 10],
            ['id' => 'hi', 'type' => 'send_text', 'text' => ['en' => 'Hi there']],
        ]], 'Shard rule');

        autoWrites($this->b['number'], '201022220010', 'hello');
        $this->travel(11)->minutes();
        autoTick($this->b['ws']);

        expect(autoSent($this->b['ws'], '201022220010'))->toHaveCount(1)
            ->and(inWs($this->b['ws'], fn () => $this->shard2->table('automations_runs')->where('automation_id', $id)->value('status')))->toBe('completed')
            ->and(DB::connection('owner')->table('automations_automations')->where('id', $id)->count())->toBe(0);
    });
});
