<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Modules\WhatsApp\Infrastructure\Models\WhatsAppNumber;
use Modules\Workspaces\Domain\WorkspaceRole;

function waConnect(array $headers, string $externalId = 'fake-dc-1'): string
{
    return inboxAs($headers)->postJson('/v1/whatsapp/numbers', [
        'provider' => 'fake', 'external_id' => $externalId, 'credentials' => ['api_key' => 'x'],
    ])->assertCreated()->json('data.id');
}

it('disconnects a number: credentials wiped, still listed, nothing sent', function (): void {
    $owner = ownerWithWorkspace();
    $id = waConnect($owner['headers']);

    inboxAs($owner['headers'])->deleteJson("/v1/whatsapp/numbers/{$id}")->assertOk()->assertJsonPath('data.status', 'disconnected');

    $number = inWs($owner['workspace'], fn () => WhatsAppNumber::query()->findOrFail($id));
    expect($number->credentials)->toBe([])->and($number->webhookSecret())->toBeNull();

    inboxAs($owner['headers'])->getJson('/v1/whatsapp/numbers')->assertOk()->assertJsonPath('data.0.status', 'disconnected');
    inboxAs($owner['headers'] + ['Idempotency-Key' => (string) Str::uuid()])
        ->postJson("/v1/whatsapp/numbers/{$id}/messages", ['to' => '201012345678', 'type' => 'text', 'text' => 'hi'])
        ->assertStatus(409);

    // again: nothing changes
    inboxAs($owner['headers'])->deleteJson("/v1/whatsapp/numbers/{$id}")->assertOk()->assertJsonPath('data.status', 'disconnected');
});

it('stops taking webhooks for a disconnected number, even with its old secret', function (): void {
    $owner = ownerWithWorkspace();
    $id = waConnect($owner['headers']);
    $secret = (string) inWs($owner['workspace'], fn () => WhatsAppNumber::query()->findOrFail($id)->webhookSecret());

    inboxAs($owner['headers'])->deleteJson("/v1/whatsapp/numbers/{$id}")->assertOk();

    app('auth')->forgetGuards();
    $res = test()->flushHeaders()->withHeader('X-Trik-Webhook-Secret', $secret)->postJson("/webhooks/whatsapp/fake/{$id}", customerWrites());
    expect($res->status())->toBeGreaterThanOrEqual(400)->toBeLessThan(500);
    expect(DB::table('whatsapp_webhook_events')->count())->toBe(0);
});

it('reconnects a number this workspace disconnected, keeping its id and history', function (): void {
    $owner = ownerWithWorkspace();
    $id = waConnect($owner['headers']);
    inboxAs($owner['headers'])->deleteJson("/v1/whatsapp/numbers/{$id}")->assertOk();

    expect(waConnect($owner['headers']))->toBe($id);
    $number = inWs($owner['workspace'], fn () => WhatsAppNumber::query()->findOrFail($id));
    expect($number->status)->toBe('active')->and($number->webhookSecret())->not->toBeNull();

    // connected and active: a second connect is a conflict
    inboxAs($owner['headers'])->postJson('/v1/whatsapp/numbers', ['provider' => 'fake', 'external_id' => 'fake-dc-1', 'credentials' => ['api_key' => 'x']])
        ->assertStatus(409)->assertJsonPath('code', 'number-already-connected');
});

it('says a number is connected elsewhere without saying where (and never 500s)', function (): void {
    $mine = ownerWithWorkspace();
    $theirs = ownerWithWorkspace();
    waConnect($theirs['headers'], 'shared-number');

    inboxAs($mine['headers'])->postJson('/v1/whatsapp/numbers', ['provider' => 'fake', 'external_id' => 'shared-number', 'credentials' => ['api_key' => 'x']])
        ->assertStatus(409)->assertJsonPath('code', 'number-connected-elsewhere')
        ->assertJsonMissingPath('workspace_id');
});

it('lets only managers disconnect, and only their own workspace\'s numbers', function (): void {
    $owner = ownerWithWorkspace();
    $id = waConnect($owner['headers']);
    $agent = teammate($owner['workspace'], WorkspaceRole::Agent);
    $other = ownerWithWorkspace();

    inboxAs($agent['headers'])->deleteJson("/v1/whatsapp/numbers/{$id}")->assertForbidden();
    inboxAs($other['headers'])->deleteJson("/v1/whatsapp/numbers/{$id}")->assertNotFound();
    expect(inWs($owner['workspace'], fn () => WhatsAppNumber::query()->findOrFail($id)->status))->toBe('active');
});
