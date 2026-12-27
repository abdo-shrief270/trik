<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Fixtures\RealProcesses;

/*
 * A customer says stop while something else writes to their consent: two processes, each with its own connection to PostgreSQL. The first one
 * writes and holds its transaction open until the other one waits for it, so the order is the same in every run.
 */
beforeEach(function (): void {
    $this->real = new RealProcesses;
});

afterEach(function (): void {
    while ($this->real->db()->transactionLevel() > 0) {
        $this->real->db()->rollBack();
    }
    $this->real->end();
});

/** What each side does, inside the workspace and one transaction. `$phones`: the numbers, `$id`: the first one's contact. */
const RACERS = [
    'stop' => <<<'PHP'
        app(Modules\Contacts\Application\RevokeConsentOnStopWords::class)->handle(new Modules\WhatsApp\Application\Events\MessagesLogged($ws, array_map(
            fn (string $phone) => new Modules\WhatsApp\Application\Events\LoggedMessage((string) Illuminate\Support\Str::uuid7(), (string) Illuminate\Support\Str::uuid7(), Modules\WhatsApp\Domain\Direction::Inbound, $phone, 'text', now(), 'stop'), $phones)));
        $said = 'stopped';
        PHP,
    'import' => <<<'PHP'
        $r = $consents->grantPhones($phones, $purpose, Modules\Contacts\Domain\ConsentSource::CsvImport, null, true);
        $said = "granted {$r->granted}, opted out {$r->optedOut}";
        PHP,
    'grant by hand' => <<<'PHP'
        $said = $consents->grant($id, $purpose, Modules\Contacts\Domain\ConsentSource::Manual, null, true) ? 'granted' : 'nothing';
        PHP,
    'csv' => <<<'PHP'
        [, $r] = app(Modules\Contacts\Application\ContactImports::class)->run("phone\n".implode("\n", $phones)."\n", false, ['overwrite' => false, 'marketing_consent' => true], null);
        $said = "granted {$r['consent']['granted']}, opted out {$r['consent']['opted_out']}";
        PHP,
    'revocation by hand' => <<<'PHP'
        $said = $consents->revoke($id, $purpose, Modules\Contacts\Domain\ConsentSource::Manual, null) ? 'revoked' : 'nothing';
        PHP,
    'merge' => <<<'PHP'
        app(Modules\Contacts\Application\ContactMerges::class)->merge(DB::table('contacts_contacts')->where('phone', $phones[1])->value('id'), $id, null);
        $said = 'merged';
        PHP,
    'chat' => <<<'PHP'
        app(Modules\Contacts\Application\ContactDirectory::class)->resolve(array_fill_keys($phones, null));
        $said = 'chat';
        PHP,
];

/**
 * One side, in a process of its own. With $holds it says `written` and commits once the other side waits.
 *
 * @param  list<string>  $phones
 * @return resource its output
 */
function consentRacer(string $what, array $phones, string $purpose = 'marketing', bool $holds = false): mixed
{
    $code = <<<'PHP'
        use Illuminate\Support\Facades\DB;
        [, $ws, $phones, $purpose, $holds] = $argv;
        $phones = explode(',', $phones);
        $purpose = Modules\Contacts\Domain\ConsentPurpose::from($purpose);
        try {
            app(App\Support\Tenancy\TenantContext::class)->run($ws, function () use ($ws, $phones, $purpose, $holds): void {
                DB::statement("set application_name = 'consent-{$ws}'");
                $consents = app(Modules\Contacts\Application\ContactConsents::class);
                echo DB::transaction(function () use ($ws, $phones, $purpose, $holds, $consents): string {
                    $id = DB::table('contacts_contacts')->where('phone', $phones[0])->value('id');
                    /* what */
                    if ($holds === '1') {
                        fwrite(STDOUT, "written\n");
                        for ($until = microtime(true) + 20; microtime(true) < $until; usleep(20_000)) { // the app's role sees no other session's wait
                            if (DB::connection('owner')->scalar("select count(*) from pg_stat_activity where application_name = ? and wait_event_type = 'Lock'", ["consent-{$ws}"]) > 0) {
                                break;
                            }
                        }
                    }

                    return $said;
                });
            });
        } catch (Throwable $e) {
            echo $e->getMessage();
        }
        PHP;

    return test()->real->start(str_replace('/* what */', RACERS[$what], $code), test()->real->ws, implode(',', $phones), $purpose, $holds ? '1' : '0')[1];
}

/** @param array<string, mixed> $values */
function consentRaceContact(string $phone, array $values = []): string
{
    $id = (string) Str::uuid7();
    test()->real->db()->table('contacts_contacts')->insert(['id' => $id, 'workspace_id' => test()->real->ws, 'phone' => $phone, 'created_at' => now(), 'updated_at' => now(), ...$values]);

    return $id;
}

function consentRaceEntry(string $contact, string $status): void
{
    test()->real->db()->table('contacts_consents')->insert(['id' => DB::raw('uuidv7()'), 'workspace_id' => test()->real->ws, 'contact_id' => $contact, 'channel' => 'whatsapp', 'purpose' => 'marketing',
        'status' => $status, 'source' => 'manual', 'attested' => $status === 'granted', 'created_at' => now()]);
}

/** The newest marketing entry of this number's customer. */
function consentRaceState(string $phone): ?string
{
    return test()->real->db()->scalar("select k.status from contacts_contacts c join contacts_consents k on k.contact_id = coalesce(c.merged_into_id, c.id) and k.purpose = 'marketing'"
        .' where c.workspace_id = ? and c.phone = ? order by k.id desc limit 1', [test()->real->ws, $phone]);
}

const RACED = '201012345678';

it('keeps a stop word that an import of the same moment waited for', function (string $import, string $purpose, bool $known): void {
    if ($known) {
        consentRaceContact(RACED);
    }
    $stop = consentRacer('stop', [RACED], holds: true);
    expect(fgets($stop))->toBe("written\n");

    expect(stream_get_contents(consentRacer($import, [RACED], $purpose)))->toBe('granted 0, opted out 1')
        ->and(stream_get_contents($stop))->toBe('stopped')
        ->and(consentRaceState(RACED))->toBe('revoked')
        ->and($this->real->db()->table('contacts_consents')->where('workspace_id', $this->real->ws)->where('status', 'granted')->count())->toBe(0);
})->with([
    'a customer nobody knew' => ['import', 'marketing', false], 'a customer without a consent' => ['import', 'marketing', true],
    'utility messages' => ['import', 'utility', false], 'the contacts import' => ['csv', 'marketing', false], 'the contacts import, a known customer' => ['csv', 'marketing', true],
]);

it('keeps a stop word that comes while an import of the number is being saved', function (): void {
    $import = consentRacer('import', [RACED], holds: true);
    expect(fgets($import))->toBe("written\n");

    expect(stream_get_contents(consentRacer('stop', [RACED])))->toBe('stopped')
        ->and(stream_get_contents($import))->toBe('granted 1, opted out 0')
        ->and(consentRaceState(RACED))->toBe('revoked');
});

it('keeps a stop word of the same moment as a grant by hand, whichever comes first', function (bool $stopFirst, string $before): void {
    consentRaceEntry(consentRaceContact(RACED), $before);
    $first = consentRacer($stopFirst ? 'stop' : 'grant by hand', [RACED], holds: true);
    expect(fgets($first))->toBe("written\n");

    expect(stream_get_contents(consentRacer($stopFirst ? 'grant by hand' : 'stop', [RACED])))->toBe($stopFirst ? 'nothing' : 'stopped')
        ->and(stream_get_contents($first))->toBe($stopFirst ? 'stopped' : 'granted')
        ->and(consentRaceState(RACED))->toBe('revoked');
})->with(['the stop first' => [true, 'granted'], 'the grant first, after an earlier stop' => [false, 'revoked']]);

it('keeps a stop word from a number whose customer was merged into another one', function (): void {
    $customer = consentRaceContact(RACED);
    consentRaceContact('201099999999', ['merged_into_id' => $customer, 'merged_at' => now()]);
    $stop = consentRacer('stop', ['201099999999'], holds: true);
    expect(fgets($stop))->toBe("written\n");

    expect(stream_get_contents(consentRacer('import', [RACED])))->toBe('granted 0, opted out 1')
        ->and(stream_get_contents($stop))->toBe('stopped')
        ->and(consentRaceState(RACED))->toBe('revoked');
});

it('gives a revocation by hand that waited for a merge to the customer they are now', function (): void {
    consentRaceEntry(consentRaceContact(RACED), 'granted');
    consentRaceEntry(consentRaceContact('201099999999'), 'granted');
    $merge = consentRacer('merge', [RACED, '201099999999'], holds: true);
    expect(fgets($merge))->toBe("written\n");

    expect(stream_get_contents(consentRacer('revocation by hand', [RACED])))->toBe('revoked')
        ->and(stream_get_contents($merge))->toBe('merged')
        ->and(consentRaceState(RACED))->toBe('revoked');
});

it('locks the customers of two writers in the same order, whatever the length of their numbers', function (string $one, string $two): void {
    // as text the shortest number is the last one, as a number the first. Somebody holds the one in the middle: each writer takes what comes
    // before it and stops there. From opposite ends, each would now hold the one the other needs next
    $phones = ['2348012345678', '491510000001', '96550000001'];
    foreach ($phones as $phone) {
        consentRaceContact($phone);
    }
    $db = $this->real->db();
    $db->beginTransaction();
    $db->table('contacts_contacts')->where('workspace_id', $this->real->ws)->where('phone', $phones[1])->lockForUpdate()->value('id');
    $said = [consentRacer($one, $phones), consentRacer($two, array_reverse($phones))];
    $waiting = function () use ($db): int {
        $db->select('select pg_stat_clear_snapshot()');

        return (int) $db->scalar("select count(*) from pg_stat_activity where application_name = ? and wait_event_type = 'Lock'", ["consent-{$this->real->ws}"]);
    };
    for ($until = microtime(true) + 20; $waiting() < 2 && microtime(true) < $until; usleep(20_000));
    expect($waiting())->toBe(2);
    $db->commit();

    expect(implode(' ', array_map(stream_get_contents(...), $said)))->not->toContain('SQLSTATE')
        ->and(consentRaceState($phones[0]))->toBe(in_array('stop', [$one, $two], true) ? 'revoked' : 'granted');
})->with([['csv', 'chat'], ['csv', 'stop'], ['import', 'stop'], ['import', 'csv']]);
