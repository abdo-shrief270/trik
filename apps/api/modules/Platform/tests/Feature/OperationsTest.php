<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;
use Modules\Platform\Domain\PlatformRole;

require_once __DIR__.'/../PlatformHelpers.php';

beforeEach(function (): void {
    $this->dir = storage_path('framework/testing/ops-'.uniqid());
    File::ensureDirectoryExists($this->dir);
    config(['trik.ops.status_dir' => $this->dir, 'trik.ops.release' => 'v1.4.0']);
    $this->engineer = paSignIn(paUser(PlatformRole::Engineer));
});

afterEach(fn () => File::deleteDirectory($this->dir));

/** What backup.sh and deploy.sh write (see infra/production). */
function writeStatus(string $dir, string $name, array $data): void
{
    file_put_contents("{$dir}/{$name}.json", json_encode($data));
}

describe('backups and releases (#426)', function (): void {
    it('shows backups, the last drill and the deploy history from the server\'s status files', function (): void {
        $now = now()->getTimestamp();
        writeStatus($this->dir, 'backups', [
            'checked_at' => $now - 60, 'ok' => true, 'problems' => [], 'wal_archive_lag_seconds' => 4, 'wal_archive_failing' => false,
            'repos' => [
                ['repo' => 1, 'kind' => 'local', 'backups' => 8, 'ok' => true, 'last_full' => ['at' => $now - 86400 * 3, 'seconds' => 60, 'size_bytes' => 52000000, 'stored_bytes' => 9000000],
                    'last_diff' => ['at' => $now - 3600, 'seconds' => 5, 'size_bytes' => 52100000, 'stored_bytes' => 400000]],
                ['repo' => 2, 'kind' => 'offsite', 'backups' => 3, 'last_full' => null, 'last_diff' => null, 'bucket' => 'trik-secret-bucket', 'key' => 'AKIA-should-not-pass'],
            ],
            'cipher_pass' => 'never-shown',
        ]);
        writeStatus($this->dir, 'drill', ['at' => $now - 86400 * 2, 'repo' => 1, 'seconds' => 41, 'ok' => true]);
        writeStatus($this->dir, 'release', ['live' => 'v1.4.0', 'previous' => 'v1.3.0', 'history' => [
            ['tag' => 'v1.4.0', 'from' => 'v1.3.0', 'outcome' => 'live', 'at' => $now - 600, 'seconds' => 74,
                'migrations' => ['2026_11_30_000100_create_platform_workspace_deletions', '<script>alert(1)</script>']],
            ['tag' => 'v1.3.1', 'from' => 'v1.3.0', 'outcome' => 'migration_failed', 'at' => $now - 7200, 'seconds' => 12, 'migrations' => []],
        ]]);

        $res = paAs($this->engineer)->getJson('/v1/admin/operations')->assertOk();
        $d = $res->json('data');
        expect($d['backups'])->toMatchArray(['ok' => true, 'stale' => false, 'wal_archive_lag_seconds' => 4])
            ->and($d['backups']['repos'][0]['ok'])->toBeTrue()
            ->and($d['backups']['repos'][0]['last_diff']['stored_bytes'])->toBe(400000)
            ->and($d['backups']['repos'][1])->toBe(['repo' => 2, 'kind' => 'offsite', 'backups' => 3, 'ok' => null, 'last_full' => null, 'last_diff' => null]);
        expect($d['drill'])->toMatchArray(['ok' => true, 'seconds' => 41, 'due' => false]);
        expect($d['release'])->toMatchArray(['running' => 'v1.4.0', 'live' => 'v1.4.0', 'previous' => 'v1.3.0'])
            ->and($d['release']['history'][0]['migrations'])->toBe(['2026_11_30_000100_create_platform_workspace_deletions'])
            ->and($d['release']['history'][1]['outcome'])->toBe('migration_failed');
        expect($res->getContent())->not->toContain('trik-secret-bucket')->not->toContain('AKIA')->not->toContain('never-shown')->not->toContain('script');
    });

    it('says when the checks stopped, a drill is due, or nothing was written yet', function (): void {
        paAs($this->engineer)->getJson('/v1/admin/operations')->assertOk()
            ->assertJsonPath('data.backups', null)->assertJsonPath('data.drill', null)
            ->assertJsonPath('data.release.live', null)->assertJsonPath('data.release.history', []);

        writeStatus($this->dir, 'backups', ['checked_at' => now()->subMinutes(20)->getTimestamp(), 'ok' => false, 'problems' => ['WAL archiving is 400s behind'], 'repos' => []]);
        writeStatus($this->dir, 'drill', ['at' => now()->subDays(40)->getTimestamp(), 'repo' => 1, 'seconds' => 50, 'ok' => false]);
        file_put_contents("{$this->dir}/release.json", '{not json');
        paAs($this->engineer)->getJson('/v1/admin/operations')->assertOk()
            ->assertJsonPath('data.backups.stale', true)->assertJsonPath('data.backups.ok', false)
            ->assertJsonPath('data.backups.problems', ['WAL archiving is 400s behind'])
            ->assertJsonPath('data.drill.due', true)->assertJsonPath('data.drill.ok', false)
            ->assertJsonPath('data.release.history', []);
    });

    it('needs platform.maintenance.manage', function (): void {
        paAs(paSignIn(paUser(PlatformRole::Support)))->getJson('/v1/admin/operations')->assertForbidden();
    });
});

/** backups.json listing these repositories (repo 1 on the server, the others off-site). */
function writeRepos(string $dir, array $repos): void
{
    writeStatus($dir, 'backups', ['checked_at' => now()->getTimestamp(), 'ok' => true, 'problems' => [], 'repos' => array_map(fn (int $n): array => [
        'repo' => $n, 'kind' => $n === 1 ? 'local' : 'offsite', 'backups' => 2, 'last_full' => null, 'last_diff' => null,
    ], $repos)]);
}

describe('per-repository check result', function (): void {
    it('passes ok through as true, false or null (missing or not a boolean)', function (): void {
        writeStatus($this->dir, 'backups', ['checked_at' => now()->getTimestamp(), 'ok' => false, 'problems' => [], 'repos' => [
            ['repo' => 1, 'kind' => 'local', 'backups' => 1, 'ok' => true],
            ['repo' => 2, 'kind' => 'offsite', 'backups' => 0, 'ok' => false],
            ['repo' => 3, 'kind' => 'offsite', 'backups' => 0],
            ['repo' => 4, 'kind' => 'offsite', 'backups' => 0, 'ok' => 'yes'],
        ]]);

        $res = paAs($this->engineer)->getJson('/v1/admin/operations')->assertOk();

        expect(array_column($res->json('data.backups.repos'), 'ok'))->toBe([true, false, null, null]);
    });
});

describe('restore drills per repository (#352)', function (): void {
    beforeEach(fn () => $this->freezeTime());

    it('reads the per-repository shape: the last drill of each, newest wins', function (): void {
        writeRepos($this->dir, [1, 2]);
        writeStatus($this->dir, 'drill', ['drills' => [
            ['repo' => 1, 'at' => now()->subDays(50)->utc()->format('Y-m-d\TH:i:s\Z'), 'seconds' => 99, 'ok' => false],
            ['repo' => 1, 'at' => now()->subDays(3)->utc()->format('Y-m-d\TH:i:s\Z'), 'seconds' => 12.34, 'ok' => true],
            ['repo' => 2, 'at' => now()->subDays(10)->toIso8601String(), 'seconds' => 301.06, 'ok' => false, 'bucket' => 'trik-secret-bucket'],
        ]]);

        $res = paAs($this->engineer)->getJson('/v1/admin/operations')->assertOk();
        expect($res->json('data.drills'))->toBe([
            ['repo' => 1, 'kind' => 'local', 'at' => now()->subDays(3)->utc()->toIso8601String(), 'seconds' => 12.3, 'ok' => true, 'due' => false],
            ['repo' => 2, 'kind' => 'offsite', 'at' => now()->subDays(10)->utc()->toIso8601String(), 'seconds' => 301.1, 'ok' => false, 'due' => false],
        ]);
        // the flat field older HQ builds read: the most recent drill of any repository
        expect($res->json('data.drill'))->toBe(['at' => now()->subDays(3)->utc()->toIso8601String(), 'repo' => 1, 'seconds' => 12, 'ok' => true, 'due' => false]);
        expect($res->getContent())->not->toContain('trik-secret-bucket');
    });

    it('still reads the older flat drill.json (the script and the API are not deployed at the same instant)', function (): void {
        writeRepos($this->dir, [1, 2]);
        writeStatus($this->dir, 'drill', ['at' => now()->subDays(2)->getTimestamp(), 'repo' => 1, 'seconds' => 41, 'ok' => true]);

        paAs($this->engineer)->getJson('/v1/admin/operations')->assertOk()
            ->assertJsonPath('data.drills.0', ['repo' => 1, 'kind' => 'local', 'at' => now()->subDays(2)->utc()->toIso8601String(), 'seconds' => 41, 'ok' => true, 'due' => false])
            ->assertJsonPath('data.drills.1', ['repo' => 2, 'kind' => 'offsite', 'at' => null, 'seconds' => null, 'ok' => null, 'due' => true])
            ->assertJsonPath('data.drill.repo', 1);
    });

    it('shows the off-site repository as due until it is drilled, and no row for it when it is not configured', function (): void {
        writeRepos($this->dir, [1]);
        writeStatus($this->dir, 'drill', ['drills' => [
            ['repo' => 1, 'at' => now()->subDay()->toIso8601String(), 'seconds' => 20, 'ok' => true],
            ['repo' => 2, 'at' => now()->subDay()->toIso8601String(), 'seconds' => 30, 'ok' => true],   // since removed
        ]]);
        expect(paAs($this->engineer)->getJson('/v1/admin/operations')->assertOk()->json('data.drills'))
            ->toHaveCount(1)->and(fn ($d) => $d->{0}->repo->toBe(1));

        writeRepos($this->dir, [1, 2]);
        writeStatus($this->dir, 'drill', ['drills' => [['repo' => 1, 'at' => now()->subDay()->toIso8601String(), 'seconds' => 20, 'ok' => true]]]);
        paAs($this->engineer)->getJson('/v1/admin/operations')->assertOk()
            ->assertJsonPath('data.drills.0.due', false)
            ->assertJsonPath('data.drills.1', ['repo' => 2, 'kind' => 'offsite', 'at' => null, 'seconds' => null, 'ok' => null, 'due' => true]);
    });

    it('is due after a month plus grace, configurable', function (): void {
        writeRepos($this->dir, [1, 2]);
        writeStatus($this->dir, 'drill', ['drills' => [
            ['repo' => 1, 'at' => now()->subDays(34)->toIso8601String(), 'seconds' => 20, 'ok' => true],
            ['repo' => 2, 'at' => now()->subDays(36)->toIso8601String(), 'seconds' => 20, 'ok' => true],
        ]]);
        paAs($this->engineer)->getJson('/v1/admin/operations')->assertOk()
            ->assertJsonPath('data.drills.0.due', false)->assertJsonPath('data.drills.1.due', true);

        config(['trik.ops.drill_every_days' => 7, 'trik.ops.drill_grace_days' => 0]);
        paAs($this->engineer)->getJson('/v1/admin/operations')->assertOk()
            ->assertJsonPath('data.drills.0.due', true)->assertJsonPath('data.drills.1.due', true);

        config(['trik.ops.drill_every_days' => 30, 'trik.ops.drill_grace_days' => 10]);
        paAs($this->engineer)->getJson('/v1/admin/operations')->assertOk()
            ->assertJsonPath('data.drills.0.due', false)->assertJsonPath('data.drills.1.due', false);
    });

    it('lists the drilled repositories before the first backup check', function (): void {
        writeStatus($this->dir, 'drill', ['drills' => [
            ['repo' => 2, 'at' => now()->subDay()->toIso8601String(), 'seconds' => 30, 'ok' => true],
            ['repo' => 1, 'at' => now()->subDay()->toIso8601String(), 'seconds' => 20, 'ok' => true],
        ]]);
        expect(paAs($this->engineer)->getJson('/v1/admin/operations')->assertOk()->json('data.drills'))
            ->sequence(fn ($d) => $d->toMatchArray(['repo' => 1, 'kind' => 'local']), fn ($d) => $d->toMatchArray(['repo' => 2, 'kind' => 'offsite']));
    });

    it('shows an empty state, never an error, for a missing, malformed or garbled drill.json', function (array|string|null $file): void {
        if ($file === null) {
            paAs($this->engineer)->getJson('/v1/admin/operations')->assertOk()
                ->assertJsonPath('data.drills', [])->assertJsonPath('data.drill', null);
            writeRepos($this->dir, [1, 2]);
        } else {
            writeRepos($this->dir, [1, 2]);
            is_string($file) ? file_put_contents("{$this->dir}/drill.json", $file) : writeStatus($this->dir, 'drill', $file);
        }

        paAs($this->engineer)->getJson('/v1/admin/operations')->assertOk()
            ->assertJsonPath('data.drill', null)
            ->assertJsonPath('data.drills', [
                ['repo' => 1, 'kind' => 'local', 'at' => null, 'seconds' => null, 'ok' => null, 'due' => true],
                ['repo' => 2, 'kind' => 'offsite', 'at' => null, 'seconds' => null, 'ok' => null, 'due' => true],
            ]);
    })->with([
        'missing' => [null],
        'not JSON' => ['{"drills": [{"repo": 1,'],
        'a JSON string' => ['"drill"'],
        'empty object' => [[]],
        'drills not a list' => [['drills' => 'yesterday']],
        'garbled entries' => [['drills' => [
            'nope', ['repo' => '1', 'at' => '2026-12-01T00:00:00Z', 'ok' => true], ['repo' => 0, 'at' => '2026-12-01T00:00:00Z'],
            ['repo' => 1, 'at' => 'last tuesday', 'ok' => true], ['repo' => 1, 'at' => '2026-13-45T99:00:00Z', 'ok' => true],
            ['repo' => 2, 'at' => -5, 'ok' => true], ['repo' => 2, 'ok' => true], ['repo' => 999, 'at' => '2026-12-01T00:00:00Z', 'ok' => true],
        ]]],
        'too big' => [str_repeat(' ', 300 * 1024).'{}'],
        'too deep' => ['{"drills":'.str_repeat('[', 5000).str_repeat(']', 5000).'}'],
        // Carbon can't create a time past the year 9999, nor parse back the five-digit year it writes
        'times past the year 9999' => [['drills' => [
            ['repo' => 1, 'at' => PHP_INT_MAX, 'ok' => true], ['repo' => 1, 'at' => 253402300800, 'ok' => true],
            ['repo' => 2, 'at' => '9999-12-31T23:59:59-12:00', 'ok' => true],
        ]]],
        'flat, a time past the year 9999' => [['at' => PHP_INT_MAX, 'repo' => 1, 'seconds' => 9, 'ok' => true]],
    ]);

    it('reads a time past the year 9999 in backups.json as unknown, not an error', function (): void {
        writeStatus($this->dir, 'backups', ['checked_at' => PHP_INT_MAX, 'ok' => true, 'repos' => [
            ['repo' => 1, 'kind' => 'local', 'backups' => 1, 'last_full' => ['at' => 253402300800, 'seconds' => 1]],
        ]]);
        paAs($this->engineer)->getJson('/v1/admin/operations')->assertOk()
            ->assertJsonPath('data.backups.checked_at', null)->assertJsonPath('data.backups.stale', true)
            ->assertJsonPath('data.backups.repos.0.last_full.at', null);
    });

    it('keeps a garbled duration unknown and a non-true ok failed', function (): void {
        writeRepos($this->dir, [1, 2]);
        writeStatus($this->dir, 'drill', ['drills' => [
            ['repo' => 1, 'at' => now()->subDay()->toIso8601String(), 'seconds' => -3, 'ok' => 'yes'],
            ['repo' => 2, 'at' => now()->subDay()->toIso8601String(), 'seconds' => '12', 'ok' => 1],
        ]]);
        paAs($this->engineer)->getJson('/v1/admin/operations')->assertOk()
            ->assertJsonPath('data.drills.0.seconds', null)->assertJsonPath('data.drills.0.ok', false)
            ->assertJsonPath('data.drills.1.seconds', null)->assertJsonPath('data.drills.1.ok', false);
    });

    it('is not shown to staff without platform.maintenance.manage', function (): void {
        writeRepos($this->dir, [1, 2]);
        writeStatus($this->dir, 'drill', ['drills' => [['repo' => 1, 'at' => now()->toIso8601String(), 'seconds' => 1, 'ok' => true]]]);
        $res = paAs(paSignIn(paUser(PlatformRole::Support)))->getJson('/v1/admin/operations')->assertForbidden();
        expect($res->getContent())->not->toContain('drills');
    });
});
