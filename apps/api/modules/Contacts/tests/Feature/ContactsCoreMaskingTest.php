<?php

declare(strict_types=1);

use App\Support\Authorization\PermissionGate;
use App\Support\Realtime\Realtime;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Modules\Identity\Infrastructure\Models\User;
use Modules\WhatsApp\Application\Jobs\SendOutgoingMessage;
use Modules\Workspaces\Domain\WorkspaceRole;
use Modules\Workspaces\Infrastructure\Models\CustomRole;
use Modules\Workspaces\Infrastructure\Models\WorkspaceMember;

/*
 * Data masking (#85) on the contacts core endpoints (#73, #55, #78, #61, #77): without contacts.pii.view the phone and
 * email are masked in the profile (and every response built from it), the list, the import report and the export file.
 */
const CORE_MASKED_PHONE = '+2010••••5678';
const CORE_CLEAR_PHONE = '201012345678';
const CORE_MASKED_EMAIL = 'm•••@example.com';

function coreMaskAs(array $member): TestCase
{
    app('auth')->forgetGuards();
    app(PermissionGate::class)->forget();

    return test()->flushHeaders()->withHeaders([...$member['headers'], 'Accept' => 'application/json']);
}

/** @param list<string> $permissions */
function coreMaskCustom(string $ws, array $permissions): array
{
    $role = inWs($ws, fn () => CustomRole::query()->create(['name' => 'Role '.Str::random(6), 'permissions' => $permissions]));
    $user = User::factory()->create();
    WorkspaceMember::query()->create(['workspace_id' => $ws, 'user_id' => $user->id, 'role' => WorkspaceRole::Custom, 'custom_role_id' => $role->id]);

    return ['user' => $user, 'headers' => ['Authorization' => 'Bearer '.$user->createToken('t')->plainTextToken, 'X-Workspace-Id' => $ws]];
}

function coreMaskImport(array $member, string $csv): TestResponse
{
    return coreMaskAs([...$member, 'headers' => [...$member['headers'], 'Idempotency-Key' => (string) Str::uuid()]])
        ->post('/v1/contacts/imports', ['file' => UploadedFile::fake()->createWithContent('c.csv', $csv), 'dry_run' => '1']);
}

beforeEach(function (): void {
    Queue::fake([SendOutgoingMessage::class]);
    Notification::fake();
    Storage::fake('local');
    app()->instance(Realtime::class, new RecordingRealtime);
    $this->inbox = inboxWithConversation();
    $this->ws = $this->inbox['workspace'];
    $this->owner = ['headers' => $this->inbox['headers']];
    $this->contact = (string) inWs($this->ws, fn () => DB::table('contacts_contacts')->where('phone', CORE_CLEAR_PHONE)->value('id'));
    coreMaskAs($this->owner)->patchJson("/v1/contacts/{$this->contact}", ['email' => 'mona@example.com'])->assertOk();
});

it('masks phone and email in the profile, the list and the inbox side panel for read-only and marketers', function (WorkspaceRole $role): void {
    $member = teammate($this->ws, $role);

    coreMaskAs($member)->getJson("/v1/contacts/{$this->contact}")->assertOk()
        ->assertJsonPath('data.phone', CORE_MASKED_PHONE)->assertJsonPath('data.email', CORE_MASKED_EMAIL);
    coreMaskAs($member)->getJson('/v1/contacts')->assertOk()
        ->assertJsonPath('data.0.phone', CORE_MASKED_PHONE)->assertJsonPath('data.0.email', CORE_MASKED_EMAIL);
    coreMaskAs($member)->getJson('/v1/contacts?phone=0101')->assertForbidden()->assertJsonPath('code', 'pii-required');
    if ($role === WorkspaceRole::ReadOnly) { // marketers don't see the inbox
        coreMaskAs($member)->getJson("/v1/inbox/conversations/{$this->inbox['conversation']}/customer")->assertOk()
            ->assertJsonPath('data.contact.phone', CORE_MASKED_PHONE)->assertJsonPath('data.contact.email', CORE_MASKED_EMAIL);
    }
    // the timeline carries neither
    $timeline = coreMaskAs($member)->getJson("/v1/contacts/{$this->contact}/timeline")->assertOk()->getContent();
    expect($timeline)->not->toContain(CORE_CLEAR_PHONE)->not->toContain('mona@example.com');

    // people with the permission see them in clear
    coreMaskAs($this->owner)->getJson("/v1/contacts/{$this->contact}")
        ->assertJsonPath('data.phone', CORE_CLEAR_PHONE)->assertJsonPath('data.email', 'mona@example.com');
})->with([WorkspaceRole::ReadOnly, WorkspaceRole::Marketer]);

it('masks the profile returned by edits, blocks and flags for an editor without contacts.pii.view', function (): void {
    $editor = coreMaskCustom($this->ws, ['contacts.contacts.view', 'contacts.contacts.update', 'contacts.contacts.block']);

    foreach ([
        ['patchJson', '', ['name' => 'Mona']],
        ['putJson', '/block', ['reason' => 'spam']],
        ['deleteJson', '/block', []],
        ['putJson', '/flag', ['reason' => 'x']],
        ['deleteJson', '/flag', []],
    ] as [$method, $path, $body]) {
        coreMaskAs($editor)->{$method}("/v1/contacts/{$this->contact}{$path}", $body)->assertOk()
            ->assertJsonPath('data.phone', CORE_MASKED_PHONE)->assertJsonPath('data.email', CORE_MASKED_EMAIL);
    }
});

it("masks the phones and emails an import's dry run quotes back to a marketer", function (): void {
    $csv = "phone,name,email\n01012345678,Mona,mona@example.com\n01099,Bad,x@example.com\n01055555555,Ali,not-an-email@\n";
    $r = coreMaskImport(teammate($this->ws, WorkspaceRole::Marketer), $csv)->assertOk()->json('data');
    expect($r['preview'][0]['phone'])->toBe(CORE_MASKED_PHONE)->and($r['preview'][0]['email'])->toBe(CORE_MASKED_EMAIL)
        ->and(json_encode($r, JSON_UNESCAPED_UNICODE))->not->toContain(CORE_CLEAR_PHONE)->not->toContain('mona@example.com')
        ->not->toContain('01099')->not->toContain('not-an-email');

    $owner = coreMaskImport($this->owner, $csv)->assertOk()->json('data');
    expect($owner['preview'][0]['phone'])->toBe(CORE_CLEAR_PHONE)->and(array_column($owner['errors'], 'value'))->toContain('01099');
});

it('exports phones and emails in clear only while the requester holds contacts.pii.view', function (): void {
    $exporter = coreMaskCustom($this->ws, ['contacts.contacts.view', 'contacts.contacts.export']);
    $export = fn (array $member, array $body = []): TestResponse => coreMaskAs([...$member, 'headers' => [...$member['headers'], 'Idempotency-Key' => (string) Str::uuid()]])
        ->postJson('/v1/contacts/exports', $body);

    $export($exporter, ['phone' => '0101'])->assertForbidden()->assertJsonPath('code', 'pii-required');
    $id = $export($exporter)->assertStatus(202)->json('data.id');
    $csv = coreMaskAs($exporter)->get("/v1/contacts/exports/{$id}/download")->assertOk()->streamedContent();
    expect($csv)->not->toContain(CORE_CLEAR_PHONE)->not->toContain('mona@example.com')->toContain("'".CORE_MASKED_PHONE)->toContain(CORE_MASKED_EMAIL);

    $id = $export($this->owner)->assertStatus(202)->json('data.id');
    expect(coreMaskAs($this->owner)->get("/v1/contacts/exports/{$id}/download")->streamedContent())->toContain(CORE_CLEAR_PHONE)->toContain('mona@example.com');
});
