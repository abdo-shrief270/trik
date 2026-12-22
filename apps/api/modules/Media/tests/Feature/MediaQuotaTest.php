<?php

declare(strict_types=1);

use App\Support\Http\Problem;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Modules\Media\Application\MediaLibrary;
use Modules\Media\Domain\MediaKind;
use Modules\Workspaces\Domain\WorkspaceRole;

/** A 1×1 PNG (68 bytes). */
function quotaPng(): string
{
    return (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==', true);
}

function quotaUpload(array $headers, string $name = 'a.png', string $bytes = ''): TestResponse
{
    return inboxAs([...$headers, 'Idempotency-Key' => 'q-'.Str::random(8)])
        ->post('/v1/media', ['file' => UploadedFile::fake()->createWithContent($name, $bytes !== '' ? $bytes : quotaPng())], ['Accept' => 'application/json']);
}

/**
 * The media disk, with `$whileWriting` run as the bytes are written: what another upload of the same workspace would do
 * in that moment (after this one's first look at the quota, before its transaction).
 */
function mediaDiskWith(Closure $whileWriting): void
{
    $fake = Storage::fake('media');
    Storage::set('media', new class($fake->getDriver(), $fake->getAdapter(), $fake->getConfig(), $whileWriting) extends FilesystemAdapter
    {
        public function __construct($driver, $adapter, array $config, private readonly Closure $whileWriting)
        {
            parent::__construct($driver, $adapter, $config);
        }

        public function writeStream($path, $resource, array $options = []): bool
        {
            ($this->whileWriting)();

            return (bool) parent::writeStream($path, $resource, $options);
        }
    });
}

beforeEach(function (): void {
    Storage::fake('media');
    $this->owner = ownerWithWorkspace('Quota Store');
    $this->ws = $this->owner['workspace'];
});

it('checks the workspace quota on the locked usage row: an upload that landed meanwhile is counted (no overshoot)', function (): void {
    config(['media.workspace_quota_mb' => 1]);
    $mb = 1024 * 1024;
    inWs($this->ws, fn () => DB::table('media_usage')->insert(['workspace_id' => $this->ws, 'files' => 0, 'bytes' => $mb - 100, 'updated_at' => now()]));
    // another upload commits between this one's first look (room for 68 bytes) and its own transaction
    mediaDiskWith(function () use ($mb): void {
        DB::table('media_usage')->where('workspace_id', $this->ws)->update(['files' => 1, 'bytes' => $mb - 10]);
    });

    quotaUpload($this->owner['headers'])->assertStatus(409)->assertJsonPath('code', 'media-quota-reached')->assertJsonPath('scope', 'workspace');

    // nothing of the refused upload is left: no row, no bytes, the usage as the other upload left it
    expect(inWs($this->ws, fn () => DB::table('media_files')->count()))->toBe(0)
        ->and(Storage::disk('media')->allFiles())->toBe([])
        ->and(inWs($this->ws, fn () => app(MediaLibrary::class)->usage()))->toBe(['files' => 1, 'bytes' => $mb - 10]);
});

it('fills the quota exactly and refuses the next byte, as the API and as an inbound file', function (): void {
    config(['media.workspace_quota_mb' => 1]);
    $size = strlen(quotaPng());
    inWs($this->ws, fn () => DB::table('media_usage')->insert(['workspace_id' => $this->ws, 'files' => 3, 'bytes' => 1024 * 1024 - $size, 'updated_at' => now()]));

    quotaUpload($this->owner['headers'])->assertCreated(); // exactly at the quota
    expect(inWs($this->ws, fn () => app(MediaLibrary::class)->usage()['bytes']))->toBe(1024 * 1024);

    quotaUpload($this->owner['headers'], 'b.png', quotaPng()."\0")->assertStatus(409)->assertJsonPath('code', 'media-quota-reached');
    expect(fn () => inWs($this->ws, fn () => app(MediaLibrary::class)->storeInbound(quotaPng()."\0\0", MediaKind::Image, 'in.png')))
        ->toThrow(Problem::class);
    expect(inWs($this->ws, fn () => app(MediaLibrary::class)->usage()))->toBe(['files' => 4, 'bytes' => 1024 * 1024])
        ->and(Storage::disk('media')->allFiles())->toHaveCount(1);
});

it("counts each workspace on its own: another workspace's full quota never refuses this one", function (): void {
    config(['media.workspace_quota_mb' => 1]);
    $other = ownerWithWorkspace('Full Store');
    inWs($other['workspace'], fn () => DB::table('media_usage')->insert(['workspace_id' => $other['workspace'], 'files' => 9, 'bytes' => 1024 * 1024, 'updated_at' => now()]));

    quotaUpload($other['headers'])->assertStatus(409);
    quotaUpload($this->owner['headers'])->assertCreated();
    expect(inWs($this->ws, fn () => app(MediaLibrary::class)->usage()))->toBe(['files' => 1, 'bytes' => strlen(quotaPng())])
        ->and(inWs($other['workspace'], fn () => app(MediaLibrary::class)->usage()))->toBe(['files' => 9, 'bytes' => 1024 * 1024]);
});

it('checks the quota on the second shard too', function (): void {
    useSecondShard();
    config(['media.workspace_quota_mb' => 1]);
    $owner = ownerWithWorkspace('Shard Two Quota');
    inWs($owner['workspace'], fn () => DB::table('media_usage')->insert(['workspace_id' => $owner['workspace'], 'files' => 1, 'bytes' => 1024 * 1024 - 10, 'updated_at' => now()]));
    quotaUpload($owner['headers'])->assertStatus(409)->assertJsonPath('code', 'media-quota-reached');
    expect(inWs($owner['workspace'], fn () => app(MediaLibrary::class)->usage()['bytes']))->toBe(1024 * 1024 - 10);
});

it("limits what one member holds in unsent uploads; others, sent files and deposit proofs aren't counted", function (): void {
    config(['media.member_quota_mb' => 1]);
    $first = quotaUpload($this->owner['headers'])->assertCreated()->json('data.id');
    // as if that upload were nearly a megabyte
    inWs($this->ws, fn () => DB::table('media_files')->where('id', $first)->update(['size' => 1024 * 1024 - 10]));

    quotaUpload($this->owner['headers'], 'b.png', quotaPng().'b')->assertStatus(409)
        ->assertJsonPath('code', 'media-quota-reached')->assertJsonPath('scope', 'member')->assertJsonPath('held_bytes', 1024 * 1024 - 10);
    // a deposit proof by the same person is not an unsent upload
    expect(inWs($this->ws, fn () => app(MediaLibrary::class)->storeUpload(UploadedFile::fake()->createWithContent('p.png', quotaPng().'p'), MediaLibrary::PURPOSE_DEPOSIT_PROOF,
        $this->owner['user']->id, MediaKind::Image, ['image/png'], 5 * 1024 * 1024))->purpose)->toBe(MediaLibrary::PURPOSE_DEPOSIT_PROOF);

    // another member of the workspace has their own allowance
    $agent = teammate($this->ws, WorkspaceRole::Agent);
    quotaUpload($agent['headers'], 'c.png', quotaPng().'c')->assertCreated();

    // once sent, the file no longer counts against its uploader
    inWs($this->ws, fn () => DB::table('media_files')->where('id', $first)->update(['attached_at' => now(), 'message_id' => (string) Str::uuid7()]));
    quotaUpload($this->owner['headers'], 'b.png', quotaPng().'b')->assertCreated();
});

it('has a member quota by default', function (): void {
    expect(config('media.member_quota_mb'))->toBe(1024);
});
