<?php

declare(strict_types=1);

use App\Support\Events\IntegrationEvent;
use App\Support\Realtime\Realtime;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Modules\Campaigns\Infrastructure\Models\Campaign;
use Modules\WhatsApp\Application\ConnectNumber;
use Modules\WhatsApp\Application\Jobs\DrainBroadcast;
use Modules\WhatsApp\Application\Jobs\SendOutgoingMessage;
use Modules\WhatsApp\Domain\Provider;
use Modules\WhatsApp\Infrastructure\Models\WhatsAppNumber;
use Modules\Workspaces\Domain\WorkspaceRole;

/* One campaign's failures by cause (W32), and its creator told when it finishes (W64). */
beforeEach(function (): void {
    config(['trik.features.campaigns' => 'all']);
    Queue::fake([SendOutgoingMessage::class]);
    app()->instance(Realtime::class, new RecordingRealtime);
    $this->owner = ownerWithWorkspace('Failures Store');
    $this->ws = $this->owner['workspace'];
    $this->number = inWs($this->ws, fn (): WhatsAppNumber => app(ConnectNumber::class)->handle(Provider::Fake, 'PNID-CF', ['api_key' => 'k']));
    $this->campaign = inWs($this->ws, fn (): Campaign => Campaign::query()->create(['id' => (string) Str::uuid7(),
        'name' => 'Winter', 'number_id' => $this->number->id, 'template_name' => 'winter', 'template_language' => 'ar',
        'template_category' => 'marketing', 'created_by' => $this->owner['user']->id,
    ]));
});

/** @param array<string, mixed>|null $error */
function cfSend(string $ws, string $number, string $campaign, string $status, ?array $error): void
{
    inWs($ws, fn () => DB::table('whatsapp_broadcast_sends')->insert([
        'id' => (string) Str::uuid7(), 'workspace_id' => $ws, 'number_id' => $number, 'broadcast_id' => $campaign,
        'contact_phone' => '2010'.random_int(10000000, 99999999), 'template' => 'winter', 'status' => $status,
        'error' => $error === null ? null : json_encode($error), 'created_at' => now(),
    ]));
}

it('groups the failed messages by cause, Meta\'s codes and Trik\'s own, biggest first', function (): void {
    foreach ([['provider_errors' => [['code' => 131049, 'title' => 'limit']]], ['provider_errors' => [['code' => 131049]]], ['provider_errors' => [['code' => 131026]]],
        ['code' => 'contact-blocked', 'message' => 'x'], ['code' => 'weird'], DrainBroadcast::IN_DOUBT] as $error) {
        cfSend($this->ws, $this->number->id, $this->campaign->id, 'failed', $error);
    }
    cfSend($this->ws, $this->number->id, $this->campaign->id, 'delivered', null);

    $res = inboxAs($this->owner['headers'])->getJson("/v1/campaigns/{$this->campaign->id}/failures")->assertOk()->assertJsonPath('meta.failed', 6);
    expect($res->json('data.0'))->toBe(['cause' => 'marketing_limit', 'count' => 2, 'codes' => [['code' => '131049', 'count' => 2]]])
        ->and(collect($res->json('data'))->pluck('count', 'cause')->all())->toBe(['marketing_limit' => 2, 'blocked' => 1, 'may_have_arrived' => 1, 'not_on_whatsapp' => 1, 'other' => 1]);
});

it('keeps it to the workspace and the permission', function (): void {
    $other = ownerWithWorkspace('Other');
    inboxAs($other['headers'])->getJson("/v1/campaigns/{$this->campaign->id}/failures")->assertNotFound();
    $confirmer = teammate($this->ws, WorkspaceRole::ConfirmationAgent);
    inboxAs($confirmer['headers'])->getJson("/v1/campaigns/{$this->campaign->id}/failures")->assertForbidden();
    inboxAs($this->owner['headers'])->getJson('/v1/campaigns/'.Str::uuid7().'/failures')->assertNotFound();
});

it('tells whoever made the campaign that it finished', function (): void {
    inWs($this->ws, fn () => event(new IntegrationEvent($this->ws, 'campaign.completed', ['campaign' => ['id' => $this->campaign->id, 'name' => 'Winter']])));
    inboxAs($this->owner['headers'])->getJson('/v1/notifications?kind=system')->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.event', 'campaign_finished')->assertJsonPath('data.0.data.status', 'completed')->assertJsonPath('data.0.data.campaign_name', 'Winter');
});
