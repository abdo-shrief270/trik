<?php

declare(strict_types=1);

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Modules\Media\Application\Jobs\SweepOrphanMedia;
use Modules\Media\Application\MediaLibrary;
use Modules\Media\Domain\MediaKind;

/** A 1×1 PNG. */
function orphanPng(string $tail = ''): string
{
    return base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==', true).$tail;
}

/** A deposit proof stored inside a deposit's transaction that then rolls back (the deposit failed to save). */
function rolledBackProof(string $ws, string $userId, string $tail = 'x'): void
{
    try {
        inWs($ws, fn () => DB::transaction(function () use ($userId, $tail): void {
            app(MediaLibrary::class)->storeUpload(UploadedFile::fake()->createWithContent('proof.png', orphanPng($tail)), MediaLibrary::PURPOSE_DEPOSIT_PROOF,
                $userId, MediaKind::Image, ['image/jpeg', 'image/png', 'image/webp'], 5 * 1024 * 1024);

            throw new RuntimeException('the deposit could not be saved');
        }));
    } catch (RuntimeException) {
    }
}

beforeEach(function (): void {
    Storage::fake('media');
    $this->owner = ownerWithWorkspace('Orphan Store');
    $this->ws = $this->owner['workspace'];
});

it("deletes a rolled-back deposit proof's bytes once they are past the grace period, and keeps live files", function (): void {
    $kept = inWs($this->ws, fn () => app(MediaLibrary::class)->storeUpload(UploadedFile::fake()->createWithContent('kept.png', orphanPng()), MediaLibrary::PURPOSE_DEPOSIT_PROOF,
        $this->owner['user']->id, MediaKind::Image, ['image/png'], 5 * 1024 * 1024));
    rolledBackProof($this->ws, $this->owner['user']->id);

    // the row and the usage went with the rollback; the bytes did not
    expect(inWs($this->ws, fn () => DB::table('media_files')->pluck('id')->all()))->toBe([$kept->id])
        ->and(Storage::disk('media')->allFiles())->toHaveCount(2)
        ->and(inWs($this->ws, fn () => app(MediaLibrary::class)->usage()['files']))->toBe(1);

    // young: its transaction could still be open
    expect(inWs($this->ws, fn () => app(MediaLibrary::class)->sweepOrphans('media')))->toBe(0)
        ->and(Storage::disk('media')->allFiles())->toHaveCount(2);

    $this->travel(7)->hours();
    expect(inWs($this->ws, fn () => app(MediaLibrary::class)->sweepOrphans('media')))->toBe(1);
    $path = inWs($this->ws, fn () => app(MediaLibrary::class)->location($kept->id))['path'];
    expect(Storage::disk('media')->allFiles())->toBe([$path]);
});

it('deletes bytes whose row is already deleted, and never touches names it did not write', function (): void {
    $file = inWs($this->ws, fn () => app(MediaLibrary::class)->storeUpload(UploadedFile::fake()->createWithContent('a.png', orphanPng()), MediaLibrary::PURPOSE_MESSAGE, $this->owner['user']->id));
    $path = inWs($this->ws, fn () => app(MediaLibrary::class)->location($file->id))['path'];
    // the delete's storage call failed after the row said deleted (or the bytes came back from a restore)
    inWs($this->ws, fn () => DB::table('media_files')->where('id', $file->id)->update(['status' => 'deleted', 'deleted_at' => now()]));
    $foreign = $this->ws.'/'.now()->format('Y/m').'/notes.txt';
    Storage::disk('media')->put($foreign, 'not ours');

    $this->travel(7)->hours();
    expect(inWs($this->ws, fn () => app(MediaLibrary::class)->sweepOrphans('media')))->toBe(1)
        ->and(Storage::disk('media')->exists($path))->toBeFalse()
        ->and(Storage::disk('media')->exists($foreign))->toBeTrue();
});

it("sweeps only its own workspace's folder", function (): void {
    $other = ownerWithWorkspace('Other Orphans');
    rolledBackProof($other['workspace'], $other['user']->id);
    rolledBackProof($this->ws, $this->owner['user']->id, 'y');
    $this->travel(7)->hours();

    expect(inWs($this->ws, fn () => app(MediaLibrary::class)->sweepOrphans('media')))->toBe(1)
        ->and(Storage::disk('media')->allFiles($this->ws))->toBe([])
        ->and(Storage::disk('media')->allFiles($other['workspace']))->toHaveCount(1);
});

it('queues one sweep per existing workspace folder from media:prune, inside that workspace', function (): void {
    Queue::fake([SweepOrphanMedia::class]);
    rolledBackProof($this->ws, $this->owner['user']->id);
    Storage::disk('media')->put((string) Str::uuid().'/2026/12/'.Str::uuid7().'.png', 'a deleted workspace'); // no workspace: left alone
    Storage::disk('media')->put('quarantine/'.$this->ws.'/2026/12/x.png', 'quarantined');

    $this->artisan('media:prune')->assertSuccessful();

    Queue::assertPushed(SweepOrphanMedia::class, 1);
    Queue::assertPushed(SweepOrphanMedia::class, fn (SweepOrphanMedia $job): bool => $job->disk === 'media' && $job->workspaceId === $this->ws);
});

it('sweeps a workspace on the second shard', function (): void {
    useSecondShard();
    $owner = ownerWithWorkspace('Shard Two Orphans');
    rolledBackProof($owner['workspace'], $owner['user']->id);
    $this->travel(7)->hours();
    inWs($owner['workspace'], fn () => app()->call([new SweepOrphanMedia($owner['workspace'], 'media'), 'handle']));
    expect(Storage::disk('media')->allFiles($owner['workspace']))->toBe([]);
});
