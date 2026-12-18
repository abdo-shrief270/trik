<?php

declare(strict_types=1);

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Testing\TestResponse;
use Modules\Media\Application\Exceptions\ScannerUnavailable;
use Modules\Media\Application\Jobs\PruneMedia;
use Modules\Media\Application\Jobs\ScanMedia;
use Modules\Media\Application\MediaLibrary;
use Modules\Media\Infrastructure\Console\PruneCommand;
use Modules\Media\Infrastructure\Scanners\FakeScanner;
use Modules\Workspaces\Domain\WorkspaceRole;

/** A 1×1 PNG. */
function pngBytes(): string
{
    return (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==', true);
}

/** The start of a browser voice recording (MediaRecorder WebM). */
function webmBytes(): string
{
    return "\x1A\x45\xDF\xA3\x9F\x42\x86\x81\x01\x42\xF7\x81\x01\x42\xF2\x81\x04\x42\xF3\x81\x08\x42\x82\x84webm\x42\x87\x81\x04\x42\x85\x81\x02".str_repeat("\0", 64);
}

function mediaUpload(array $headers, UploadedFile $file, ?string $kind = null, ?string $key = null): TestResponse
{
    return inboxAs([...$headers, 'Idempotency-Key' => $key ?? 'up-'.Str::random(8)])
        ->post('/v1/media', array_filter(['file' => $file, 'kind' => $kind]), ['Accept' => 'application/json']);
}

beforeEach(function (): void {
    Storage::fake('media');
    $this->owner = ownerWithWorkspace('Media Store');
    $this->ws = $this->owner['workspace'];
});

it('stores an upload privately, typed by its bytes, scans it and serves it through a short-lived signed link', function (): void {
    $res = mediaUpload($this->owner['headers'], UploadedFile::fake()->createWithContent('../../etc/لقطة‮gpj.exe', pngBytes()))->assertCreated();
    $id = $res->json('data.id');
    expect($res->json('data'))->toMatchArray(['kind' => 'image', 'mime_type' => 'image/png', 'source' => 'upload', 'sent_as' => 'image'])
        ->and($res->json('data.filename'))->toEndWith('.png')->not->toContain('/')->not->toContain("\u{202E}");

    $file = inboxAs($this->owner['headers'])->getJson("/v1/media/{$id}")->assertOk()->json('data');
    expect($file['status'])->toBe('clean'); // the scan ran on the (sync) queue after the commit

    $path = inWs($this->ws, fn () => app(MediaLibrary::class)->location($id))['path'];
    expect($path)->toStartWith($this->ws.'/')->and(Storage::disk('media')->exists($path))->toBeTrue();

    $url = inboxAs($this->owner['headers'])->getJson("/v1/media/{$id}/url")->assertOk()->json('data.url');
    $content = $this->flushHeaders()->get(parse_url($url, PHP_URL_PATH).'?'.parse_url($url, PHP_URL_QUERY));
    $content->assertOk()->assertHeader('Content-Type', 'image/png')->assertHeader('X-Content-Type-Options', 'nosniff');
    expect($content->streamedContent())->toBe(pngBytes())
        ->and(inWs($this->ws, fn () => app(MediaLibrary::class)->usage()))->toMatchArray(['files' => 1, 'bytes' => strlen(pngBytes())]);
});

it('refuses a tampered or expired signature, and another workspace in the link', function (): void {
    $id = mediaUpload($this->owner['headers'], UploadedFile::fake()->createWithContent('a.png', pngBytes()))->json('data.id');
    $url = inboxAs($this->owner['headers'])->getJson("/v1/media/{$id}/url")->assertOk()->json('data.url');
    $relative = parse_url($url, PHP_URL_PATH).'?'.parse_url($url, PHP_URL_QUERY);

    $this->flushHeaders()->get($relative.'x')->assertForbidden();
    $other = ownerWithWorkspace('Other');
    $this->flushHeaders()->get(str_replace($this->ws, $other['workspace'], $relative))->assertForbidden();
    // a correctly signed link for the other workspace still can't reach this workspace's file (row-level security)
    $forged = URL::temporarySignedRoute('media.content', now()->addMinute(), ['workspace' => $other['workspace'], 'media' => $id], absolute: false);
    $this->flushHeaders()->get($forged)->assertNotFound();

    $this->travel(301)->seconds();
    $this->flushHeaders()->get($relative)->assertForbidden();
});

it('serves anything a browser could run as a download', function (): void {
    $id = mediaUpload($this->owner['headers'], UploadedFile::fake()->createWithContent('notes.txt', "hello\n"))->assertCreated()->json('data.id');
    $url = inboxAs($this->owner['headers'])->getJson("/v1/media/{$id}/url")->json('data.url');
    $this->flushHeaders()->get(parse_url($url, PHP_URL_PATH).'?'.parse_url($url, PHP_URL_QUERY))
        ->assertOk()->assertHeader('Content-Type', 'application/octet-stream')
        ->assertHeader('Content-Disposition', 'attachment; filename="notes.txt"; filename*=UTF-8\'\'notes.txt');
});

it('refuses types WhatsApp does not take, wrong kinds, empty and oversize files', function (): void {
    mediaUpload($this->owner['headers'], UploadedFile::fake()->createWithContent('x.png', '<html><script>alert(1)</script></html>'))
        ->assertStatus(415)->assertJsonPath('code', 'media-type-not-allowed');
    mediaUpload($this->owner['headers'], UploadedFile::fake()->createWithContent('a.pdf', "%PDF-1.4\n%%EOF"), 'image')->assertStatus(415);
    mediaUpload($this->owner['headers'], UploadedFile::fake()->createWithContent('a.png', pngBytes()), 'document')->assertCreated()->assertJsonPath('data.kind', 'document');
    mediaUpload($this->owner['headers'], UploadedFile::fake()->createWithContent('e.png', ''))->assertStatus(422);

    config(['media.max_kb.image' => 1]);
    mediaUpload($this->owner['headers'], UploadedFile::fake()->createWithContent('big.png', pngBytes().str_repeat("\0", 2048)))
        ->assertStatus(413)->assertJsonPath('code', 'media-too-large')->assertJsonPath('max_bytes', 1024);
});

it('quarantines an infected file and never serves it', function (): void {
    $id = mediaUpload($this->owner['headers'], UploadedFile::fake()->createWithContent('v.txt', FakeScanner::EICAR))->assertCreated()->json('data.id');
    inboxAs($this->owner['headers'])->getJson("/v1/media/{$id}")->assertJsonPath('data.status', 'infected');
    inboxAs($this->owner['headers'])->getJson("/v1/media/{$id}/url")->assertStatus(409)->assertJsonPath('code', 'media-quarantined');
    $path = inWs($this->ws, fn () => app(MediaLibrary::class)->location($id))['path'];
    expect($path)->toStartWith('quarantine/')->and(Storage::disk('media')->exists($path))->toBeTrue();

    $signed = URL::temporarySignedRoute('media.content', now()->addMinute(), ['workspace' => $this->ws, 'media' => $id], absolute: false);
    $this->flushHeaders()->get($signed)->assertNotFound();
});

it('keeps a file pending while the scanner is down, and retries', function (): void {
    Queue::fake([ScanMedia::class]);
    $id = mediaUpload($this->owner['headers'], UploadedFile::fake()->createWithContent('a.png', pngBytes()))->json('data.id');
    Queue::assertPushed(ScanMedia::class, 1);
    inboxAs($this->owner['headers'])->getJson("/v1/media/{$id}/url")->assertStatus(409)->assertJsonPath('code', 'media-not-ready');

    config(['app.env' => 'production']); // the fake scanner gives no verdict there
    app()->detectEnvironment(fn () => 'production');
    expect(fn () => inWs($this->ws, fn () => app()->call([new ScanMedia($id), 'handle'])))->toThrow(ScannerUnavailable::class);
    app()->detectEnvironment(fn () => 'testing');
    expect(inWs($this->ws, fn () => app(MediaLibrary::class)->find($id))?->status->value)->toBe('pending');

    inWs($this->ws, fn () => (new ScanMedia($id))->failed(null));
    inboxAs($this->owner['headers'])->getJson("/v1/media/{$id}/url")->assertStatus(409)->assertJsonPath('code', 'media-scan-failed');
});

it('never records a file clean from a partial read: a truncated or missing file is no verdict (fails closed)', function (): void {
    Queue::fake([ScanMedia::class]);
    $id = mediaUpload($this->owner['headers'], UploadedFile::fake()->createWithContent('t.txt', 'clean start '.str_repeat('x', 200).FakeScanner::EICAR))->json('data.id');
    $path = inWs($this->ws, fn () => app(MediaLibrary::class)->location($id))['path'];
    // the bytes after the first 100 (the virus) are lost: a scan of what is left would say clean
    Storage::disk('media')->put($path, substr((string) Storage::disk('media')->get($path), 0, 100));

    expect(fn () => inWs($this->ws, fn () => app()->call([new ScanMedia($id), 'handle'])))->toThrow(ScannerUnavailable::class);
    expect(inWs($this->ws, fn () => app(MediaLibrary::class)->find($id))?->status->value)->toBe('pending');

    Storage::disk('media')->delete($path);
    expect(fn () => inWs($this->ws, fn () => app()->call([new ScanMedia($id), 'handle'])))->toThrow(ScannerUnavailable::class);
    inboxAs($this->owner['headers'])->getJson("/v1/media/{$id}/url")->assertStatus(409)->assertJsonPath('code', 'media-not-ready');
});

it('returns the same file for the same upload by the same person, and keeps unsent uploads to their uploader', function (): void {
    $a = mediaUpload($this->owner['headers'], UploadedFile::fake()->createWithContent('a.png', pngBytes()))->json('data.id');
    $b = mediaUpload($this->owner['headers'], UploadedFile::fake()->createWithContent('a.png', pngBytes()))->json('data.id');
    expect($b)->toBe($a);

    $agent = teammate($this->ws, WorkspaceRole::Agent);
    inboxAs($agent['headers'])->getJson("/v1/media/{$a}")->assertNotFound();
    inboxAs($agent['headers'])->getJson("/v1/media/{$a}/url")->assertNotFound();
    expect(mediaUpload($agent['headers'], UploadedFile::fake()->createWithContent('a.png', pngBytes()))->assertCreated()->json('data.id'))->not->toBe($a);
});

it('replays a retried upload under the same idempotency key', function (): void {
    $file = UploadedFile::fake()->createWithContent('a.pdf', "%PDF-1.4\n%%EOF");
    $first = mediaUpload($this->owner['headers'], $file, key: 'same-key')->assertCreated()->json('data.id');
    $again = mediaUpload($this->owner['headers'], UploadedFile::fake()->createWithContent('a.pdf', "%PDF-1.4\n%%EOF"), key: 'same-key')->assertCreated();
    expect($again->json('data.id'))->toBe($first);
    mediaUpload($this->owner['headers'], UploadedFile::fake()->createWithContent('b.pdf', "%PDF-1.5\n%%EOF"), key: 'same-key')->assertStatus(422);
});

it('isolates files between workspaces and needs the inbox permissions and the flag', function (): void {
    $id = mediaUpload($this->owner['headers'], UploadedFile::fake()->createWithContent('a.png', pngBytes()))->json('data.id');
    $other = ownerWithWorkspace('Other');
    inboxAs($other['headers'])->getJson("/v1/media/{$id}")->assertNotFound();
    inboxAs($other['headers'])->getJson("/v1/media/{$id}/url")->assertNotFound();
    // a forged workspace header: not a member
    inboxAs([...$other['headers'], 'X-Workspace-Id' => $this->ws])->getJson("/v1/media/{$id}")->assertForbidden();

    $viewer = teammate($this->ws, WorkspaceRole::ReadOnly);
    mediaUpload($viewer['headers'], UploadedFile::fake()->createWithContent('a.png', pngBytes()))->assertForbidden();

    config(['trik.features.media' => 'none']);
    inboxAs($this->owner['headers'])->getJson("/v1/media/{$id}")->assertNotFound();
});

it('limits uploads per workspace', function (): void {
    for ($i = 0; $i < 120; $i++) {
        RateLimiter::hit('media-uploads:'.$this->ws, 60);
    }
    mediaUpload($this->owner['headers'], UploadedFile::fake()->createWithContent('a.png', pngBytes()))->assertStatus(429)->assertHeader('Retry-After');
    RateLimiter::clear('media-uploads:'.$this->ws);
});

it('stops uploads at the workspace quota', function (): void {
    config(['media.workspace_quota_mb' => 1]);
    inWs($this->ws, fn () => DB::table('media_usage')->insert(['workspace_id' => $this->ws, 'files' => 1, 'bytes' => 1024 * 1024, 'updated_at' => now()]));
    mediaUpload($this->owner['headers'], UploadedFile::fake()->createWithContent('a.png', pngBytes()))->assertStatus(409)->assertJsonPath('code', 'media-quota-reached');
});

it('signs S3 links offline with the type and disposition it serves', function (): void {
    config(['filesystems.disks.media_s3' => [...config('filesystems.disks.media_s3'), 'key' => 'test-key', 'secret' => 'test-secret', 'bucket' => 'trik-media', 'endpoint' => 'https://s3.example.test', 'use_path_style_endpoint' => true]]);
    $id = mediaUpload($this->owner['headers'], UploadedFile::fake()->createWithContent('invoice.pdf', "%PDF-1.4\n%%EOF"))->json('data.id');
    inWs($this->ws, fn () => DB::table('media_files')->where('id', $id)->update(['disk' => 'media_s3', 'path' => $this->ws.'/2026/12/x.pdf']));
    $object = inWs($this->ws, fn () => app(MediaLibrary::class)->find($id));
    $url = inWs($this->ws, fn () => app(MediaLibrary::class)->temporaryUrl($object))['url'];
    expect($url)->toStartWith('https://s3.example.test/trik-media/'.$this->ws.'/2026/12/x.pdf?')
        ->toContain('X-Amz-Signature=')->toContain('response-content-disposition=attachment')->toContain('X-Amz-Expires=');
});

it('deletes files whose retention ended and gives the bytes back to the workspace', function (): void {
    $id = mediaUpload($this->owner['headers'], UploadedFile::fake()->createWithContent('a.png', pngBytes()))->json('data.id');
    $path = inWs($this->ws, fn () => app(MediaLibrary::class)->location($id))['path'];
    // an upload nobody sent, past its day (the query compares with the database's clock)
    inWs($this->ws, fn () => DB::table('media_files')->where('id', $id)->update(['expires_at' => now()->subMinute()]));

    $db = shardOf($this->ws);
    $appRole = (string) config('database.connections.pgsql.role');
    $db->statement('set role "'.$db->scalar('select session_user').'"');
    $due = PruneCommand::due($db, 100);
    $db->statement('set role "'.$appRole.'"');
    expect($due)->toBe([$this->ws => [$id]]);

    inWs($this->ws, fn () => app()->call([new PruneMedia($due[$this->ws]), 'handle']));
    expect(Storage::disk('media')->exists($path))->toBeFalse()
        ->and(inWs($this->ws, fn () => app(MediaLibrary::class)->usage()))->toMatchArray(['files' => 0, 'bytes' => 0]);
    inboxAs($this->owner['headers'])->getJson("/v1/media/{$id}/url")->assertStatus(410)->assertJsonPath('code', 'media-deleted');
});

it('works for a workspace on the second shard', function (): void {
    useSecondShard();
    $owner = ownerWithWorkspace('Shard Two');
    $id = mediaUpload($owner['headers'], UploadedFile::fake()->createWithContent('a.png', pngBytes()))->assertCreated()->json('data.id');
    inboxAs($owner['headers'])->getJson("/v1/media/{$id}")->assertOk()->assertJsonPath('data.status', 'clean');
    expect(inWs($owner['workspace'], fn () => [DB::connection()->getName(), DB::table('media_files')->where('id', $id)->exists()]))
        ->toBe([shardOf($owner['workspace'])->getName(), true]);
    inboxAs($this->owner['headers'])->getJson("/v1/media/{$id}")->assertNotFound();
});

it('takes a browser voice recording and sends it as a document when ffmpeg is missing', function (): void {
    config(['media.ffmpeg' => null]);
    $res = mediaUpload($this->owner['headers'], UploadedFile::fake()->createWithContent('voice.webm', webmBytes()), 'audio')->assertCreated();
    expect($res->json('data'))->toMatchArray(['kind' => 'audio', 'mime_type' => 'audio/webm', 'sent_as' => 'document', 'voice' => false]);
    mediaUpload($this->owner['headers'], UploadedFile::fake()->createWithContent('clip.webm', webmBytes()))->assertStatus(415); // WebM video: not a WhatsApp type
});
