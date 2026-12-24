<?php

declare(strict_types=1);

use App\Support\Encryption\EncryptedColumns;
use App\Support\Sharding\Shards;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;

/*
 * `trik:keys:reencrypt` (#362) works on the owner connections, outside the test's transaction: its fixtures are
 * committed through them and removed afterwards. Key A is the suite's APP_KEY, B the new one; afterwards everything
 * is turned back to A (rows other tests left behind included), which runs the command the other way round too.
 */

/** @return array<string, array<string, string|null>> table => [column => plaintext], the fixtures' values */
function rkPlain(): array
{
    return [
        'users' => ['two_factor_secret' => 'JBSWY3DPEHPK3PXP', 'two_factor_recovery_codes' => json_encode(['hash-1', 'hash-2'])],
        'platform_lab_environments' => ['secrets' => json_encode(['number_id' => 'n', 'number_secret' => 's'])],
        'whatsapp_numbers' => ['credentials' => json_encode(['api_key' => 'k', 'webhook_secret' => 'w'])],
        'commerce_stores' => ['access_token' => 'shpat_123', 'refresh_token' => 'shprt_123', 'webhook_secret' => null],
        'compliance_requests' => ['subject' => json_encode(['email' => 'mona@example.com']), 'export' => null, 'verification' => null],
    ];
}

/** Commits a workspace (and its organization) on the database. */
function rkWorkspace(Connection $db, string $ws, string $org): void
{
    $db->table('workspaces_organizations')->insert(['id' => $org, 'name' => 'Keys', 'created_at' => now(), 'updated_at' => now()]);
    $db->table('workspaces')->insert(['id' => $ws, 'organization_id' => $org, 'name' => 'Keys', 'slug' => 'keys-'.$ws, 'created_at' => now(), 'updated_at' => now()]);
}

/**
 * Commits one row of each shard table, encrypted by $with.
 *
 * @return array<string, string> table => id
 */
function rkShardRows(Connection $db, string $ws, Encrypter $with): array
{
    $enc = fn (?string $v): ?string => $v === null ? null : $with->encrypt($v, false);
    $p = rkPlain();
    $ids = ['whatsapp_numbers' => (string) Str::uuid7(), 'commerce_stores' => (string) Str::uuid7(), 'compliance_requests' => (string) Str::uuid7()];
    $db->table('whatsapp_numbers')->insert(['id' => $ids['whatsapp_numbers'], 'workspace_id' => $ws, 'provider' => 'fake', 'external_id' => 'PN-'.$ids['whatsapp_numbers'], 'credentials' => $enc($p['whatsapp_numbers']['credentials']), 'created_at' => now(), 'updated_at' => now()]);
    $db->table('commerce_stores')->insert(['id' => $ids['commerce_stores'], 'workspace_id' => $ws, 'platform' => 'shopify', 'shop_domain' => 'k-'.$ids['commerce_stores'].'.myshopify.com', 'access_token' => $enc($p['commerce_stores']['access_token']), 'refresh_token' => $enc($p['commerce_stores']['refresh_token']), 'created_at' => now(), 'updated_at' => now()]);
    $db->table('compliance_requests')->insert(['id' => $ids['compliance_requests'], 'workspace_id' => $ws, 'kind' => 'customer-data-request', 'origin' => 'shopify', 'delivery_id' => 'd-'.$ids['compliance_requests'], 'subject' => $enc($p['compliance_requests']['subject'])]);

    return $ids;
}

/**
 * Commits one row of each catalog table, encrypted by $with.
 *
 * @return array<string, string> table => id
 */
function rkCatalogRows(Connection $db, string $ws, Encrypter $with): array
{
    $p = rkPlain();
    $ids = ['users' => (string) Str::uuid7(), 'platform_lab_environments' => (string) Str::uuid7()];
    $db->table('users')->insert(['id' => $ids['users'], 'name' => 'Keys', 'email' => $ids['users'].'@example.com', 'password' => 'x',
        'two_factor_secret' => $with->encrypt($p['users']['two_factor_secret'], false), 'two_factor_recovery_codes' => $with->encrypt($p['users']['two_factor_recovery_codes'], false),
        'created_at' => now(), 'updated_at' => now()]);
    $db->table('platform_lab_environments')->insert(['id' => $ids['platform_lab_environments'], 'workspace_id' => $ws, 'name' => 'Keys', 'secrets' => $with->encrypt($p['platform_lab_environments']['secrets'], false), 'created_at' => now(), 'updated_at' => now()]);

    return $ids;
}

/** @return array<string, string|null> column => raw value */
function rkRaw(Connection $db, string $table, string $id): array
{
    return (array) $db->table($table)->where('id', $id)->first(EncryptedColumns::columns($table));
}

function rkEncrypter(string $key): Encrypter
{
    return new Encrypter(base64_decode(Str::after($key, 'base64:')), (string) config('app.cipher'));
}

/** Every fixture value decrypts with $only alone, to its plaintext. */
function rkReadsWith(Encrypter $only, Connection $db, string $table, string $id): bool
{
    foreach (rkRaw($db, $table, $id) as $column => $raw) {
        $plain = rkPlain()[$table][$column];
        if ($raw === null ? $plain !== null : $only->decrypt($raw, false) !== $plain) {
            return false;
        }
    }

    return true;
}

beforeEach(function (): void {
    $this->a = (string) config('app.key');
    $this->b = newAppKey();
    $this->owner = DB::connection(app(Shards::class)->catalogOwner());
    $this->ws = (string) Str::uuid7();
    $this->org = (string) Str::uuid7();
    rkWorkspace($this->owner, $this->ws, $this->org);
    $this->catalog = rkCatalogRows($this->owner, $this->ws, rkEncrypter($this->a));
    $this->shard = rkShardRows($this->owner, $this->ws, rkEncrypter($this->a));
    $this->cleanup = [];
});

afterEach(function (): void {
    foreach ($this->cleanup as $fn) {
        $fn();
    }
    $this->owner->table('users')->whereIn('id', [$this->catalog['users']])->delete();
    $this->owner->table('workspaces')->where('id', $this->ws)->delete(); // cascades to the fixtures
    $this->owner->table('workspaces_organizations')->where('id', $this->org)->delete();
    // back to A: whatever else is in these tables reads with the suite's key again
    useAppKeys($this->a, [$this->b]);
    Artisan::call('trik:keys:reencrypt');
    if (isset($this->second)) {
        leaveSecondShard();
    }
});

it('re-encrypts every value written with the previous key, on the catalog and the shard; a second run changes nothing', function (): void {
    useAppKeys($this->b, [$this->a]);

    expect(Artisan::call('trik:keys:reencrypt', ['--batch' => 1]))->toBe(0);
    $output = Artisan::output();

    $b = rkEncrypter($this->b);
    foreach ([...$this->catalog, ...$this->shard] as $table => $id) {
        expect(rkReadsWith($b, $this->owner, $table, $id))->toBeTrue("{$table} reads with B alone");
    }
    // no values in the output: only counts and ids
    expect($output)->not->toContain('shpat_123')->not->toContain('JBSWY3DPEHPK3PXP')->not->toContain('eyJpdiI6');

    $before = $this->owner->table('commerce_stores')->where('id', $this->shard['commerce_stores'])->value('access_token');
    expect(Artisan::call('trik:keys:reencrypt'))->toBe(0)
        ->and($this->owner->table('commerce_stores')->where('id', $this->shard['commerce_stores'])->value('access_token'))->toBe($before);
});

it('writes nothing in a dry run', function (): void {
    useAppKeys($this->b, [$this->a]);
    $before = rkRaw($this->owner, 'whatsapp_numbers', $this->shard['whatsapp_numbers']);

    expect(Artisan::call('trik:keys:reencrypt', ['--dry-run' => true]))->toBe(0)
        ->and(Artisan::output())->toContain('Dry run')
        ->and(rkRaw($this->owner, 'whatsapp_numbers', $this->shard['whatsapp_numbers']))->toBe($before)
        ->and(rkReadsWith(rkEncrypter($this->a), $this->owner, 'whatsapp_numbers', $this->shard['whatsapp_numbers']))->toBeTrue();
});

it('lists a value no key decrypts, leaves it as it is, carries on with the rest and exits non-zero', function (): void {
    $stranger = rkEncrypter(newAppKey())->encrypt('lost', false);
    $this->owner->table('commerce_stores')->where('id', $this->shard['commerce_stores'])->update(['webhook_secret' => $stranger]);
    useAppKeys($this->b, [$this->a]);

    expect(Artisan::call('trik:keys:reencrypt'))->toBe(1);

    expect(Artisan::output())->toContain("commerce_stores.webhook_secret {$this->shard['commerce_stores']}")->not->toContain('lost')
        ->and($this->owner->table('commerce_stores')->where('id', $this->shard['commerce_stores'])->value('webhook_secret'))->toBe($stranger)
        ->and(rkEncrypter($this->b)->decrypt((string) $this->owner->table('commerce_stores')->where('id', $this->shard['commerce_stores'])->value('access_token'), false))->toBe('shpat_123')
        ->and(rkReadsWith(rkEncrypter($this->b), $this->owner, 'users', $this->catalog['users']))->toBeTrue();

    $this->owner->table('commerce_stores')->where('id', $this->shard['commerce_stores'])->update(['webhook_secret' => null]);
});

it('finishes a run that was killed half way when it runs again', function (): void {
    useAppKeys($this->b, [$this->a]);
    $updates = 0;
    $armed = true;
    Event::listen(QueryExecuted::class, function (QueryExecuted $q) use (&$updates, &$armed): void {
        if ($armed && str_starts_with($q->sql, 'update') && ++$updates === 3) {
            throw new RuntimeException('killed'); // one update per column: inside a later batch's transaction, which rolls back
        }
    });

    expect(fn () => Artisan::call('trik:keys:reencrypt', ['--batch' => 1, '--table' => ['users', 'whatsapp_numbers']]))->toThrow(RuntimeException::class, 'killed');
    $armed = false;

    expect(Artisan::call('trik:keys:reencrypt', ['--batch' => 1, '--table' => ['users', 'whatsapp_numbers']]))->toBe(0)
        ->and(rkReadsWith(rkEncrypter($this->b), $this->owner, 'users', $this->catalog['users']))->toBeTrue()
        ->and(rkReadsWith(rkEncrypter($this->b), $this->owner, 'whatsapp_numbers', $this->shard['whatsapp_numbers']))->toBeTrue()
        ->and(rkReadsWith(rkEncrypter($this->a), $this->owner, 'commerce_stores', $this->shard['commerce_stores']))->toBeTrue(); // not asked for
});

it('still re-encrypts a column when the app writes another column of the same row meanwhile', function (): void {
    // e.g. a seller regenerates their recovery codes while the command runs: the update only sets that column, so
    // two_factor_secret keeps the old key's ciphertext and must still be rewritten (it is lost once A is removed)
    useAppKeys($this->b, [$this->a]);
    $codes = rkEncrypter($this->b)->encrypt((string) json_encode(['new-1', 'new-2']), false);
    $armed = true;
    Event::listen(QueryExecuted::class, function (QueryExecuted $q) use (&$armed, $codes): void {
        if ($armed && str_starts_with($q->sql, 'select') && str_contains($q->sql, 'from "users"')) {
            $armed = false; // between the command's read and its write
            $this->owner->table('users')->where('id', $this->catalog['users'])->update(['two_factor_recovery_codes' => $codes]);
        }
    });

    expect(Artisan::call('trik:keys:reencrypt', ['--table' => ['users']]))->toBe(0);

    $raw = rkRaw($this->owner, 'users', $this->catalog['users']);
    expect($raw['two_factor_recovery_codes'])->toBe($codes) // the app's write is kept
        ->and(rkEncrypter($this->b)->decrypt((string) $raw['two_factor_secret'], false))->toBe('JBSWY3DPEHPK3PXP');
});

it('re-encrypts a second shard, and --shard picks the databases', function (): void {
    useSecondShard();
    $this->second = true;
    $shard2 = DB::connection(app(Shards::class)->owner(2));
    $ws2 = (string) Str::uuid7();
    $org2 = (string) Str::uuid7();
    rkWorkspace($shard2, $ws2, $org2);
    $rows2 = rkShardRows($shard2, $ws2, rkEncrypter($this->a));
    $this->cleanup[] = function () use ($shard2, $ws2, $org2): void {
        $shard2->table('workspaces')->where('id', $ws2)->delete();
        $shard2->table('workspaces_organizations')->where('id', $org2)->delete();
    };
    useAppKeys($this->b, [$this->a]);
    $b = rkEncrypter($this->b);

    expect(Artisan::call('trik:keys:reencrypt', ['--shard' => ['2']]))->toBe(0);
    foreach ($rows2 as $table => $id) {
        expect(rkReadsWith($b, $shard2, $table, $id))->toBeTrue("shard 2 {$table}");
    }
    expect(rkReadsWith(rkEncrypter($this->a), $this->owner, 'whatsapp_numbers', $this->shard['whatsapp_numbers']))->toBeTrue() // shard 1 untouched
        ->and(rkReadsWith(rkEncrypter($this->a), $this->owner, 'users', $this->catalog['users']))->toBeTrue(); // so is the catalog

    expect(Artisan::call('trik:keys:reencrypt', ['--shard' => ['catalog', '1']]))->toBe(0)
        ->and(rkReadsWith($b, $this->owner, 'users', $this->catalog['users']))->toBeTrue()
        ->and(rkReadsWith($b, $this->owner, 'whatsapp_numbers', $this->shard['whatsapp_numbers']))->toBeTrue();
});

it('refuses unknown tables, shards and batch sizes', function (): void {
    expect(Artisan::call('trik:keys:reencrypt', ['--table' => ['orders_orders']]))->toBe(2)
        ->and(Artisan::call('trik:keys:reencrypt', ['--shard' => ['9']]))->toBe(2)
        ->and(Artisan::call('trik:keys:reencrypt', ['--batch' => '0']))->toBe(2);
});
