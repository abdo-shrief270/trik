<?php

declare(strict_types=1);

use App\Support\Realtime\Realtime;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Modules\Media\Application\MediaLibrary;
use Modules\Media\Domain\MediaKind;
use Modules\WhatsApp\Application\Exceptions\ProviderRequestFailed;
use Modules\WhatsApp\Application\Jobs\FetchInboundMedia;
use Modules\WhatsApp\Domain\MediaFile as ProviderFile;
use Modules\WhatsApp\Infrastructure\Models\WhatsAppNumber;
use Modules\WhatsApp\Infrastructure\Providers\FakeWhatsApp;
use Modules\WhatsApp\Tests\Fixtures\CloudApi;

/** A customer's picture through the webhook; its download job is held (Queue::fake) and returned. */
function heldPictureDownload(WhatsAppNumber $number, string $providerId): FetchInboundMedia
{
    deliver($number, CloudApi::wrap($number->external_id, [
        'contacts' => [['profile' => ['name' => 'Mona'], 'wa_id' => '201012345678']],
        'messages' => [['from' => '201012345678', 'id' => 'wamid.'.Str::random(10), 'timestamp' => (string) time(), 'type' => 'image', 'image' => ['id' => $providerId, 'mime_type' => 'image/png']]],
    ]));

    /** @var FetchInboundMedia $job */
    $job = Queue::pushed(FetchInboundMedia::class)->last();

    return $job;
}

/** @return array{status: string|null, attachment_id: string|null} */
function attachmentState(string $ws, string $messageId): array
{
    $row = inWs($ws, fn () => DB::selectOne("select body->>'attachment_status' as status, body->>'attachment_id' as attachment_id from whatsapp_messages where id = ?", [$messageId]));

    return ['status' => $row?->status, 'attachment_id' => $row?->attachment_id];
}

beforeEach(function (): void {
    Storage::fake('media');
    Queue::fake([FetchInboundMedia::class]);
    app()->instance(Realtime::class, new RecordingRealtime);
    $this->fake = app(FakeWhatsApp::class);
    $this->inbox = inboxWithConversation('Inbound Media Status');
    $this->ws = $this->inbox['workspace'];
});

it("never relabels a stored file: a run that fails while another stored it, and the last try's failed(), leave it stored", function (): void {
    $png = (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==', true);
    $job = heldPictureDownload($this->inbox['number'], 'img-race');
    $messageId = $job->items[0]['message_id'];
    $this->fake->media['img-race'] = new ProviderFile('image/png', $png);
    // while this run downloads, another run of the same job (it outlived the queue's retry_after) stores and attaches the
    // file, and the workspace's storage fills up: this run's own store is refused (quota_reached)
    $this->fake->whileDownloading = function () use ($messageId, $png): void {
        $this->fake->whileDownloading = null;
        $first = app(MediaLibrary::class)->storeInbound($png, MediaKind::Image, null);
        DB::update("update whatsapp_messages set body = body || jsonb_build_object('attachment_id', ?::text, 'attachment_status', 'stored') where id = ?", [$first->id, $messageId]);
        config(['media.workspace_quota_mb' => 1]);
        DB::table('media_usage')->where('workspace_id', $this->ws)->update(['bytes' => 1024 * 1024]);
    };
    inWs($this->ws, fn () => app()->call([$job, 'handle']));
    $stored = attachmentState($this->ws, $messageId);
    expect($stored['status'])->toBe('stored')->and($stored['attachment_id'])->not->toBeNull();

    inWs($this->ws, fn () => $job->failed(new RuntimeException('gave up')));
    expect(attachmentState($this->ws, $messageId))->toBe($stored);
});

it('keeps the first settled state: a file marked expired is not relabelled failed', function (): void {
    $job = heldPictureDownload($this->inbox['number'], 'img-gone');
    $messageId = $job->items[0]['message_id'];
    expect(attachmentState($this->ws, $messageId)['status'])->toBe('downloading');

    $this->fake->mediaFailure = new ProviderRequestFailed('Media not found', false, 404, '131052');
    inWs($this->ws, fn () => app()->call([$job, 'handle']));
    expect(attachmentState($this->ws, $messageId)['status'])->toBe('expired');

    inWs($this->ws, fn () => $job->failed(new RuntimeException('gave up')));
    expect(attachmentState($this->ws, $messageId)['status'])->toBe('expired');

    // what is still downloading is settled as before
    $next = heldPictureDownload($this->inbox['number'], 'img-late');
    inWs($this->ws, fn () => $next->failed(new RuntimeException('gave up')));
    expect(attachmentState($this->ws, $next->items[0]['message_id'])['status'])->toBe('failed');
});

it("never marks another workspace's message", function (): void {
    $job = heldPictureDownload($this->inbox['number'], 'img-theirs');
    $messageId = $job->items[0]['message_id'];
    $other = ownerWithWorkspace('Other Status');

    // the same items run inside another workspace (a forged or misrouted job): row-level security hides the message
    inWs($other['workspace'], fn () => (new FetchInboundMedia($job->items))->failed(null));
    expect(attachmentState($this->ws, $messageId)['status'])->toBe('downloading');
});
