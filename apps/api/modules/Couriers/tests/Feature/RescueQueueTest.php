<?php

declare(strict_types=1);

use App\Support\Realtime\Realtime;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Queue;
use Modules\Notifications\Infrastructure\Models\Notification;
use Modules\WhatsApp\Application\ConnectNumber;
use Modules\WhatsApp\Application\Jobs\SendOutgoingMessage;
use Modules\WhatsApp\Domain\Provider;
use Modules\WhatsApp\Infrastructure\Models\WhatsAppNumber;
use Modules\Workspaces\Domain\WorkspaceRole;

require_once __DIR__.'/../CouriersHelpers.php';

/*
 * The returns screen's delivery rescues (W9): one list of the open ones for the workspace; and the order's owner is
 * told when a delivery fails (W64).
 */
beforeEach(function (): void {
    config(['trik.couriers.fake.enabled' => true, 'trik.features.couriers' => 'all',
        'campaigns.quiet_hours' => '22:00-09:00', 'campaigns.timezone' => 'Africa/Cairo']);
    $this->travelTo(CarbonImmutable::parse('2026-12-15 12:00', 'Africa/Cairo'));
    Queue::fake([SendOutgoingMessage::class]);
    $this->realtime = new RecordingRealtime;
    app()->instance(Realtime::class, $this->realtime);
    $this->owner = ownerWithWorkspace('Rescue Queue Store');
    $this->ws = $this->owner['workspace'];
    $number = inWs($this->ws, fn (): WhatsAppNumber => app(ConnectNumber::class)->handle(Provider::Fake, 'PNID-RQ', ['api_key' => 'k']));
    deliver($number, customerWrites(pnid: 'PNID-RQ'));
    $res = cpConnect($this->owner['headers']);
    [$this->account, $this->secret] = [$res->json('data.id'), $res->json('data.webhook_secret')];
    inboxAs($this->owner['headers'])->putJson('/v1/couriers/settings', ['rescue' => ['enabled' => true, 'days' => 2]])->assertOk();
    $this->order = cpOrder($this->ws, 'RQ-1');
    $this->tracking = cpBook($this->owner['headers'], $this->order->id)->json('data.tracking_number');
    $this->agent = teammate($this->ws, WorkspaceRole::Agent);
});

it('lists the open rescues with the order, never the phone, and filters by status', function (): void {
    cpWebhook($this->account, $this->secret, [cpEvent($this->tracking, 'DELIVERY_FAILED', 'f1')])->assertOk();

    $res = inboxAs($this->agent['headers'])->getJson('/v1/couriers/rescues')->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.order_id', $this->order->id)->assertJsonPath('data.0.order_number', '#RQ-1')->assertJsonPath('data.0.customer_name', 'Mona')
        ->assertJsonPath('data.0.status', 'sent')->assertJsonPath('data.0.courier', 'fake');
    expect($res->getContent())->not->toContain('1012345678');
    inboxAs($this->agent['headers'])->getJson('/v1/couriers/rescues?status=expired')->assertOk()->assertJsonCount(0, 'data');
    inboxAs($this->agent['headers'])->getJson('/v1/couriers/rescues?status=sent')->assertOk()->assertJsonCount(1, 'data');
    inboxAs($this->agent['headers'])->getJson('/v1/couriers/rescues?status=nope')->assertUnprocessable();

    // another workspace sees none; the flag hides it
    $other = ownerWithWorkspace('Other');
    inboxAs($other['headers'])->getJson('/v1/couriers/rescues')->assertOk()->assertJsonCount(0, 'data');
    config(['trik.features.couriers' => 'none']);
    inboxAs($this->agent['headers'])->getJson('/v1/couriers/rescues')->assertNotFound();
});

it('needs the permission to see orders', function (): void {
    $custom = teammate($this->ws, WorkspaceRole::Custom);
    inboxAs($custom['headers'])->getJson('/v1/couriers/rescues')->assertForbidden();
});

it('tells the order\'s owner when a delivery fails', function (): void {
    inboxAs($this->owner['headers'])->patchJson("/v1/orders/{$this->order->id}", ['owner_id' => $this->agent['user']->id])->assertOk();
    cpWebhook($this->account, $this->secret, [cpEvent($this->tracking, 'DELIVERY_FAILED', 'f1')])->assertOk();

    inboxAs($this->agent['headers'])->getJson('/v1/notifications?kind=order')->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.event', 'delivery_failed')->assertJsonPath('data.0.target', ['type' => 'order', 'id' => $this->order->id])
        ->assertJsonPath('data.0.data.order_number', '#RQ-1')->assertJsonPath('data.0.actor', null);
    expect(inWs($this->ws, fn () => Notification::query()->where('user_id', $this->owner['user']->id)->count()))->toBe(0);
});
