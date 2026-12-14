<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Modules\Addresses\Domain\Address;
use Modules\Inbox\Domain\TagColor;
use Modules\Orders\Application\OrderInput;
use Modules\Orders\Application\OrderItemInput;
use Modules\Orders\Application\RecordOrder;
use Modules\Orders\Domain\OrderSource;
use Modules\Workspaces\Domain\WorkspaceRole;

/** Quick replies (#64): personal and shared, slash shortcuts, variables filled in from the customer and their order. */
beforeEach(function (): void {
    $this->inbox = inboxWithConversation();
    $this->ws = $this->inbox['workspace'];
    $this->c = $this->inbox['conversation'];
    $this->agent = teammate($this->ws, WorkspaceRole::Agent);
    $this->supervisor = teammate($this->ws, WorkspaceRole::Supervisor);
});

it('keeps personal quick replies to their owner and shared ones to managers', function (): void {
    $mine = inboxAs($this->agent['headers'])->postJson('/v1/inbox/quick-replies', ['title' => 'Hello', 'shortcut' => '/Hi', 'body_ar' => 'أهلاً {{customer_name}}'])
        ->assertCreated()->assertJsonPath('data.shared', false)->assertJsonPath('data.shortcut', 'hi')->assertJsonPath('data.owner_id', $this->agent['user']->id)->json('data.id');

    inboxAs($this->agent['headers'])->postJson('/v1/inbox/quick-replies', ['title' => 'Team', 'shortcut' => 'team', 'body_en' => 'x', 'shared' => true])
        ->assertForbidden()->assertJsonPath('code', 'missing-permission');
    $shared = inboxAs($this->supervisor['headers'])->postJson('/v1/inbox/quick-replies', ['title' => 'Shipping', 'shortcut' => 'شحن', 'body_ar' => 'الشحن خلال ٣ أيام', 'body_en' => 'Shipping takes 3 days', 'shared' => true])
        ->assertCreated()->assertJsonPath('data.shared', true)->json('data.id');

    // a shortcut is unique among the shared ones and among each person's own
    inboxAs($this->inbox['headers'])->postJson('/v1/inbox/quick-replies', ['title' => 'x', 'shortcut' => 'شحن', 'body_ar' => 'x', 'shared' => true])->assertConflict()->assertJsonPath('code', 'shortcut-taken');
    inboxAs($this->agent['headers'])->postJson('/v1/inbox/quick-replies', ['title' => 'x', 'shortcut' => 'hi', 'body_ar' => 'x'])->assertConflict();
    inboxAs($this->supervisor['headers'])->postJson('/v1/inbox/quick-replies', ['title' => 'x', 'shortcut' => 'hi', 'body_ar' => 'x'])->assertCreated();

    expect(inboxAs($this->agent['headers'])->getJson('/v1/inbox/quick-replies')->json('data.*.id'))->toEqualCanonicalizing([$mine, $shared])
        ->and(inboxAs($this->agent['headers'])->getJson('/v1/inbox/quick-replies?q=/ش')->json('data.*.id'))->toBe([$shared]);

    // someone else's personal one doesn't exist for you; a shared one needs the permission to change
    inboxAs($this->supervisor['headers'])->patchJson("/v1/inbox/quick-replies/{$mine}", ['title' => 'mine now'])->assertNotFound();
    inboxAs($this->supervisor['headers'])->deleteJson("/v1/inbox/quick-replies/{$mine}")->assertNotFound();
    inboxAs($this->agent['headers'])->patchJson("/v1/inbox/quick-replies/{$shared}", ['title' => 'x'])->assertForbidden();
    inboxAs($this->agent['headers'])->deleteJson("/v1/inbox/quick-replies/{$shared}")->assertForbidden();
    inboxAs($this->agent['headers'])->patchJson("/v1/inbox/quick-replies/{$mine}", ['shared' => true])->assertForbidden();
    inboxAs($this->agent['headers'])->patchJson("/v1/inbox/quick-replies/{$mine}", ['body_ar' => null])->assertUnprocessable();
    inboxAs($this->agent['headers'])->patchJson("/v1/inbox/quick-replies/{$mine}", ['title' => 'Hi there'])->assertOk()->assertJsonPath('data.title', 'Hi there');
    inboxAs($this->supervisor['headers'])->deleteJson("/v1/inbox/quick-replies/{$shared}")->assertNoContent();

    expect(inboxAs($this->inbox['headers'])->getJson('/v1/workspace/audit')->json('data.*.action'))->toContain('inbox.quick_reply_created', 'inbox.quick_reply_deleted');
});

it('checks what a quick reply holds', function (array $body): void {
    inboxAs($this->agent['headers'])->postJson('/v1/inbox/quick-replies', $body)->assertUnprocessable();
})->with([
    'no body' => [['title' => 'x', 'shortcut' => 'x']],
    'empty bodies' => [['title' => 'x', 'shortcut' => 'x', 'body_ar' => ' ', 'body_en' => '']],
    'a shortcut with spaces' => [['title' => 'x', 'shortcut' => 'a b', 'body_ar' => 'x']],
    'a long shortcut' => [['title' => 'x', 'shortcut' => str_repeat('a', 33), 'body_ar' => 'x']],
    'a long body' => [['title' => 'x', 'shortcut' => 'x', 'body_ar' => str_repeat('a', 4097)]],
]);

it('fills the variables in from the customer and their latest order, and counts the use', function (): void {
    inWs($this->ws, fn () => app(RecordOrder::class)->handle(new OrderInput(OrderSource::Shopify, '1001', '#1001', '01012345678', 'Mona Ali',
        new Address(raw: '12 التحرير'), [new OrderItemInput('فستان', 1, 90000)], now()->subDay(), trackingUrl: 'https://track.example/1001')));

    $id = inboxAs($this->agent['headers'])->postJson('/v1/inbox/quick-replies', ['title' => 'Order', 'shortcut' => 'order',
        'body_ar' => 'أهلاً {{customer_name}}، طلبك {{ order_number }} بـ {{order_total}}. تتبعه هنا: {{tracking_link}} {{unknown}}',
        'body_en' => 'Hi {{customer_name}}, order {{order_number}} ({{order_total}})'])->json('data.id');

    inboxAs($this->agent['headers'])->postJson("/v1/inbox/conversations/{$this->c}/quick-replies/{$id}/render")->assertOk()
        ->assertJsonPath('data.language', 'ar')
        ->assertJsonPath('data.text', 'أهلاً Mona، طلبك #1001 بـ 900 ج.م. تتبعه هنا: https://track.example/1001 {{unknown}}')
        ->assertJsonPath('data.missing', []);
    inboxAs($this->agent['headers'])->postJson("/v1/inbox/conversations/{$this->c}/quick-replies/{$id}/render", ['language' => 'en'])->assertOk()
        ->assertJsonPath('data.text', 'Hi Mona, order #1001 (900 EGP)');

    expect(inboxAs($this->agent['headers'])->getJson('/v1/inbox/quick-replies')->json('data.0.usage_count'))->toBe(2);
});

it('reports variables without a value and falls back to the other language', function (): void {
    $id = inboxAs($this->agent['headers'])->postJson('/v1/inbox/quick-replies', ['title' => 'Track', 'shortcut' => 'track', 'body_ar' => 'طلبك {{order_number}}: {{tracking_link}}'])->json('data.id');

    inboxAs($this->agent['headers'])->postJson("/v1/inbox/conversations/{$this->c}/quick-replies/{$id}/render", ['language' => 'en'])->assertOk()
        ->assertJsonPath('data.language', 'ar')
        ->assertJsonPath('data.text', 'طلبك :')
        ->assertJsonPath('data.missing', ['order_number', 'tracking_link']);
});

it('refuses to fill a quick reply in once the 24-hour window is closed', function (): void {
    $old = inboxWithConversation('Old Store', '201055555555', minutesAgo: 25 * 60);
    $id = inboxAs($old['headers'])->postJson('/v1/inbox/quick-replies', ['title' => 'x', 'shortcut' => 'x', 'body_ar' => 'x'])->json('data.id');

    inboxAs($old['headers'])->postJson("/v1/inbox/conversations/{$old['conversation']}/quick-replies/{$id}/render")
        ->assertConflict()->assertJsonPath('code', 'window-closed');
});

it('keeps quick replies inside their workspace', function (): void {
    $id = inboxAs($this->supervisor['headers'])->postJson('/v1/inbox/quick-replies', ['title' => 'x', 'shortcut' => 'x', 'body_ar' => 'x', 'shared' => true])->json('data.id');
    $other = inboxWithConversation('Other Store', '201099999999');

    expect(inboxAs($other['headers'])->getJson('/v1/inbox/quick-replies')->json('data'))->toBe([]);
    inboxAs($other['headers'])->patchJson("/v1/inbox/quick-replies/{$id}", ['title' => 'y'])->assertNotFound();
    inboxAs($other['headers'])->deleteJson("/v1/inbox/quick-replies/{$id}")->assertNotFound();
    inboxAs($other['headers'])->postJson("/v1/inbox/conversations/{$other['conversation']}/quick-replies/{$id}/render")->assertNotFound();
    inboxAs($other['headers'])->postJson("/v1/inbox/conversations/{$this->c}/quick-replies/{$id}/render")->assertNotFound();
    inboxAs(teammate($this->ws, WorkspaceRole::ReadOnly)['headers'])->getJson('/v1/inbox/quick-replies')->assertForbidden();
    expect(inWs($this->ws, fn () => DB::table('inbox_quick_replies')->value('usage_count')))->toBe(0)
        ->and(TagColor::ALL)->not->toContain('lime');
});
