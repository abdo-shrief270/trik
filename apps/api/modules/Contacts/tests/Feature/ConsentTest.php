<?php

declare(strict_types=1);

use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Modules\Contacts\Application\ContactConsents;
use Modules\Contacts\Application\ContactDirectory;
use Modules\Contacts\Application\RevokeConsentOnStopWords;
use Modules\Contacts\Domain\ConsentPurpose;
use Modules\Contacts\Domain\ConsentSource;
use Modules\WhatsApp\Application\ConnectNumber;
use Modules\WhatsApp\Application\Events\LoggedMessage;
use Modules\WhatsApp\Application\Events\MessagesLogged;
use Modules\WhatsApp\Application\Jobs\SendOutgoingMessage;
use Modules\WhatsApp\Domain\Direction;
use Modules\WhatsApp\Domain\Provider;
use Modules\WhatsApp\Infrastructure\Models\WhatsAppNumber;
use Modules\Workspaces\Domain\WorkspaceRole;

/** The contact id of these phone digits in the workspace (created when new). */
function consentContact(string $ws, string $phone = '201012345678'): string
{
    return inWs($ws, fn (): string => app(ContactDirectory::class)->resolve([$phone => null])[$phone]);
}

/** Ledger rows of a workspace, oldest first. */
function consentRows(string $ws): array
{
    return inWs($ws, fn (): array => DB::table('contacts_consents')->orderBy('id')
        ->get(['contact_id', 'purpose', 'status', 'source', 'attested', 'actor_id'])->map(fn ($r): array => (array) $r)->all());
}

function consentCsv(string $contents): UploadedFile
{
    return UploadedFile::fake()->createWithContent('numbers.csv', $contents);
}

function consentImport(array $headers, string $contents, array $extra = []): TestResponse
{
    return inboxAs($headers)->withHeader('Idempotency-Key', (string) Str::uuid())
        ->post('/v1/contacts/consent/imports', ['file' => consentCsv($contents), 'attested' => '1', ...$extra], ['Accept' => 'application/json']);
}

beforeEach(function (): void {
    config(['trik.features.campaigns' => 'all']);
    Queue::fake([SendOutgoingMessage::class]);
    $this->owner = ownerWithWorkspace('Laila Fashion');
    $this->ws = $this->owner['workspace'];
});

describe('the consent API', function (): void {
    it('grants with the attestation, revokes, keeps the history and writes nothing for a repeat', function (): void {
        $contact = consentContact($this->ws);

        inboxAs($this->owner['headers'])->getJson("/v1/contacts/{$contact}/consent")->assertOk()
            ->assertJsonPath('data.contact.phone', '201012345678')
            ->assertJsonPath('data.states.0.purpose', 'marketing')
            ->assertJsonPath('data.states.0.status', 'none')
            ->assertJsonPath('data.may_receive', ['marketing' => false, 'utility' => true]);

        inboxAs($this->owner['headers'])->putJson("/v1/contacts/{$contact}/consent", ['purpose' => 'marketing', 'status' => 'granted'])
            ->assertStatus(422)->assertJsonPath('code', 'validation-failed');
        inboxAs($this->owner['headers'])->putJson("/v1/contacts/{$contact}/consent", ['purpose' => 'marketing', 'status' => 'granted', 'attested' => false])
            ->assertStatus(422);
        inboxAs($this->owner['headers'])->putJson("/v1/contacts/{$contact}/consent", ['purpose' => 'promo', 'status' => 'granted', 'attested' => true])
            ->assertStatus(422);

        $granted = inboxAs($this->owner['headers'])->putJson("/v1/contacts/{$contact}/consent", ['purpose' => 'marketing', 'status' => 'granted', 'attested' => true])
            ->assertOk()->assertJsonPath('data.states.0.status', 'granted')->assertJsonPath('data.states.0.source', 'manual')
            ->assertJsonPath('data.states.0.attested', true)->assertJsonPath('data.states.0.actor_id', $this->owner['user']->id)
            ->assertJsonPath('data.may_receive', ['marketing' => true, 'utility' => true]);
        expect($granted->json('data.states.0.changed_at'))->not->toBeNull();

        inboxAs($this->owner['headers'])->putJson("/v1/contacts/{$contact}/consent", ['purpose' => 'marketing', 'status' => 'granted', 'attested' => true])->assertOk();
        expect(consentRows($this->ws))->toHaveCount(1);

        inboxAs($this->owner['headers'])->putJson("/v1/contacts/{$contact}/consent", ['purpose' => 'utility', 'status' => 'revoked'])->assertOk()
            ->assertJsonPath('data.states.1.status', 'revoked')
            ->assertJsonPath('data.may_receive', ['marketing' => true, 'utility' => false]);

        $history = inboxAs($this->owner['headers'])->getJson("/v1/contacts/{$contact}/consent/history?per_page=1")->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.purpose', 'utility')->assertJsonPath('data.0.status', 'revoked');
        inboxAs($this->owner['headers'])->getJson("/v1/contacts/{$contact}/consent/history?per_page=1&cursor=".$history->json('meta.next_cursor'))->assertOk()
            ->assertJsonPath('data.0.purpose', 'marketing')->assertJsonPath('data.0.status', 'granted')->assertJsonPath('data.0.source', 'manual');
        inboxAs($this->owner['headers'])->getJson("/v1/contacts/{$contact}/consent/history?cursor=garbage")->assertStatus(400);
    });

    it('lets agents view consent but not change or import it', function (): void {
        $contact = consentContact($this->ws);
        $agent = teammate($this->ws, WorkspaceRole::Agent);
        $admin = teammate($this->ws, WorkspaceRole::Admin);

        inboxAs($agent['headers'])->getJson("/v1/contacts/{$contact}/consent")->assertOk();
        inboxAs($agent['headers'])->getJson("/v1/contacts/{$contact}/consent/history")->assertOk();
        inboxAs($agent['headers'])->putJson("/v1/contacts/{$contact}/consent", ['purpose' => 'marketing', 'status' => 'granted', 'attested' => true])
            ->assertForbidden()->assertJsonPath('code', 'missing-permission');
        consentImport($agent['headers'], "201012345678\n")->assertForbidden();

        inboxAs($admin['headers'])->putJson("/v1/contacts/{$contact}/consent", ['purpose' => 'marketing', 'status' => 'granted', 'attested' => true])->assertOk();
        consentImport($admin['headers'], "201012345679\n")->assertOk()->assertJsonPath('data.granted', 1);
    });

    it("never shows or changes another workspace's contacts (IDOR)", function (): void {
        $other = ownerWithWorkspace('Other Store');
        $theirs = consentContact($other['workspace'], '201099999999');

        inboxAs($this->owner['headers'])->getJson("/v1/contacts/{$theirs}/consent")->assertNotFound();
        inboxAs($this->owner['headers'])->getJson("/v1/contacts/{$theirs}/consent/history")->assertNotFound();
        inboxAs($this->owner['headers'])->putJson("/v1/contacts/{$theirs}/consent", ['purpose' => 'marketing', 'status' => 'granted', 'attested' => true])->assertNotFound();
        // their header with our token: not a member
        inboxAs([...$this->owner['headers'], 'X-Workspace-Id' => $other['workspace']])->getJson("/v1/contacts/{$theirs}/consent")->assertForbidden();
        expect(consentRows($other['workspace']))->toBe([]);

        // the service refuses a foreign id too (row-level security and the workspace filter)
        expect(inWs($this->ws, fn () => app(ContactConsents::class)->grant($theirs, ConsentPurpose::Marketing, ConsentSource::Api, null, true)))->toBeFalse()
            ->and(inWs($this->ws, fn () => app(ContactConsents::class)->grant('not-a-uuid', ConsentPurpose::Marketing, ConsentSource::Api, null, true)))->toBeFalse();
    });

    it('is behind the campaigns feature flag', function (): void {
        config(['trik.features.campaigns' => 'none']);
        $contact = consentContact($this->ws);

        inboxAs($this->owner['headers'])->getJson("/v1/contacts/{$contact}/consent")->assertNotFound();
        consentImport($this->owner['headers'], "201012345678\n")->assertNotFound();
    });

    it('keeps the ledger append-only for the app role', function (): void {
        $contact = consentContact($this->ws);
        inWs($this->ws, fn () => app(ContactConsents::class)->grant($contact, ConsentPurpose::Marketing, ConsentSource::Manual, null, true));

        expect(fn () => inWs($this->ws, fn () => DB::transaction(fn () => DB::table('contacts_consents')->update(['status' => 'revoked']))))->toThrow(QueryException::class)
            ->and(fn () => inWs($this->ws, fn () => DB::transaction(fn () => DB::table('contacts_consents')->delete())))->toThrow(QueryException::class)
            ->and(fn () => inWs($this->ws, fn () => app(ContactConsents::class)->grant($contact, ConsentPurpose::Utility, ConsentSource::Manual, null, false)))->toThrow(InvalidArgumentException::class)
            ->and(fn () => inWs($this->ws, fn () => app(ContactConsents::class)->grant($contact, ConsentPurpose::Utility, ConsentSource::StopWord, null, true)))->toThrow(InvalidArgumentException::class);
    });
});

describe('the CSV import', function (): void {
    it('normalises, dedupes, reports refused rows and creates contacts', function (): void {
        $csv = "name;phone\nMona;01012345678\nAli;+20 101 234 5678\nSara;٠١٠٢٢٢٢٣٣٣٣\nBad;12\nEmpty;\n\nOmar;00966501234567\n";

        consentImport($this->owner['headers'], $csv)->assertOk()->assertExactJson(['data' => [
            'rows' => 6, 'accepted' => 3, 'granted' => 3, 'already_granted' => 0, 'opted_out' => 0, 'duplicates' => 1, 'rejected' => 2,
            'errors' => [['line' => 5, 'value' => '12', 'reason' => 'invalid-phone'], ['line' => 6, 'value' => '', 'reason' => 'missing-phone']],
        ]]);

        $phones = inWs($this->ws, fn () => DB::table('contacts_contacts')->orderBy('phone')->pluck('phone')->all());
        expect($phones)->toBe(['201012345678', '201022223333', '966501234567'])
            ->and(collect(consentRows($this->ws))->pluck('source')->unique()->all())->toBe(['csv_import'])
            ->and(collect(consentRows($this->ws))->pluck('attested')->unique()->all())->toBe([true])
            ->and(consentRows($this->ws)[0]['actor_id'])->toBe($this->owner['user']->id);

        // the same file again changes nothing
        consentImport($this->owner['headers'], $csv)->assertOk()->assertJsonPath('data.granted', 0)->assertJsonPath('data.already_granted', 3);
        expect(consentRows($this->ws))->toHaveCount(3);
    });

    it('never grants again a number that opted out', function (): void {
        $contact = consentContact($this->ws, '201012345678');
        inWs($this->ws, fn () => app(ContactConsents::class)->revokePhones(['201012345678'], ConsentPurpose::Marketing, ConsentSource::StopWord));

        consentImport($this->owner['headers'], "201012345678\n201011111111\n")->assertOk()
            ->assertJsonPath('data.granted', 1)->assertJsonPath('data.opted_out', 1);
        expect(inWs($this->ws, fn () => app(ContactConsents::class)->current($contact)['marketing']->status->value))->toBe('revoked');

        // a team member may, one contact at a time (the customer opted in again)
        inboxAs($this->owner['headers'])->putJson("/v1/contacts/{$contact}/consent", ['purpose' => 'marketing', 'status' => 'granted', 'attested' => true])
            ->assertOk()->assertJsonPath('data.states.0.status', 'granted');
    });

    it('imports utility consent on its own', function (): void {
        consentImport($this->owner['headers'], "201012345678\n", ['purpose' => 'utility'])->assertOk()->assertJsonPath('data.granted', 1);
        expect(consentRows($this->ws)[0]['purpose'])->toBe('utility');
    });

    it('never lets a utility import bring back a customer who said stop', function (): void {
        $stopped = consentContact($this->ws, '201012345678');
        $marketingOnly = consentContact($this->ws, '201012345679');
        inWs($this->ws, function () use ($marketingOnly): void {
            app(ContactConsents::class)->revokePhones(['201012345678'], ConsentPurpose::Marketing, ConsentSource::StopWord);
            app(ContactConsents::class)->grant($marketingOnly, ConsentPurpose::Marketing, ConsentSource::Manual, null, true);
        });

        consentImport($this->owner['headers'], "201012345678\n201012345679\n", ['purpose' => 'utility'])->assertOk()
            ->assertJsonPath('data.granted', 1)->assertJsonPath('data.opted_out', 1);
        expect(inWs($this->ws, fn () => app(ContactConsents::class)->mayReceive($stopped, ConsentPurpose::Utility)))->toBeFalse()
            ->and(inWs($this->ws, fn () => app(ContactConsents::class)->mayReceive($marketingOnly, ConsentPurpose::Utility)))->toBeTrue()
            ->and(inWs($this->ws, fn () => collect(iterator_to_array(app(ContactConsents::class)->audience(ConsentPurpose::Utility), false))->flatten(1)->pluck('contact_id')->all()))
            ->toBe([$marketingOnly]);
    });

    it('refuses an unattested grant in the database itself', function (): void {
        $contact = consentContact($this->ws);

        expect(fn () => inWs($this->ws, fn () => DB::transaction(fn () => DB::table('contacts_consents')->insert([
            'id' => (string) Str::uuid7(), 'workspace_id' => $this->ws, 'contact_id' => $contact, 'channel' => 'whatsapp',
            'purpose' => 'marketing', 'status' => 'granted', 'source' => 'api', 'attested' => false,
        ]))))->toThrow(QueryException::class, 'check');
        expect(consentRows($this->ws))->toBe([]);
    });

    it('needs the attestation, a key, a small file and at most 50,000 rows', function (): void {
        inboxAs($this->owner['headers'])->withHeader('Idempotency-Key', (string) Str::uuid())
            ->post('/v1/contacts/consent/imports', ['file' => consentCsv("201012345678\n")], ['Accept' => 'application/json'])->assertStatus(422);
        consentImport($this->owner['headers'], "201012345678\n", ['attested' => '0'])->assertStatus(422);
        inboxAs($this->owner['headers'])->post('/v1/contacts/consent/imports', ['file' => consentCsv("201012345678\n"), 'attested' => '1'], ['Accept' => 'application/json'])
            ->assertStatus(400)->assertJsonPath('code', 'idempotency-key-required');
        inboxAs($this->owner['headers'])->withHeader('Idempotency-Key', (string) Str::uuid())
            ->post('/v1/contacts/consent/imports', ['file' => UploadedFile::fake()->create('numbers.csv', 1100, 'text/csv'), 'attested' => '1'], ['Accept' => 'application/json'])
            ->assertStatus(422);
        inboxAs($this->owner['headers'])->withHeader('Idempotency-Key', (string) Str::uuid())
            ->post('/v1/contacts/consent/imports', ['file' => UploadedFile::fake()->create('numbers.pdf', 1, 'application/pdf'), 'attested' => '1'], ['Accept' => 'application/json'])
            ->assertStatus(422);
        consentImport($this->owner['headers'], str_repeat("1\n", 50_001))->assertStatus(422)->assertJsonPath('code', 'import-too-large');
        expect(consentRows($this->ws))->toBe([]);
    });

    it('imports 50,000 numbers in one request', function (): void {
        $csv = implode("\n", array_map(fn (int $i): string => '2010'.str_pad((string) $i, 8, '0', STR_PAD_LEFT), range(1, 50_000)));
        $queries = 0;
        DB::listen(function () use (&$queries): void {
            $queries++;
        });
        $started = microtime(true);
        consentImport($this->owner['headers'], $csv)->assertOk()->assertJsonPath('data.granted', 50_000);
        $seconds = microtime(true) - $started;

        expect(inWs($this->ws, fn () => DB::table('contacts_consents')->count()))->toBe(50_000)
            ->and($queries)->toBeLessThan(120) // 50 statements for the numbers, plus the request's own
            ->and($seconds)->toBeLessThan(20);
    });

    it('reads no consents for the numbers it has just created, however many the shop has', function (): void {
        $writes = [];
        DB::listen(function (QueryExecuted $q) use (&$writes): void {
            if (str_contains($q->sql, 'insert into contacts_consents')) {
                $writes[] = str_contains($q->sql, 'from contacts_consents');
            }
        });
        $phones = fn (string $prefix): string => implode("\n", array_map(fn (int $i): string => $prefix.str_pad((string) $i, 6, '0', STR_PAD_LEFT), range(1, 1000)));
        consentImport($this->owner['headers'], $phones('201000'))->assertOk()->assertJsonPath('data.granted', 1000);
        consentImport($this->owner['headers'], $phones('201100'))->assertOk()->assertJsonPath('data.granted', 1000);
        // the same ones again, and a new one beside them
        $mixed = consentImport($this->owner['headers'], $phones('201000')."\n201200000001")->assertOk();
        expect($mixed->json('data'))->toMatchArray(['granted' => 1, 'already_granted' => 1000])
            ->and($writes)->toBe([false, false, true, false]); // the last chunk holds only the new one
    });
});

describe('stop words', function (): void {
    beforeEach(function (): void {
        $this->number = inWs($this->ws, fn (): WhatsAppNumber => app(ConnectNumber::class)->handle(Provider::Fake, 'PNID-1', ['api_key' => 'k']));
    });

    it('revokes marketing and utility consent when a customer writes one, with no reply (#127)', function (): void {
        $contact = consentContact($this->ws, '201012345678');
        inWs($this->ws, fn () => app(ContactConsents::class)->grant($contact, ConsentPurpose::Marketing, ConsentSource::Manual, null, true));
        // an explicit utility grant does not survive a STOP either: it ends every broadcast
        inWs($this->ws, fn () => app(ContactConsents::class)->grant($contact, ConsentPurpose::Utility, ConsentSource::Manual, null, true));

        deliver($this->number, customerWrites(from: '201012345678', text: '  إلغاء الإشتراك. ', id: 'wamid.S1'));

        $states = inWs($this->ws, fn () => app(ContactConsents::class)->current($contact));
        expect($states['marketing']->status->value)->toBe('revoked')
            ->and($states['marketing']->source?->value)->toBe('stop_word')
            ->and($states['marketing']->actorId)->toBeNull()
            ->and($states['utility']->status->value)->toBe('revoked')
            ->and($states['utility']->source?->value)->toBe('stop_word')
            ->and(inWs($this->ws, fn () => [app(ContactConsents::class)->mayReceive($contact, ConsentPurpose::Marketing), app(ContactConsents::class)->mayReceive($contact, ConsentPurpose::Utility)]))
            ->toBe([false, false]);
        Queue::assertNothingPushed();

        // again (another message): nothing more is written
        deliver($this->number, customerWrites(from: '201012345678', text: 'STOP', id: 'wamid.S2'));
        expect(consentRows($this->ws))->toHaveCount(4);
    });

    it('opts out a customer it has never seen, and ignores longer messages', function (): void {
        deliver($this->number, customerWrites(from: '201055555555', text: 'توقّف', id: 'wamid.N1'));
        deliver($this->number, customerWrites(from: '201066666666', text: 'please stop calling me', id: 'wamid.N2'));

        $rows = consentRows($this->ws);
        $contact = inWs($this->ws, fn () => DB::table('contacts_contacts')->where('phone', '201055555555')->first());
        expect($rows)->toHaveCount(2)
            ->and(collect($rows)->pluck('purpose')->sort()->values()->all())->toBe(['marketing', 'utility'])
            ->and($rows[0])->toMatchArray(['contact_id' => $contact->id, 'status' => 'revoked', 'source' => 'stop_word', 'attested' => false])
            ->and($rows[1])->toMatchArray(['contact_id' => $contact->id, 'status' => 'revoked', 'source' => 'stop_word', 'attested' => false])
            ->and($contact->name)->toBe('Mona'); // the inbox still fills the profile name
    });

    it("opts out only in the customer's own workspace, once per message (webhook replay)", function (): void {
        $other = ownerWithWorkspace('Other Store');
        $theirs = consentContact($other['workspace'], '201012345678');
        inWs($other['workspace'], fn () => app(ContactConsents::class)->grant($theirs, ConsentPurpose::Marketing, ConsentSource::Manual, null, true));

        $payload = customerWrites(from: '201012345678', text: 'stop', id: 'wamid.R1');
        deliver($this->number, $payload);
        deliver($this->number, $payload); // the provider redelivers it

        expect(consentRows($this->ws))->toHaveCount(2)
            ->and(inWs($other['workspace'], fn () => app(ContactConsents::class)->current($theirs)['marketing']->status->value))->toBe('granted')
            ->and(consentRows($other['workspace']))->toHaveCount(1);
    });

    it('comes after the inbox has locked the customers of the whole batch in one order, and announced the new ones', function (): void {
        $statements = [];
        DB::listen(function (QueryExecuted $q) use (&$statements): void {
            if (str_contains($q->sql, 'insert into contacts_contacts')) {
                $statements[] = array_values(array_filter(['201055555555', '201011111111'], fn (string $phone): bool => str_contains(json_encode($q->bindings), $phone)));
            }
        });
        $payload = customerWrites(from: '201055555555', text: 'stop', id: 'wamid.L1');
        $payload['entry'][] = customerWrites(from: '201011111111', text: 'hello', id: 'wamid.L2')['entry'][0];
        deliver($this->number, $payload);

        expect($statements)->toBe([['201055555555', '201011111111'], ['201055555555']])->and(consentRows($this->ws))->toHaveCount(2);
    });

    it('costs no query for a batch without stop words and two for a batch with many', function (): void {
        $message = fn (string $phone, string $text, Direction $direction = Direction::Inbound, string $type = 'text'): LoggedMessage => new LoggedMessage(
            (string) Str::uuid7(), $this->number->id, $direction, $phone, $type, now(), $text,
        );
        $listener = app(RevokeConsentOnStopWords::class);
        $batch = [];
        foreach (range(1, 300) as $i) {
            $batch[] = $message('2010200'.str_pad((string) $i, 5, '0', STR_PAD_LEFT), $i % 2 === 0 ? 'Unsubscribe' : 'ايقاف');
            $batch[] = $message('2010200'.str_pad((string) $i, 5, '0', STR_PAD_LEFT), 'stop');
        }

        [$quiet, $busy] = inWs($this->ws, function () use ($listener, $message, $batch): array {
            $queries = 0;
            DB::listen(function () use (&$queries): void {
                $queries++;
            });
            $listener->handle(new MessagesLogged($this->ws, [
                $message('201011111111', 'hello'), $message('201011111112', 'stop', Direction::Outbound), $message('201011111113', 'stop', type: 'image'),
            ]));
            $quiet = $queries;
            $listener->handle(new MessagesLogged($this->ws, $batch));

            return [$quiet, $queries - $quiet];
        });

        expect($quiet)->toBe(0)
            ->and($busy)->toBe(2)
            ->and(consentRows($this->ws))->toHaveCount(600);
    });
});

describe('the audience', function (): void {
    it('holds opted-in contacts for marketing and everyone but opt-outs for utility, like ConsentRules', function (): void {
        $consents = app(ContactConsents::class);
        $c = [];
        foreach (['granted' => '201000000001', 'revoked' => '201000000002', 'none' => '201000000003', 'regranted' => '201000000004', 'utility_only' => '201000000005', 'utility_revoked' => '201000000006'] as $k => $phone) {
            $c[$k] = consentContact($this->ws, $phone);
        }
        inWs($this->ws, function () use ($consents, $c): void {
            $consents->grant($c['granted'], ConsentPurpose::Marketing, ConsentSource::Manual, null, true);
            $consents->grant($c['revoked'], ConsentPurpose::Marketing, ConsentSource::CsvImport, null, true);
            $consents->revokePhones(['201000000002'], ConsentPurpose::Marketing, ConsentSource::StopWord);
            $consents->revokePhones(['201000000004'], ConsentPurpose::Marketing, ConsentSource::StopWord);
            $consents->grant($c['regranted'], ConsentPurpose::Marketing, ConsentSource::Manual, null, true);
            $consents->revoke($c['utility_only'], ConsentPurpose::Marketing, ConsentSource::Manual, null);
            $consents->grant($c['utility_only'], ConsentPurpose::Utility, ConsentSource::Manual, null, true);
            $consents->revoke($c['utility_revoked'], ConsentPurpose::Utility, ConsentSource::Manual, null);
        });
        $other = ownerWithWorkspace('Other');
        $foreign = consentContact($other['workspace'], '201000000009');
        inWs($other['workspace'], fn () => $consents->grant($foreign, ConsentPurpose::Marketing, ConsentSource::Manual, null, true));

        $audience = fn (ConsentPurpose $p): array => inWs($this->ws, fn (): array => collect(iterator_to_array($consents->audience($p, 2), false))->flatten(1)->pluck('contact_id')->sort()->values()->all());

        $marketing = $audience(ConsentPurpose::Marketing);
        $utility = $audience(ConsentPurpose::Utility);
        expect($marketing)->toBe(collect([$c['granted'], $c['regranted']])->sort()->values()->all())
            ->and($utility)->toBe(collect([$c['granted'], $c['none'], $c['regranted'], $c['utility_only']])->sort()->values()->all())
            ->and(inWs($this->ws, fn () => $consents->audienceCount(ConsentPurpose::Marketing)))->toBe(2)
            ->and(inWs($this->ws, fn () => $consents->audienceCount(ConsentPurpose::Utility)))->toBe(4);

        foreach ($c as $id) {
            foreach (ConsentPurpose::cases() as $p) {
                expect(inWs($this->ws, fn () => $consents->mayReceive($id, $p)))->toBe(in_array($id, $p === ConsentPurpose::Marketing ? $marketing : $utility, true));
            }
        }
    });

    it('streams 100,000 contacts in flat memory, one query per chunk', function (): void {
        inWs($this->ws, function (): void {
            DB::statement('insert into contacts_contacts (id, workspace_id, phone, created_at, updated_at)
                select uuidv7(), ?::uuid, (201100000000 + g)::text, now(), now() from generate_series(1, 100000) g', [$this->ws]);
            DB::statement("insert into contacts_consents (id, workspace_id, contact_id, channel, purpose, status, source, attested, created_at)
                select uuidv7(), workspace_id, id, 'whatsapp', 'marketing', 'granted', 'csv_import', true, now() from contacts_contacts");
            DB::statement("insert into contacts_consents (id, workspace_id, contact_id, channel, purpose, status, source, attested, created_at)
                select uuidv7(), workspace_id, id, 'whatsapp', 'marketing', 'revoked', 'stop_word', false, now() from contacts_contacts where phone::bigint % 10 = 0");
        });
        $consents = app(ContactConsents::class);

        $queries = 0;
        DB::listen(function () use (&$queries): void {
            $queries++;
        });

        foreach ([[ConsentPurpose::Marketing, 90], [ConsentPurpose::Utility, 100]] as [$purpose, $pages]) {
            $count = 0;
            $chunks = 0;
            $baseline = null;
            $peak = 0;
            $used = inWs($this->ws, function () use ($consents, $purpose, &$count, &$chunks, &$baseline, &$peak, &$queries): int {
                $queries = 0;
                foreach ($consents->audience($purpose) as $chunk) {
                    $count += count($chunk);
                    $chunks++;
                    $baseline ??= memory_get_usage();
                    $peak = max($peak, memory_get_usage() - $baseline);
                }

                return $queries;
            });

            expect($count)->toBe(90_000)
                ->and($chunks)->toBe($pages) // marketing: 90 full chunks; utility: 100 pages of contacts, opt-outs dropped
                ->and($used)->toBeLessThanOrEqual($pages + 1) // one per page, and the empty read that ends it
                ->and($peak)->toBeLessThan(2 * 1024 * 1024)
                ->and(inWs($this->ws, fn () => $consents->audienceCount($purpose)))->toBe(90_000);
        }
    });
});

describe('on a second shard', function (): void {
    beforeEach(function (): void {
        $this->shard2 = useSecondShard();
        config(['shards.placement' => 2]);
        $this->owner2 = ownerWithWorkspace('Shard Two');
        $this->ws2 = $this->owner2['workspace'];
    });

    afterEach(function (): void {
        app(TenantContext::class)->forget();
        if (! secondShardIsConfigured()) {
            DB::connection('shard_2_owner')->statement('truncate workspaces, workspaces_organizations cascade');
        }
        leaveSecondShard();
    });

    it('keeps the ledger, the API, stop words and the audience on the workspace\'s shard', function (): void {
        expect(shardOf($this->ws2)->getName())->toBe('shard_2');
        $number = inWs($this->ws2, fn (): WhatsAppNumber => app(ConnectNumber::class)->handle(Provider::Fake, 'PNID-S2', ['api_key' => 'k']));

        consentImport($this->owner2['headers'], "201012345678\n201012345679\n")->assertOk()->assertJsonPath('data.granted', 2);
        deliver($number, customerWrites(from: '201012345679', text: 'Stop', id: 'wamid.S2-1', pnid: 'PNID-S2'));

        $contact = inWs($this->ws2, fn () => DB::table('contacts_contacts')->where('phone', '201012345679')->value('id'));
        inboxAs($this->owner2['headers'])->getJson("/v1/contacts/{$contact}/consent")->assertOk()
            ->assertJsonPath('data.states.0.status', 'revoked')->assertJsonPath('data.states.0.source', 'stop_word');
        expect(inWs($this->ws2, fn () => $this->shard2->table('contacts_consents')->count()))->toBe(4)
            ->and(DB::connection('owner')->table('contacts_consents')->where('workspace_id', $this->ws2)->count())->toBe(0)
            ->and(inWs($this->ws2, fn () => collect(iterator_to_array(app(ContactConsents::class)->audience(ConsentPurpose::Marketing), false))->flatten(1)->pluck('phone')->all()))
            ->toBe(['201012345678']);

        // the first shard's owner can't see it either
        inboxAs($this->owner['headers'])->getJson("/v1/contacts/{$contact}/consent")->assertNotFound();
    });
});
