<?php

declare(strict_types=1);

use App\Support\Sharding\Catalog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Modules\WhatsApp\Application\NumberDirectory;
use Modules\WhatsApp\Infrastructure\Models\WhatsAppNumber;
use Modules\WhatsApp\Infrastructure\Providers\FakeWhatsApp;
use Modules\Workspaces\Domain\WorkspaceRole;

/* Several numbers per workspace (#267: label, colour, default team, inbox filter, limits), the test number (#268), the test message (#48). */

beforeEach(function (): void {
    Http::preventStrayRequests();
    $this->owner = ownerWithWorkspace('Nour Store');
    $this->ws = $this->owner['workspace'];
});

function mnConnect(array $headers, string $externalId): string
{
    return inboxAs($headers)->postJson('/v1/whatsapp/numbers', ['provider' => 'fake', 'external_id' => $externalId, 'credentials' => ['api_key' => 'x']])->assertCreated()->json('data.id');
}

function mnPost(array $headers, string $url, array $body = []): TestResponse
{
    return inboxAs($headers)->withHeader('Idempotency-Key', (string) str()->uuid())->postJson($url, $body);
}

it('labels and colours a number and gives it a default team for new conversations', function (): void {
    $sales = mnConnect($this->owner['headers'], 'PNID-SALES');
    $support = mnConnect($this->owner['headers'], 'PNID-SUPPORT');
    $team = inboxAs($this->owner['headers'])->postJson('/v1/team/teams', ['name' => 'Sales'])->assertCreated()->json('data.id');

    $r = inboxAs($this->owner['headers'])->patchJson("/v1/whatsapp/numbers/{$sales}", ['label' => ' Sales line ', 'color' => '#22AA66', 'default_team_id' => $team])->assertOk();
    expect($r->json('data'))->toMatchArray(['label' => 'Sales line', 'color' => '#22aa66', 'default_team_id' => $team]);
    expect(inWs($this->ws, fn () => Catalog::table('workspaces_audit_events')->where('workspace_id', $this->ws)->where('action', 'whatsapp.number_updated')->count()))->toBe(1);

    // only the fields sent change
    inboxAs($this->owner['headers'])->patchJson("/v1/whatsapp/numbers/{$sales}", ['label' => null])->assertOk()
        ->assertJsonPath('data.label', null)->assertJsonPath('data.color', '#22aa66')->assertJsonPath('data.default_team_id', $team);

    deliver(inWs($this->ws, fn () => WhatsAppNumber::query()->find($sales)), customerWrites('201011111111', pnid: 'PNID-SALES'));
    deliver(inWs($this->ws, fn () => WhatsAppNumber::query()->find($support)), customerWrites('201022222222', id: 'wamid.S2', pnid: 'PNID-SUPPORT'));

    $all = inboxAs($this->owner['headers'])->getJson('/v1/inbox/conversations')->assertOk()->json('data');
    expect($all)->toHaveCount(2);
    $onSales = inboxAs($this->owner['headers'])->getJson("/v1/inbox/conversations?number={$sales}")->assertOk()->json('data');
    expect($onSales)->toHaveCount(1)->and($onSales[0]['number_id'])->toBe($sales)->and($onSales[0]['team_id'])->toBe($team);
    $onSupport = inboxAs($this->owner['headers'])->getJson("/v1/inbox/conversations?number={$support}")->json('data');
    expect($onSupport[0]['team_id'])->toBeNull();
    inboxAs($this->owner['headers'])->getJson('/v1/inbox/conversations?number=nope')->assertUnprocessable();

    // a saved view keeps the number filter
    inboxAs($this->owner['headers'])->postJson('/v1/inbox/views', ['name' => 'Sales line', 'filters' => ['number' => $sales]])->assertCreated()->assertJsonPath('data.filters.number', $sales);
});

it('refuses another workspace\'s team, a bad colour, and edits from another workspace or without the permission', function (): void {
    $number = mnConnect($this->owner['headers'], 'PNID-1');
    $other = ownerWithWorkspace('Other');
    $foreignTeam = inboxAs($other['headers'])->postJson('/v1/team/teams', ['name' => 'Theirs'])->assertCreated()->json('data.id');

    inboxAs($this->owner['headers'])->patchJson("/v1/whatsapp/numbers/{$number}", ['default_team_id' => $foreignTeam])->assertUnprocessable()->assertJsonValidationErrors('default_team_id');
    inboxAs($this->owner['headers'])->patchJson("/v1/whatsapp/numbers/{$number}", ['color' => 'red'])->assertUnprocessable();
    inboxAs($other['headers'])->patchJson("/v1/whatsapp/numbers/{$number}", ['label' => 'mine'])->assertNotFound();
    $agent = teammate($this->ws, WorkspaceRole::Agent);
    inboxAs($agent['headers'])->patchJson("/v1/whatsapp/numbers/{$number}", ['label' => 'x'])->assertForbidden();
    // fields the endpoint doesn't take are ignored (no status, provider or test flip)
    inboxAs($this->owner['headers'])->patchJson("/v1/whatsapp/numbers/{$number}", ['status' => 'disconnected', 'is_test' => true, 'provider' => 'lab', 'workspace_id' => $other['workspace']])
        ->assertOk()->assertJsonPath('data.status', 'active')->assertJsonPath('data.test', false)->assertJsonPath('data.provider', 'fake');
});

it('creates one test number per workspace on the Lab, flagged everywhere, never calling WhatsApp', function (): void {
    $first = mnPost($this->owner['headers'], '/v1/whatsapp/test-number')->assertCreated();
    expect($first->json('data'))->toMatchArray(['provider' => 'lab', 'test' => true, 'label' => 'Test number'])
        ->and($first->json('data.webhook_verified_at'))->not->toBeNull();
    mnPost($this->owner['headers'], '/v1/whatsapp/test-number')->assertOk()->assertJsonPath('data.id', $first->json('data.id'));
    $id = $first->json('data.id');

    // a customer writes to it: the real intake makes the conversation
    mnPost($this->owner['headers'], '/v1/whatsapp/test-number/inbound', ['from' => '01012345678', 'text' => 'عايز أأكد الأوردر', 'name' => 'Mona'])->assertAccepted()->assertJsonPath('data.test', true);
    $conv = inboxAs($this->owner['headers'])->getJson("/v1/inbox/conversations?number={$id}")->assertOk()->json('data');
    expect($conv)->toHaveCount(1)->and($conv[0]['contact']['phone'] ?? $conv[0]['contact_phone'] ?? null)->not->toBeNull();

    // the seller answers from it: nothing goes to a provider
    mnPost($this->owner['headers'], "/v1/whatsapp/numbers/{$id}/messages", ['to' => '01012345678', 'type' => 'text', 'text' => 'أهلاً'])->assertAccepted();
    Http::assertNothingSent();
    expect(app(FakeWhatsApp::class)->sent)->toBeEmpty();

    // not counted, never the default, listed as a test number
    $list = inboxAs($this->owner['headers'])->getJson('/v1/whatsapp/numbers')->assertOk();
    expect($list->json('meta.limit.used'))->toBe(0)->and($list->json('data.0.test'))->toBeTrue();
    expect(inWs($this->ws, fn () => app(NumberDirectory::class)->defaultNumberId()))->toBeNull();
    $live = mnConnect($this->owner['headers'], 'PNID-LIVE');
    expect(inWs($this->ws, fn () => app(NumberDirectory::class)->defaultNumberId()))->toBe($live);
    expect(inWs($this->ws, fn () => Catalog::table('workspaces_audit_events')->where('workspace_id', $this->ws)->where('action', 'whatsapp.test_number_created')->count()))->toBe(1);
});

it('keeps the test number to its workspace and to managers', function (): void {
    $other = ownerWithWorkspace('Other');
    mnPost($other['headers'], '/v1/whatsapp/test-number/inbound', ['from' => '01012345678', 'text' => 'hi'])->assertNotFound()->assertJsonPath('code', 'test-number-not-found');
    $id = mnPost($this->owner['headers'], '/v1/whatsapp/test-number')->json('data.id');
    // the other workspace gets its own, never this one
    expect(mnPost($other['headers'], '/v1/whatsapp/test-number')->assertCreated()->json('data.id'))->not->toBe($id);

    $agent = teammate($this->ws, WorkspaceRole::Agent);
    mnPost($agent['headers'], '/v1/whatsapp/test-number')->assertForbidden();
    mnPost($agent['headers'], '/v1/whatsapp/test-number/inbound', ['from' => '01012345678', 'text' => 'hi'])->assertForbidden();
    // a seller can't make a Lab number of their own outside the sandbox
    inboxAs($this->owner['headers'])->postJson('/v1/whatsapp/numbers', ['provider' => 'lab', 'external_id' => 'x', 'credentials' => []])->assertUnprocessable();
    expect(inWs($this->ws, fn () => DB::table('whatsapp_numbers')->where('provider', 'lab')->count()))->toBe(1);
});

it('sends a test message and marks the webhook verified when the delivery comes back', function (): void {
    $number = mnConnect($this->owner['headers'], 'PNID-TM');
    inWs($this->ws, fn () => DB::table('whatsapp_numbers')->where('id', $number)->update(['webhook_verified_at' => null]));

    $r = mnPost($this->owner['headers'], "/v1/whatsapp/numbers/{$number}/test-message", ['to' => '01012345678'])->assertAccepted();
    expect($r->json('data.message_id'))->not->toBeNull();
    expect(app(FakeWhatsApp::class)->sent)->toHaveCount(1);
    inboxAs($this->owner['headers'])->getJson('/v1/whatsapp/numbers')->assertJsonPath('data.0.webhook_verified_at', fn ($v) => $v !== null);

    mnPost($this->owner['headers'], "/v1/whatsapp/numbers/{$number}/test-message", ['to' => 'nope'])->assertUnprocessable();
    $other = ownerWithWorkspace('Other');
    mnPost($other['headers'], "/v1/whatsapp/numbers/{$number}/test-message", ['to' => '01012345678'])->assertNotFound();
    mnPost(teammate($this->ws, WorkspaceRole::Agent)['headers'], "/v1/whatsapp/numbers/{$number}/test-message", ['to' => '01012345678'])->assertForbidden();
});
