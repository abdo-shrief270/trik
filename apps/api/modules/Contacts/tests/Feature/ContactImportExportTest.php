<?php

declare(strict_types=1);

use App\Support\Authorization\PermissionGate;
use App\Support\Privacy\DataSubject;
use App\Support\Sharding\Catalog;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Modules\Contacts\Application\ContactConsents;
use Modules\Contacts\Application\ContactExports;
use Modules\Contacts\Application\ContactsPersonalData;
use Modules\Contacts\Application\Jobs\BuildContactExport;
use Modules\Contacts\Domain\ConsentPurpose;
use Modules\Contacts\Domain\ConsentSource;
use Modules\Contacts\Infrastructure\Models\Contact;
use Modules\Contacts\Infrastructure\Models\ContactExport;
use Modules\Contacts\Infrastructure\Notifications\ContactExportReady;
use Modules\Workspaces\Domain\WorkspaceRole;
use Modules\Workspaces\Infrastructure\Models\CustomRole;
use Modules\Workspaces\Infrastructure\Models\WorkspaceMember;

/** Contact import (#55) and export (#78). */
function importCsv(array $headers, string $csv, array $fields = []): TestResponse
{
    app('auth')->forgetGuards();

    return test()->flushHeaders()->withHeaders([...$headers, 'Idempotency-Key' => (string) Str::uuid(), 'Accept' => 'application/json'])
        ->post('/v1/contacts/imports', ['file' => UploadedFile::fake()->createWithContent('contacts.csv', $csv), ...$fields]);
}

function exportContacts(array $headers, array $body = []): TestResponse
{
    return inboxAs([...$headers, 'Idempotency-Key' => (string) Str::uuid()])->postJson('/v1/contacts/exports', $body);
}

beforeEach(function (): void {
    Storage::fake('local');
    Notification::fake();
    $this->owner = ownerWithWorkspace();
    $this->ws = $this->owner['workspace'];
    $this->h = $this->owner['headers'];
    inboxAs($this->h)->putJson('/v1/contacts/attributes', ['attributes' => [
        ['key' => 'city', 'label' => 'المدينة', 'type' => 'text'],
        ['key' => 'points', 'label' => 'Points', 'type' => 'number'],
    ]])->assertOk();
});

const ARABIC_CSV = "\xEF\xBB\xBFالاسم,موبايل,البريد,اللغة,المدينة,Points,ملاحظات\n"
    ."منى,01012345678,mona@example.com,عربي,القاهرة,١٠,x\n"
    ."Ali,+20 10 9876 5432,bad-email,English,Giza,abc,y\n"
    ."Dup,٠١٠١٢٣٤٥٦٧٨,,,,,\n"
    ."Nobody,123,,,,,\n"
    .",,,,,,\n";

it('previews an import with Arabic headers, row errors and duplicates, without saving', function (): void {
    $r = importCsv($this->h, ARABIC_CSV, ['dry_run' => '1'])->assertOk()->json('data');

    expect($r)->toMatchArray(['status' => 'preview', 'dry_run' => true, 'rows' => 4, 'valid' => 2, 'created' => 2, 'updated' => 0, 'duplicates' => 1, 'rejected' => 1])
        ->and($r['columns'])->toMatchArray(['phone' => 'موبايل', 'name' => 'الاسم', 'email' => 'البريد', 'language' => 'اللغة', 'attributes' => ['city' => 'المدينة', 'points' => 'Points'], 'ignored' => ['ملاحظات']])
        ->and(array_column($r['errors'], 'reason'))->toBe(['invalid-email', 'invalid-attribute', 'invalid-phone'])
        ->and($r['preview'][0])->toMatchArray(['phone' => '201012345678', 'name' => 'منى', 'email' => 'mona@example.com', 'language' => 'ar', 'attributes' => ['city' => 'القاهرة', 'points' => 10]])
        ->and(inWs($this->ws, fn () => DB::table('contacts_contacts')->count()))->toBe(0);
});

it('imports contacts once per phone, fills blanks, and overwrites only when asked', function (): void {
    inWs($this->ws, fn () => DB::table('contacts_contacts')->insert(['id' => (string) Str::uuid7(), 'workspace_id' => $this->ws, 'phone' => '201012345678', 'name' => 'Team typed', 'created_at' => now(), 'updated_at' => now()]));

    $r = importCsv($this->h, ARABIC_CSV)->assertOk()->json('data');
    expect($r)->toMatchArray(['status' => 'done', 'created' => 1, 'updated' => 1]);
    $mona = inWs($this->ws, fn () => DB::table('contacts_contacts')->where('phone', '201012345678')->first());
    expect($mona->name)->toBe('Team typed')->and($mona->email)->toBe('mona@example.com')->and(json_decode($mona->attributes, true))->toEqual(['city' => 'القاهرة', 'points' => 10]);

    // the same file again changes nothing
    expect(importCsv($this->h, ARABIC_CSV)->json('data'))->toMatchArray(['created' => 0, 'updated' => 0]);
    expect(importCsv($this->h, ARABIC_CSV, ['overwrite' => '1'])->json('data'))->toMatchArray(['created' => 0, 'updated' => 1]);
    expect(inWs($this->ws, fn () => DB::table('contacts_contacts')->where('phone', '201012345678')->value('name')))->toBe('منى');

    $list = inboxAs($this->h)->getJson('/v1/contacts/imports')->assertOk()->json('data');
    expect($list)->toHaveCount(3)->and($list[0]['status'])->toBe('done');
    $timeline = inboxAs($this->h)->getJson('/v1/contacts/'.$mona->id.'/timeline')->json('data');
    expect(array_column($timeline, 'type'))->toContain('contact_imported');
    inboxAs($this->h)->getJson('/v1/contacts/'.$mona->id.'/timeline')->assertDontSee('"data":[]', false); // a map without entries is {}
    expect(inWs($this->ws, fn () => Catalog::table('workspaces_audit_events')->where('workspace_id', $this->ws)->where('action', 'contacts.import_applied')->count()))->toBe(3);
});

it('lets a marketer add contacts and fill blanks, but not overwrite what the team typed', function (): void {
    $marketer = teammate($this->ws, WorkspaceRole::Marketer);
    importCsv($marketer['headers'], ARABIC_CSV, ['overwrite' => '1'])->assertForbidden()->assertJsonPath('code', 'missing-permission');
    importCsv($marketer['headers'], ARABIC_CSV)->assertOk()->assertJsonPath('data.created', 2);
});

it('queues a big import and reports it when done', function (): void {
    config(['contacts.imports.sync_rows' => 2]);
    $csv = "phone,name\n".implode("\n", array_map(fn (int $i): string => '0101000'.str_pad((string) $i, 4, '0', STR_PAD_LEFT).",C{$i}", range(1, 30)));
    $r = importCsv($this->h, $csv)->assertStatus(202)->json('data');

    // the sync queue ran it after commit
    $done = inboxAs($this->h)->getJson('/v1/contacts/imports')->assertDontSee('"attributes":[]', false)->json('data.0');
    expect($done['id'])->toBe($r['id'])->and($done['status'])->toBe('done')->and($done['created'])->toBe(30)
        ->and(Storage::disk('local')->allFiles())->toBe([])
        // #555: when it was sent and finished, and how far it got
        ->and($r['progress'])->toBe(['processed' => 0, 'total' => null])->and($r['created_at'])->toBeString()
        ->and($done['progress'])->toBe(['processed' => 30, 'total' => 30])->and($done['finished_at'])->toBeString()->and($done['error'])->toBeNull();
});

it('grants marketing consent only with the consent rules', function (): void {
    $csv = "phone\n01012345678\n01099999999\n";
    inWs($this->ws, fn () => app(ContactConsents::class)->revokePhones(['201099999999'], ConsentPurpose::Marketing, ConsentSource::StopWord));

    importCsv($this->h, $csv, ['marketing_consent' => '1', 'attested' => '1'])->assertUnprocessable()->assertJsonValidationErrors('marketing_consent');
    config(['trik.features.campaigns' => 'all']);
    importCsv($this->h, $csv, ['marketing_consent' => '1'])->assertUnprocessable()->assertJsonValidationErrors('attested');
    $marketer = teammate($this->ws, WorkspaceRole::Marketer);
    importCsv($marketer['headers'], $csv)->assertOk();
    $admin = teammate($this->ws, WorkspaceRole::Admin);
    expect(importCsv($admin['headers'], $csv, ['marketing_consent' => '1', 'attested' => '1'])->assertOk()->json('data.consent'))
        ->toBe(['granted' => 1, 'already_granted' => 0, 'opted_out' => 1]);

    $agent = teammate($this->ws, WorkspaceRole::Agent);
    importCsv($agent['headers'], $csv)->assertForbidden();
});

it('refuses files it cannot read', function (): void {
    importCsv($this->h, "name,notes\nMona,x\n")->assertUnprocessable()->assertJsonPath('code', 'import-no-phone-column');
    config(['contacts.imports.max_rows' => 3]);
    importCsv($this->h, "phone\n01011111111\n01011111112\n01011111113\n01011111114\n")->assertUnprocessable()->assertJsonPath('code', 'import-too-large');
    app('auth')->forgetGuards();
    test()->flushHeaders()->withHeaders([...$this->h, 'Accept' => 'application/json'])->post('/v1/contacts/imports', ['file' => UploadedFile::fake()->createWithContent('c.csv', "phone\n010\n")])
        ->assertStatus(400); // Idempotency-Key required
});

it('exports contacts as CSV for owners and admins, safe for spreadsheets, audited', function (): void {
    importCsv($this->h, "phone,name,المدينة\n01012345678,=HYPERLINK(\"http://x\"),  +cmd\n01099999999,Ali,Giza\n")->assertOk();
    $blocked = inWs($this->ws, fn () => (string) DB::table('contacts_contacts')->where('phone', '201099999999')->value('id'));
    inboxAs($this->h)->putJson("/v1/contacts/{$blocked}/block", ['reason' => '@spam'])->assertOk();

    $e = exportContacts($this->h, ['blocked' => false])->assertStatus(202)->json('data');
    $ready = inboxAs($this->h)->getJson('/v1/contacts/exports')->assertOk()->json('data.0');
    expect($ready['id'])->toBe($e['id'])->and($ready['status'])->toBe('ready')->and($ready['rows'])->toBe(1);
    Notification::assertSentOnDemand(ContactExportReady::class);

    $csv = inboxAs($this->h)->get("/v1/contacts/exports/{$e['id']}/download")->assertOk()->streamedContent();
    expect($csv)->toContain('phone,name,email,language,created_at,blocked,blocked_reason,flag_reason,city,points')
        ->toContain('201012345678')->toContain("\"'=HYPERLINK(\"\"http://x\"\")\"")->toContain("'+cmd")
        ->not->toContain('201099999999');

    $all = exportContacts($this->h)->json('data.id');
    expect(inboxAs($this->h)->get("/v1/contacts/exports/{$all}/download")->streamedContent())->toContain("'@spam");

    $agent = teammate($this->ws, WorkspaceRole::Agent);
    exportContacts($agent['headers'])->assertForbidden();
    inboxAs($agent['headers'])->get("/v1/contacts/exports/{$e['id']}/download")->assertForbidden();
    $other = ownerWithWorkspace('Other');
    inboxAs($other['headers'])->getJson("/v1/contacts/exports/{$e['id']}/download")->assertNotFound();

    expect(inWs($this->ws, fn () => Catalog::table('workspaces_audit_events')->where('workspace_id', $this->ws)->whereIn('action', ['contacts.export_requested', 'contacts.export_downloaded'])->count()))->toBe(4);
});

it('limits exports a day and deletes expired files', function (): void {
    config(['contacts.exports.per_day' => 1]);
    $id = exportContacts($this->h)->assertStatus(202)->json('data.id');
    exportContacts($this->h)->assertStatus(429)->assertJsonPath('code', 'export-limit');

    $this->travel(73)->hours();
    // the hourly command finds workspaces on the owner connection (it can't see this test's transaction): run its work
    $this->artisan('contacts:expire-exports')->assertSuccessful();
    expect(inWs($this->ws, fn () => app(ContactExports::class)->expire()))->toBe(1);
    expect(Storage::disk('local')->allFiles())->toBe([]);
    inboxAs($this->h)->get("/v1/contacts/exports/{$id}/download")->assertStatus(410);
});

it('lets only people who may see phones and emails download a file that holds them', function (): void {
    Notification::fake();
    $id = exportContacts($this->h)->assertStatus(202)->json('data.id');
    expect(inWs($this->ws, fn () => ContactExport::query()->find($id)?->with_pii))->toBeTrue();

    $role = inWs($this->ws, fn () => CustomRole::query()->create(['name' => 'Exports', 'permissions' => ['contacts.contacts.view', 'contacts.contacts.export']]));
    $masked = teammate($this->ws, WorkspaceRole::Agent);
    WorkspaceMember::query()->where('workspace_id', $this->ws)->where('user_id', $masked['user']->id)->first()?->update(['role' => WorkspaceRole::Custom, 'custom_role_id' => $role->id]);
    app(PermissionGate::class)->forget();

    inboxAs($masked['headers'])->getJson("/v1/contacts/exports/{$id}/download")->assertForbidden()->assertJsonPath('code', 'export-not-visible');
    // a file the previous release built doesn't say what it holds: taken as clear
    inWs($this->ws, fn () => ContactExport::query()->whereKey($id)->update(['with_pii' => null]));
    inboxAs($masked['headers'])->getJson("/v1/contacts/exports/{$id}/download")->assertForbidden();
    inboxAs($this->h)->get("/v1/contacts/exports/{$id}/download")->assertOk();

    // nor what a colleague searched for: a phone, an email
    exportContacts($this->h, ['phone' => '01012345678'])->assertStatus(202);
    expect(json_encode(inboxAs($this->h)->getJson('/v1/contacts/exports')->assertOk()->json('data.*.filters')))->toContain('1012345678')
        ->and(inboxAs($masked['headers'])->getJson('/v1/contacts/exports')->assertOk()->getContent())->not->toContain('1012345678');

    $own = exportContacts($masked['headers'])->assertStatus(202)->json('data.id');
    inboxAs($masked['headers'])->get("/v1/contacts/exports/{$own}/download")->assertOk();
});

it('leaves no export file behind: a lost build, an erased customer, a deleted workspace', function (): void {
    Notification::fake();
    Storage::fake('local');
    Queue::fake([BuildContactExport::class]);
    $status = fn (string $id): ?string => inWs($this->ws, fn () => ContactExport::query()->find($id)?->status);
    $build = function (): string {
        $id = exportContacts($this->h)->assertStatus(202)->json('data.id');
        inWs($this->ws, fn () => app(ContactExports::class)->build($id));

        return $id;
    };

    $killed = exportContacts($this->h)->json('data.id');
    inWs($this->ws, fn () => ContactExport::query()->whereKey($killed)->update(['status' => 'running']));
    Storage::disk('local')->put("contact-exports/{$this->ws}/{$killed}.csv", 'half');
    inWs($this->ws, fn () => (new BuildContactExport($killed))->failed(new RuntimeException('timed out')));
    expect($status($killed))->toBe('failed');
    Storage::disk('local')->assertMissing("contact-exports/{$this->ws}/{$killed}.csv");

    inWs($this->ws, fn () => Contact::query()->create(['phone' => '201055566677', 'name' => 'Erase me']));
    $ready = $build();
    Storage::disk('local')->assertExists("contact-exports/{$this->ws}/{$ready}.csv");
    inWs($this->ws, fn () => app(ContactsPersonalData::class)->redact(new DataSubject(['201099999999'])));
    expect($status($ready))->toBe('ready'); // nobody here
    inWs($this->ws, fn () => app(ContactsPersonalData::class)->redact(new DataSubject(['201055566677'])));
    expect($status($ready))->toBe('expired');
    Storage::disk('local')->assertMissing("contact-exports/{$this->ws}/{$ready}.csv");

    // the row was read just before the build stored its file: the file goes too
    $late = $build();
    inWs($this->ws, fn () => ContactExport::query()->whereKey($late)->update(['status' => 'running', 'path' => null]));
    inWs($this->ws, fn () => app(ContactExports::class)->forgetFiles());
    expect($status($late))->toBe('expired');
    Storage::disk('local')->assertMissing("contact-exports/{$this->ws}/{$late}.csv");

    $orphan = 'contact-exports/'.Str::uuid().'/'.Str::uuid().'.csv';
    Storage::disk('local')->put($orphan, 'x');
    $this->artisan('contacts:expire-exports')->assertSuccessful();
    Storage::disk('local')->assertExists($orphan);
    touch(Storage::disk('local')->path($orphan), now()->subHours(97)->getTimestamp());
    $this->artisan('contacts:expire-exports')->assertSuccessful();
    Storage::disk('local')->assertMissing($orphan);
});
