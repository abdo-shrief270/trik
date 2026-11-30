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
                ['repo' => 1, 'kind' => 'local', 'backups' => 8, 'last_full' => ['at' => $now - 86400 * 3, 'seconds' => 60, 'size_bytes' => 52000000, 'stored_bytes' => 9000000],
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
            ->and($d['backups']['repos'][0]['last_diff']['stored_bytes'])->toBe(400000)
            ->and($d['backups']['repos'][1])->toBe(['repo' => 2, 'kind' => 'offsite', 'backups' => 3, 'last_full' => null, 'last_diff' => null]);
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
