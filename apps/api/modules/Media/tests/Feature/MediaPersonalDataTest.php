<?php

declare(strict_types=1);

use App\Support\Privacy\DataSubject;
use App\Support\Privacy\PersonalDataRegistry;
use App\Support\Realtime\Realtime;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Modules\Media\Application\MediaLibrary;
use Modules\Media\Application\MediaPersonalData;
use Modules\Media\Domain\ScanResult;
use Modules\Media\Infrastructure\Models\MediaFile;
use Modules\WhatsApp\Application\Jobs\SendOutgoingMessage;
use Modules\WhatsApp\Application\WhatsAppPersonalData;
use Modules\WhatsApp\Domain\MediaFile as ProviderFile;
use Modules\WhatsApp\Infrastructure\Models\WhatsAppNumber;
use Modules\WhatsApp\Infrastructure\Providers\FakeWhatsApp;
use Modules\WhatsApp\Tests\Fixtures\CloudApi;

/** A 1×1 PNG, with `$tail` to make each file's bytes its own. */
function privacyPng(string $tail = ''): string
{
    return base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==', true).$tail;
}

/** A customer sends a picture (downloaded, stored and scanned on the sync queue); returns its media file id. */
function customerSendsPicture(WhatsAppNumber $number, string $workspace, string $from, string $filename): string
{
    $providerId = 'img-'.Str::random(8);
    app(FakeWhatsApp::class)->media[$providerId] = new ProviderFile('image/png', privacyPng($providerId));
    deliver($number, CloudApi::wrap($number->external_id, [
        'contacts' => [['profile' => ['name' => 'Mona'], 'wa_id' => $from]],
        'messages' => [['from' => $from, 'id' => 'wamid.'.Str::random(10), 'timestamp' => (string) time(), 'type' => 'document',
            'document' => ['id' => $providerId, 'mime_type' => 'image/png', 'filename' => $filename]]],
    ]));

    return (string) inWs($workspace, fn () => DB::table('media_files')->where('source', 'inbound')->orderByDesc('created_at')->orderByDesc('id')->value('id'));
}

function privacyRequest(array $headers, string $kind, string $phone): string
{
    return (string) inboxAs([...$headers, 'Idempotency-Key' => (string) Str::uuid()])
        ->postJson('/v1/compliance/requests', ['kind' => $kind, 'phone' => $phone, 'verification' => ['method' => 'whatsapp_chat']])
        ->assertCreated()->json('data.id');
}

beforeEach(function (): void {
    Storage::fake('media');
    Queue::fake([SendOutgoingMessage::class]);
    app()->instance(Realtime::class, new RecordingRealtime);
    $this->inbox = inboxWithConversation('Media Privacy Store', '201012345678');
    $this->ws = $this->inbox['workspace'];
    $this->mona = customerSendsPicture($this->inbox['number'], $this->ws, '201012345678', 'منى عادل - بطاقة.png');
    $this->other = customerSendsPicture($this->inbox['number'], $this->ws, '201098765432', 'receipt.png');
});

it("exports the customer's files without their bytes, and nobody else's", function (): void {
    $id = privacyRequest($this->inbox['headers'], 'data_request', '01012345678');
    $export = inboxAs($this->inbox['headers'])->getJson("/v1/compliance/requests/{$id}/export")->assertOk()->json('data');

    expect($export['media'])->toHaveCount(1)
        ->and($export['media'][0])->toMatchArray(['id' => $this->mona, 'kind' => 'document', 'mime_type' => 'image/png', 'kept' => true])
        ->and($export['media'][0]['filename'])->toContain('بطاقة')
        ->and($export['media'][0])->not->toHaveKey('path');
});

it("erases the customer's files on a direct erasure: bytes, name and hash; others' files and workspaces stay", function (): void {
    // the same phone in another workspace: another seller's customer, untouched
    $elsewhere = inboxWithConversation('Other Seller', '201012345678');
    $theirs = customerSendsPicture($elsewhere['number'], $elsewhere['workspace'], '201012345678', 'mine.png');

    $paths = inWs($this->ws, fn () => DB::table('media_files')->pluck('path', 'id')->all());
    $usage = inWs($this->ws, fn () => app(MediaLibrary::class)->usage());
    privacyRequest($this->inbox['headers'], 'customer_erase', '01012345678');

    $row = inWs($this->ws, fn () => DB::table('media_files')->where('id', $this->mona)->first());
    expect($row->status)->toBe('deleted')
        ->and($row->filename)->toBe('document.png')
        ->and($row->sha256)->toBe(str_repeat('0', 64))
        ->and(Storage::disk('media')->exists($paths[$this->mona]))->toBeFalse()
        // the other customer's file, in the same workspace
        ->and(inWs($this->ws, fn () => DB::table('media_files')->where('id', $this->other)->value('status')))->toBe('clean')
        ->and(Storage::disk('media')->exists($paths[$this->other]))->toBeTrue()
        // the bytes went back to the workspace
        ->and(inWs($this->ws, fn () => app(MediaLibrary::class)->usage()))->toBe(['files' => $usage['files'] - 1, 'bytes' => $usage['bytes'] - (int) $row->size])
        // the same phone's file at another seller
        ->and(inWs($elsewhere['workspace'], fn () => DB::table('media_files')->where('id', $theirs)->value('status')))->toBe('clean');
});

it("leaves the files on a store's redaction request (the seller's own conversation), and runs before WhatsApp's erasure", function (): void {
    expect(inWs($this->ws, fn () => app(MediaPersonalData::class)->redact(new DataSubject(phones: ['201012345678']))))->toBe(0)
        ->and(inWs($this->ws, fn () => DB::table('media_files')->where('id', $this->mona)->value('status')))->toBe('clean');

    // found through the messages, which WhatsApp's erasure deletes: Media's source must come first
    $order = array_map(fn (object $s): string => $s::class, app(PersonalDataRegistry::class)->sources());
    expect(array_search(MediaPersonalData::class, $order, true))->toBeLessThan(array_search(WhatsAppPersonalData::class, $order, true));
});

it('keeps the files when the erasure rolls back', function (): void {
    $path = inWs($this->ws, fn () => app(MediaLibrary::class)->location($this->mona))['path'];
    try {
        inWs($this->ws, fn () => DB::transaction(function (): void {
            app(MediaPersonalData::class)->redact(new DataSubject(phones: ['201012345678'], erase: true));

            throw new RuntimeException('a later source failed');
        }));
    } catch (RuntimeException) {
    }

    expect(inWs($this->ws, fn () => DB::table('media_files')->where('id', $this->mona)->value('status')))->toBe('clean')
        ->and(Storage::disk('media')->exists($path))->toBeTrue();
});

it('keeps a file erased while the scanner was reading it erased, whatever the verdict', function (ScanResult $verdict): void {
    inWs($this->ws, fn () => DB::table('media_files')->where('id', $this->mona)->update(['status' => 'pending']));
    $path = inWs($this->ws, fn () => app(MediaLibrary::class)->location($this->mona))['path'];
    $erased = false;
    // the erasure lands between the scan's read of the row and its verdict
    Event::listen('eloquent.retrieved: '.MediaFile::class, function (MediaFile $row) use (&$erased): void {
        if (! $erased && $row->id === $this->mona) {
            $erased = true;
            app(MediaLibrary::class)->erase([$row->id]);
        }
    });
    inWs($this->ws, fn () => app(MediaLibrary::class)->recordScan($this->mona, $verdict, 'fake'));

    $row = inWs($this->ws, fn () => DB::table('media_files')->where('id', $this->mona)->first());
    expect($erased)->toBeTrue()->and($row->status)->toBe('deleted')->and($row->scan_signature)->toBeNull()
        ->and(Storage::disk('media')->exists($path))->toBeFalse()
        ->and(Storage::disk('media')->exists('quarantine/'.$path))->toBeFalse();
})->with(['clean' => [ScanResult::clean()], 'infected' => [ScanResult::infected('Eicar')]]);

it('erases on the second shard', function (): void {
    useSecondShard();
    $inbox = inboxWithConversation('Shard Two Privacy', '201055555555');
    $id = customerSendsPicture($inbox['number'], $inbox['workspace'], '201055555555', 'id.png');
    expect(inWs($inbox['workspace'], fn () => app(MediaPersonalData::class)->redact(new DataSubject(phones: ['201055555555'], erase: true))))->toBe(1)
        ->and(inWs($inbox['workspace'], fn () => DB::table('media_files')->where('id', $id)->value('status')))->toBe('deleted');
});
