<?php

declare(strict_types=1);

use App\Support\Realtime\Realtime;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Modules\Contacts\Application\ContactConsents;
use Modules\Contacts\Application\ContactDirectory;
use Modules\Contacts\Application\OptOutTombstones;
use Modules\Contacts\Domain\ConsentPurpose;
use Modules\Contacts\Domain\ConsentSource;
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

it('finds a tombstone after an app key rotation and carries it to the new key', function (): void {
    inWs($this->ws, fn () => app(ContactConsents::class)->revokePhones(['201012345678'], ConsentPurpose::Marketing, ConsentSource::StopWord));
    tombErase($this->headers, '01012345678')->assertCreated();
    $old = (string) config('app.key');
    config(['app.key' => 'base64:'.base64_encode(random_bytes(32)), 'app.previous_keys' => [$old]]);

    expect(inWs($this->ws, fn () => app(OptOutTombstones::class)->blocks('201012345678', ConsentPurpose::Marketing)))->toBeTrue()
        ->and(inWs($this->ws, fn () => DB::table('contacts_optout_tombstones')->count()))->toBe(2);
    config(['app.previous_keys' => []]);
    expect(inWs($this->ws, fn () => app(OptOutTombstones::class)->blocks('201012345678', ConsentPurpose::Marketing)))->toBeTrue();
});

it('is append-only for the app: no update or delete of a tombstone', function (): void {
    inWs($this->ws, fn () => app(ContactConsents::class)->revokePhones(['201012345678'], ConsentPurpose::Marketing, ConsentSource::StopWord));
    tombErase($this->headers, '01012345678')->assertCreated();

    expect(fn () => inWs($this->ws, fn () => DB::transaction(fn () => DB::table('contacts_optout_tombstones')->delete())))
        ->toThrow(QueryException::class);
});
