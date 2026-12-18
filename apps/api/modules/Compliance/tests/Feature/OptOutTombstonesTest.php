<?php

declare(strict_types=1);

use App\Support\Realtime\Realtime;
use App\Support\Sharding\Shards;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Modules\Compliance\Application\Jobs\ProcessPrivacyRequest;
use Modules\Contacts\Application\ContactConsents;
use Modules\Contacts\Application\ContactDirectory;
use Modules\Contacts\Application\OptOutTombstones;
use Modules\Contacts\Application\TombstoneKeyMissing;
use Modules\Contacts\Application\TombstoneKeys;
use Modules\Contacts\Domain\ConsentPurpose;
use Modules\Contacts\Domain\ConsentSource;
use Modules\Contacts\Domain\TombstoneToken;
use Modules\WhatsApp\Application\ConnectNumber;
use Modules\WhatsApp\Application\Jobs\SendOutgoingMessage;
use Modules\WhatsApp\Domain\Provider;
use Modules\WhatsApp\Domain\Template;
use Modules\WhatsApp\Infrastructure\Providers\FakeWhatsApp;

/** "Do not message" tombstones (owner decision 2026-12-18): an erased customer's opt-out outlives the erasure. */
function tombErase(array $headers, string $phone): TestResponse
{
    return inboxAs([...$headers, 'Idempotency-Key' => (string) Str::uuid()])->postJson('/v1/compliance/requests', [
        'kind' => 'customer_erase', 'phone' => $phone, 'verification' => ['method' => 'email', 'reference' => 'Asked by email, matching the order'],
    ]);
}

/** The contacts import (#55), as a seller re-imports an old customer list, recording their marketing consent. */
function tombImport(array $headers, string $csv): TestResponse
{
    app('auth')->forgetGuards();

    return test()->flushHeaders()->withHeaders([...$headers, 'Idempotency-Key' => (string) Str::uuid(), 'Accept' => 'application/json'])
        ->post('/v1/contacts/imports', ['file' => UploadedFile::fake()->createWithContent('contacts.csv', $csv), 'marketing_consent' => '1', 'attested' => '1']);
}

/** A fresh TOMBSTONE_KEY, as the runbook generates one. */
function tombKey(): string
{
    return 'base64:'.base64_encode(random_bytes(32));
}

/** @return list<string> the phones the Fake provider sent to */
function tombSentTo(): array
{
    return array_map(fn (array $s): string => $s['to']->digits, app(FakeWhatsApp::class)->sent);
}

beforeEach(function (): void {
    config(['trik.features.campaigns' => 'all', 'campaigns.quiet_hours' => '22:00-09:00', 'campaigns.timezone' => 'Africa/Cairo']);
    $this->travelTo(CarbonImmutable::parse('2026-12-15 12:00', 'Africa/Cairo')); // outside quiet hours
    Queue::fake([SendOutgoingMessage::class]);
    Storage::fake('local');
    app()->instance(Realtime::class, new RecordingRealtime);
    $this->inbox = inboxWithConversation('Mona Store', '201012345678'); // Mona wrote on WhatsApp
    $this->ws = $this->inbox['workspace'];
    $this->headers = $this->inbox['headers'];
    app(FakeWhatsApp::class)->templates['summer_sale'] = new Template('summer_sale', 'ar', 'APPROVED', 'MARKETING', [['type' => 'BODY', 'text' => 'Sale!']]);
    $this->campaignNumber = inWs($this->ws, fn () => app(ConnectNumber::class)->handle(Provider::Fake, 'PNID-TOMB', ['api_key' => 'k']));
});

it('keeps an erased customer\'s opt-out: a re-import brings them back opted out and the campaign skips them', function (): void {
    // Mona opted in once, then said STOP; Ali stays opted in
    inWs($this->ws, function (): void {
        app(ContactConsents::class)->grantPhones(['201012345678', '201011112222'], ConsentPurpose::Marketing, ConsentSource::CsvImport, null, true);
        app(ContactConsents::class)->revokePhones(['201012345678'], ConsentPurpose::Marketing, ConsentSource::StopWord);
    });
    tombErase($this->headers, '01012345678')->assertCreated();

    $row = inWs($this->ws, fn () => DB::table('contacts_optout_tombstones')->sole());
    expect(inWs($this->ws, fn () => DB::table('contacts_contacts')->where('phone', '201012345678')->exists()))->toBeFalse()
        ->and(inWs($this->ws, fn () => DB::table('contacts_consents')->count()))->toBe(1) // Ali's grant only: Mona's ledger went with her
        ->and((array) $row)->toMatchArray(['workspace_id' => $this->ws, 'channel' => 'whatsapp', 'purpose' => 'marketing', 'source' => 'stop_word'])
        ->and((string) $row->phone_hash)->toMatch('/^[0-9a-f]{64}$/')
        // no readable personal data: neither the number nor a plain hash of it
        ->and(json_encode($row))->not->toContain('1012345678')
        ->and((string) $row->phone_hash)->not->toBe(hash('sha256', '201012345678'))
        // the day of the opt-out (the ledger's database clock), not the time of day
        ->and(substr((string) $row->opted_out_on, 0, 10))->toBe((string) inWs($this->ws, fn () => DB::selectOne("select (now() at time zone 'UTC')::date::text as d")->d));

    // the seller re-imports an old list with Mona on it, attesting marketing consent: she comes back opted out
    tombImport($this->headers, "name,phone\nMona,01012345678\nAli,01011112222\nSara,01033334444\n")->assertOk()
        ->assertJsonPath('data.consent.opted_out', 1)->assertJsonPath('data.consent.granted', 1)->assertJsonPath('data.consent.already_granted', 1);
    $mona = inWs($this->ws, fn () => (string) DB::table('contacts_contacts')->where('phone', '201012345678')->value('id'));
    expect(inWs($this->ws, fn () => app(ContactConsents::class)->current($mona)['marketing']->status->value))->toBe('revoked')
        ->and(inWs($this->ws, fn () => app(ContactConsents::class)->current($mona)['marketing']->source?->value))->toBe('stop_word')
        // automations and back-in-stock alerts read the same ledger: no marketing, no utility
        ->and(inWs($this->ws, fn () => app(ContactConsents::class)->mayReceive($mona, ConsentPurpose::Marketing)))->toBeFalse()
        ->and(inWs($this->ws, fn () => app(ContactConsents::class)->mayReceive($mona, ConsentPurpose::Utility)))->toBeFalse();

    // a marketing campaign to everyone opted in: Ali and Sara, never Mona
    $id = inboxAs($this->headers)->postJson('/v1/campaigns', ['name' => 'Winter sale', 'number_id' => $this->campaignNumber->id, 'template' => ['name' => 'summer_sale', 'language' => 'ar']])
        ->assertCreated()->json('data.id');
    inboxAs($this->headers)->postJson("/v1/campaigns/{$id}/preview")->assertOk()->assertJsonPath('data.audience_count', 2);
    inboxAs($this->headers)->withHeader('Idempotency-Key', (string) Str::uuid())->postJson("/v1/campaigns/{$id}/send")->assertStatus(202);
    expect(tombSentTo())->toEqualCanonicalizing(['201011112222', '201033334444']);
});

it('brings a number back opted out however its contact is created again, and keeps a later choice of the team', function (): void {
    inWs($this->ws, fn () => app(ContactConsents::class)->revokePhones(['201012345678'], ConsentPurpose::Utility, ConsentSource::Manual));
    tombErase($this->headers, '01012345678')->assertCreated();

    // the customer writes again (a new chat creates the contact): opted out of utility, as before
    $id = inWs($this->ws, fn () => app(ContactDirectory::class)->resolve(['201012345678' => 'Mona'])['201012345678']);
    expect(inWs($this->ws, fn () => app(ContactConsents::class)->mayReceive($id, ConsentPurpose::Utility)))->toBeFalse()
        ->and(inWs($this->ws, fn () => app(ContactConsents::class)->current($id)['utility']->actorId))->toBeNull();

    // a team member grants it again, one contact at a time (the seller has the customer's new opt-in): a later bulk
    // write about an existing contact doesn't take it back
    inWs($this->ws, fn () => app(ContactConsents::class)->grant($id, ConsentPurpose::Utility, ConsentSource::Manual, $this->inbox['user']->id, true));
    inWs($this->ws, fn () => app(ContactConsents::class)->grantPhones(['201012345678'], ConsentPurpose::Marketing, ConsentSource::CsvImport, null, true));
    expect(inWs($this->ws, fn () => app(ContactConsents::class)->mayReceive($id, ConsentPurpose::Utility)))->toBeTrue()
        ->and(inWs($this->ws, fn () => app(ContactConsents::class)->mayReceive($id, ConsentPurpose::Marketing)))->toBeTrue()
        // the tombstone itself stays (only the workspace's deletion removes it)
        ->and(inWs($this->ws, fn () => DB::table('contacts_optout_tombstones')->count()))->toBe(1)
        ->and(inWs($this->ws, fn () => app(OptOutTombstones::class)->blocks('201012345678', ConsentPurpose::Utility)))->toBeTrue()
        ->and(inWs($this->ws, fn () => app(OptOutTombstones::class)->blocks('201012345678', ConsentPurpose::Marketing)))->toBeFalse();
});

it('leaves no tombstone for a customer who never opted out', function (): void {
    inWs($this->ws, fn () => app(ContactConsents::class)->grantPhones(['201012345678'], ConsentPurpose::Marketing, ConsentSource::CsvImport, null, true));
    tombErase($this->headers, '01012345678')->assertCreated();

    expect(inWs($this->ws, fn () => DB::table('contacts_optout_tombstones')->count()))->toBe(0);
    // gone and forgotten: a new contact for the number starts with no consent at all, as for anyone new
    $id = inWs($this->ws, fn () => app(ContactDirectory::class)->resolve(['201012345678' => null])['201012345678']);
    expect(inWs($this->ws, fn () => DB::table('contacts_consents')->where('contact_id', $id)->count()))->toBe(0);
});

it('keeps each workspace\'s tombstones to itself', function (): void {
    inWs($this->ws, fn () => app(ContactConsents::class)->revokePhones(['201012345678'], ConsentPurpose::Marketing, ConsentSource::StopWord));
    tombErase($this->headers, '01012345678')->assertCreated();

    // another seller with the same customer: unaffected, can't read this workspace's tombstone, hashes differ
    $other = ownerWithWorkspace('Other Store');
    $id = inWs($other['workspace'], function (): string {
        app(ContactConsents::class)->grantPhones(['201012345678'], ConsentPurpose::Marketing, ConsentSource::CsvImport, null, true);

        return (string) DB::table('contacts_contacts')->where('phone', '201012345678')->value('id');
    });
    expect(inWs($other['workspace'], fn () => app(ContactConsents::class)->mayReceive($id, ConsentPurpose::Marketing)))->toBeTrue()
        ->and(inWs($other['workspace'], fn () => DB::table('contacts_optout_tombstones')->count()))->toBe(0)
        ->and(inWs($other['workspace'], fn () => app(OptOutTombstones::class)->blocks('201012345678', ConsentPurpose::Marketing)))->toBeFalse()
        ->and(inWs($other['workspace'], fn () => app(OptOutTombstones::class)->hash('201012345678')))
        ->not->toBe(inWs($this->ws, fn () => app(OptOutTombstones::class)->hash('201012345678')));
});

it('no longer depends on APP_KEY: an app key rotation without any previous key still finds the tombstone', function (): void {
    config(['contacts.tombstones.key' => tombKey()]);
    inWs($this->ws, fn () => app(ContactConsents::class)->revokePhones(['201012345678'], ConsentPurpose::Marketing, ConsentSource::StopWord));
    tombErase($this->headers, '01012345678')->assertCreated();
    config(['app.key' => 'base64:'.base64_encode(random_bytes(32)), 'app.previous_keys' => []]);

    expect(inWs($this->ws, fn () => app(OptOutTombstones::class)->blocks('201012345678', ConsentPurpose::Marketing)))->toBeTrue()
        ->and(inWs($this->ws, fn () => DB::table('contacts_optout_tombstones')->count()))->toBe(1);
});

it('finds a tombstone after a TOMBSTONE_KEY rotation through the previous key and carries it to the new key', function (): void {
    $old = tombKey();
    config(['contacts.tombstones.key' => $old]);
    inWs($this->ws, fn () => app(ContactConsents::class)->revokePhones(['201012345678'], ConsentPurpose::Marketing, ConsentSource::StopWord));
    tombErase($this->headers, '01012345678')->assertCreated();
    $sealedOld = (string) inWs($this->ws, fn () => DB::table('contacts_optout_tombstones')->value('phone_hash'));

    // the new key alone: the old tombstone is not found
    config(['contacts.tombstones.key' => tombKey(), 'contacts.tombstones.previous_keys' => []]);
    expect(inWs($this->ws, fn () => app(OptOutTombstones::class)->blocks('201012345678', ConsentPurpose::Marketing)))->toBeFalse();

    // with the old one as a previous key it is, and a copy is written under the new key
    config(['contacts.tombstones.previous_keys' => [$old]]);
    expect(inWs($this->ws, fn () => app(OptOutTombstones::class)->blocks('201012345678', ConsentPurpose::Marketing)))->toBeTrue()
        ->and(inWs($this->ws, fn () => DB::table('contacts_optout_tombstones')->count()))->toBe(2)
        ->and(inWs($this->ws, fn () => DB::table('contacts_optout_tombstones')->where('phone_hash', app(OptOutTombstones::class)->hash('201012345678'))->exists()))->toBeTrue();
    // the copy keeps the opt-out's facts
    expect((array) inWs($this->ws, fn () => DB::table('contacts_optout_tombstones')->where('phone_hash', '!=', $sealedOld)->sole(['channel', 'purpose', 'source'])))
        ->toBe(['channel' => 'whatsapp', 'purpose' => 'marketing', 'source' => 'stop_word']);
    config(['contacts.tombstones.previous_keys' => []]);
    expect(inWs($this->ws, fn () => app(OptOutTombstones::class)->blocks('201012345678', ConsentPurpose::Marketing)))->toBeTrue();
});

it('re-keys every tombstone of a previous key with trik:tombstones:rekey, on every shard, idempotently, without the numbers', function (): void {
    // The command works on the shards' owner connections, outside this test's transaction: its fixtures are committed
    // through the owner connections (a workspace and its tombstones on every shard database; the catalog keeps the
    // workspace too) and removed at the end. Committed rows are fenced: a fixed slug prefix, cleared before and after,
    // so a run killed half way can't leave anything another test (or the next run) would see.
    $shards = app(Shards::class);
    $clear = function () use ($shards): void {
        foreach ($shards->ownerConnections() as $connection) {
            $db = DB::connection($connection);
            $ids = $db->table('workspaces')->where('slug', 'like', 'tomb-rekey-%')->pluck('id')->all();
            $db->table('workspaces')->whereIn('id', $ids)->delete(); // cascades to the tombstones
            $db->table('workspaces_organizations')->where('name', 'tomb-rekey')->delete();
        }
    };
    $clear();
    $ws = (string) Str::uuid7();
    $org = (string) Str::uuid7();
    foreach ($shards->ownerConnections() as $connection) {
        DB::connection($connection)->table('workspaces_organizations')->insert(['id' => $org, 'name' => 'tomb-rekey', 'created_at' => now(), 'updated_at' => now()]);
        DB::connection($connection)->table('workspaces')->insert(['id' => $ws, 'organization_id' => $org, 'name' => 'Tombstones', 'slug' => 'tomb-rekey-'.$ws, 'created_at' => now(), 'updated_at' => now()]);
    }
    try {
        $old = tombKey();
        $new = tombKey();
        config(['contacts.tombstones.key' => $old]);
        $kOld = TombstoneKeys::current();
        config(['contacts.tombstones.key' => $new]);
        $kNew = TombstoneKeys::current();
        $legacy = TombstoneToken::legacy($ws, '201044445555', TombstoneToken::legacySecret((string) config('app.key')));
        $row = fn (string $hash, string $purpose = 'marketing', string $day = '2026-12-10'): array => ['workspace_id' => $ws, 'phone_hash' => $hash,
            'channel' => 'whatsapp', 'purpose' => $purpose, 'source' => 'stop_word', 'opted_out_on' => $day];
        // every shard database gets the same five rows (a workspace lives on one shard; the command must not care which)
        $owners = $shards->shardOwners();
        foreach ($owners as $connection) {
            DB::connection($connection)->table('contacts_optout_tombstones')->insert([
                $row(TombstoneToken::seal($ws, '201012345678', $kOld)),
                $row(TombstoneToken::seal($ws, '201011112222', $kOld), 'marketing', '2026-12-11'),
                $row(TombstoneToken::seal($ws, '201011112222', $kOld), 'utility', '2026-12-11'),
                $row(TombstoneToken::seal($ws, '201033334444', $kNew), 'marketing', '2026-12-12'), // already current
                $row($legacy, 'marketing', '2026-12-09'), // before the dedicated key: can't be moved
            ]);
        }
        $rows = fn (string $connection): array => DB::connection($connection)->table('contacts_optout_tombstones')->where('workspace_id', $ws)->orderBy('opted_out_on')->orderBy('purpose')
            ->get(['phone_hash', 'purpose', 'opted_out_on'])->map(fn ($r) => [(string) $r->phone_hash, (string) $r->purpose, substr((string) $r->opted_out_on, 0, 10)])->all();
        $all = fn (): array => array_map($rows, $owners);
        $before = $all();

        // rotate: the new key current, the old one previous
        config(['contacts.tombstones.previous_keys' => [$old]]);
        expect(Artisan::call('trik:tombstones:rekey', ['--dry-run' => true]))->toBe(0)
            ->and(Artisan::output())->toContain('Would re-key')->toContain('Dry run')
            ->and($all())->toBe($before);

        expect(Artisan::call('trik:tombstones:rekey', ['--batch' => 1]))->toBe(0); // one row per batch: the keyset carries on
        $output = Artisan::output();
        foreach ($owners as $connection) {
            expect($rows($connection))->toBe([
                [$legacy, 'marketing', '2026-12-09'],
                [TombstoneToken::seal($ws, '201012345678', $kNew), 'marketing', '2026-12-10'],
                [TombstoneToken::seal($ws, '201011112222', $kNew), 'marketing', '2026-12-11'],
                [TombstoneToken::seal($ws, '201011112222', $kNew), 'utility', '2026-12-11'],
                [TombstoneToken::seal($ws, '201033334444', $kNew), 'marketing', '2026-12-12'],
            ], "shard {$connection}");
        }
        // counts only: never a key or a token; the legacy row is counted and left
        expect($output)->not->toContain($old)->not->toContain($new)->not->toContain($before[0][1][0])->not->toContain($legacy)
            ->and($output)->toContain('no tombstone key opens');

        // a second run changes nothing
        $after = $all();
        expect(Artisan::call('trik:tombstones:rekey'))->toBe(0)
            ->and($all())->toBe($after);
    } finally {
        $clear();
    }
    expect(collect($shards->ownerConnections())->sum(fn (string $c): int => DB::connection($c)->table('workspaces')->where('id', $ws)->count()))->toBe(0);
});

it('keeps matching tombstones written before the dedicated key through the legacy APP_KEY fallback, until it is turned off', function (): void {
    config(['contacts.tombstones.key' => tombKey()]);
    $appKey = (string) config('app.key');
    // as #588 wrote them: HMAC-SHA256 under a secret derived from APP_KEY
    $legacy = fn (string $digits): string => TombstoneToken::legacy($this->ws, $digits, TombstoneToken::legacySecret($appKey));
    inWs($this->ws, fn () => DB::table('contacts_optout_tombstones')->insert([
        ['workspace_id' => $this->ws, 'phone_hash' => $legacy('201012345678'), 'channel' => 'whatsapp', 'purpose' => 'marketing', 'source' => 'stop_word', 'opted_out_on' => '2026-12-10'],
        ['workspace_id' => $this->ws, 'phone_hash' => $legacy('201011112222'), 'channel' => 'whatsapp', 'purpose' => 'utility', 'source' => 'manual', 'opted_out_on' => '2026-12-11'],
    ]));

    // even after an APP_KEY rotation, while the old app key is in APP_PREVIOUS_KEYS; never silently: each lookup that
    // matched through the fallback logs a count (no number, no token)
    $logged = [];
    Log::listen(function (MessageLogged $m) use (&$logged): void {
        if (str_contains($m->message, 'legacy APP_KEY fallback')) {
            $logged[] = [$m->level, $m->context];
        }
    });
    config(['app.key' => 'base64:'.base64_encode(random_bytes(32)), 'app.previous_keys' => [$appKey]]);
    expect(inWs($this->ws, fn () => app(OptOutTombstones::class)->blocks('201012345678', ConsentPurpose::Marketing)))->toBeTrue()
        // the match is copied under TOMBSTONE_KEY
        ->and(inWs($this->ws, fn () => DB::table('contacts_optout_tombstones')->where('phone_hash', app(OptOutTombstones::class)->hash('201012345678'))->value('opted_out_on')))->toStartWith('2026-12-10');

    expect($logged)->toBe([['warning', ['tombstone_legacy_matches' => 1]]]);

    // a contact created again for the other number gets its opt-out back through the fallback too
    $id = inWs($this->ws, fn () => app(ContactDirectory::class)->resolve(['201011112222' => 'Ali'])['201011112222']);
    expect(inWs($this->ws, fn () => app(ContactConsents::class)->mayReceive($id, ConsentPurpose::Utility)))->toBeFalse();

    // the legacy rows stay (the app never deletes a tombstone; the re-key command counts them and leaves them)
    expect(inWs($this->ws, fn () => DB::table('contacts_optout_tombstones')->whereIn('phone_hash', [$legacy('201012345678'), $legacy('201011112222')])->count()))->toBe(2);

    // fallback off: the copied one still matches, a legacy-only row no longer does
    config(['contacts.tombstones.legacy_app_key' => false]);
    inWs($this->ws, fn () => DB::table('contacts_optout_tombstones')->insert(
        ['workspace_id' => $this->ws, 'phone_hash' => $legacy('201033334444'), 'channel' => 'whatsapp', 'purpose' => 'marketing', 'source' => 'stop_word', 'opted_out_on' => '2026-12-12'],
    ));
    expect(inWs($this->ws, fn () => app(OptOutTombstones::class)->blocks('201012345678', ConsentPurpose::Marketing)))->toBeTrue()
        ->and(inWs($this->ws, fn () => app(OptOutTombstones::class)->blocks('201033334444', ConsentPurpose::Marketing)))->toBeFalse();
});

it('refuses to write a tombstone in production without TOMBSTONE_KEY: the erasure waits, the customer stays as they were', function (): void {
    Queue::fake([SendOutgoingMessage::class, ProcessPrivacyRequest::class]);
    inWs($this->ws, fn () => app(ContactConsents::class)->revokePhones(['201012345678'], ConsentPurpose::Marketing, ConsentSource::StopWord));
    $requestId = tombErase($this->headers, '01012345678')->assertCreated()->json('data.id');
    config(['contacts.tombstones.key' => '']);
    app()->detectEnvironment(fn (): string => 'production');

    expect(fn () => inWs($this->ws, fn () => app(OptOutTombstones::class)->bury(['201012345678'])))->toThrow(TombstoneKeyMissing::class, 'TOMBSTONE_KEY is not set');
    expect(fn () => app()->call([new ProcessPrivacyRequest($this->ws, (string) $requestId), 'handle']))->toThrow(TombstoneKeyMissing::class);
    expect(inWs($this->ws, fn () => DB::table('contacts_contacts')->where('phone', '201012345678')->exists()))->toBeTrue()
        ->and(inWs($this->ws, fn () => DB::table('contacts_consents')->count()))->toBe(1)
        ->and(inWs($this->ws, fn () => DB::table('contacts_optout_tombstones')->count()))->toBe(0)
        ->and(inWs($this->ws, fn () => DB::table('compliance_requests')->where('id', $requestId)->first(['status', 'error'])))
        ->status->toBe('pending')->error->toContain('TOMBSTONE_KEY');

    // lookups don't fail without it (a new chat, the API): nothing sealed with a key that isn't there
    config(['contacts.tombstones.legacy_app_key' => false]);
    $id = inWs($this->ws, fn () => app(ContactDirectory::class)->resolve(['201099998888' => null])['201099998888']);
    expect($id)->toBeString()
        ->and(inWs($this->ws, fn () => app(OptOutTombstones::class)->blocks('201099998888', ConsentPurpose::Marketing)))->toBeFalse();

    // too short is refused anywhere
    app()->detectEnvironment(fn (): string => 'testing');
    config(['contacts.tombstones.key' => 'short']);
    expect(fn () => inWs($this->ws, fn () => app(OptOutTombstones::class)->bury(['201012345678'])))->toThrow(TombstoneKeyMissing::class, 'shorter than 32 bytes');

    // once the key is set, the retried erasure goes through and keeps the tombstone
    app()->detectEnvironment(fn (): string => 'production');
    config(['contacts.tombstones.key' => tombKey()]);
    app()->call([new ProcessPrivacyRequest($this->ws, (string) $requestId), 'handle']);
    expect(inWs($this->ws, fn () => DB::table('contacts_contacts')->where('phone', '201012345678')->exists()))->toBeFalse()
        ->and(inWs($this->ws, fn () => app(OptOutTombstones::class)->blocks('201012345678', ConsentPurpose::Marketing)))->toBeTrue();
});

it('is append-only for the app: no update or delete of a tombstone', function (): void {
    inWs($this->ws, fn () => app(ContactConsents::class)->revokePhones(['201012345678'], ConsentPurpose::Marketing, ConsentSource::StopWord));
    tombErase($this->headers, '01012345678')->assertCreated();

    expect(fn () => inWs($this->ws, fn () => DB::transaction(fn () => DB::table('contacts_optout_tombstones')->delete())))
        ->toThrow(QueryException::class);
});
