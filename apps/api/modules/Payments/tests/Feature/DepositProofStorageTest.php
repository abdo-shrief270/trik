<?php

declare(strict_types=1);

use App\Support\Privacy\DataSubject;
use App\Support\Realtime\Realtime;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Modules\Media\Application\Jobs\ScanMedia;
use Modules\Orders\Application\RecordOrder;
use Modules\Payments\Application\DepositsPersonalData;
use Modules\WhatsApp\Application\Jobs\SendOutgoingMessage;

/** #563 proofs on the media storage (#94), and the proofs kept before it. */
beforeEach(function (): void {
    config(['trik.features.deposits' => 'all']);
    Queue::fake([SendOutgoingMessage::class]);
    app()->instance(Realtime::class, new RecordingRealtime);
    Storage::fake('media');
    Storage::fake('local');
    $this->s = confirmationWorkspace('Proof Store');
    $this->headers = $this->s['owner']['headers'];
});

function proofOrder(array $s, string $id): string
{
    $order = inWs($s['ws'], fn () => app(RecordOrder::class)->handle(powerupOrder($id)));
    inboxAs([...$s['owner']['headers'], 'Idempotency-Key' => 'dep-'.$id])->postJson("/v1/orders/{$order->id}/deposit", ['method' => 'manual'])->assertCreated();

    return $order->id;
}

function receiveDeposit(array $headers, string $order, UploadedFile $proof): TestResponse
{
    return inboxAs($headers)->post("/v1/orders/{$order}/deposit/received", ['via' => 'wallet', 'proof' => $proof], ['Accept' => 'application/json']);
}

it('stores a new proof on the media storage, scanned, counted, and readable only through its deposit', function (): void {
    $order = proofOrder($this->s, 'P-1');
    receiveDeposit($this->headers, $order, UploadedFile::fake()->image('transfer.png'))->assertOk();

    $row = inWs($this->s['ws'], fn () => DB::table('payments_deposits')->where('order_id', $order)->first());
    $file = inWs($this->s['ws'], fn () => DB::table('media_files')->where('id', $row->proof_media_id)->first());
    expect($file)->not->toBeNull()
        ->and($file->purpose)->toBe('deposit_proof')
        ->and($file->status)->toBe('clean')
        ->and($row->proof_disk)->toBe('media')
        ->and($row->proof_path)->toBe($file->path);
    inboxAs($this->headers)->get("/v1/orders/{$order}/deposit/proof")->assertOk()->assertHeader('Content-Type', 'image/png');
    // never through the media endpoints (they serve message files only)
    inboxAs($this->headers)->getJson("/v1/media/{$file->id}")->assertNotFound();
    inboxAs($this->headers)->getJson("/v1/media/{$file->id}/url")->assertNotFound();

    // a privacy erase removes it and gives the bytes back
    inWs($this->s['ws'], fn () => app(DepositsPersonalData::class)->redact(new DataSubject(phones: [$row->customer_phone])));
    expect(Storage::disk('media')->exists($file->path))->toBeFalse()
        ->and(inWs($this->s['ws'], fn () => DB::table('media_files')->where('id', $file->id)->value('status')))->toBe('deleted');
});

it('shows a proof only once its scan says clean', function (): void {
    Queue::fake([SendOutgoingMessage::class, ScanMedia::class]);
    $order = proofOrder($this->s, 'P-2');
    receiveDeposit($this->headers, $order, UploadedFile::fake()->image('transfer.jpg'))->assertOk();
    inboxAs($this->headers)->get("/v1/orders/{$order}/deposit/proof", ['Accept' => 'application/json'])->assertStatus(409)->assertJsonPath('code', 'media-not-ready');

    $id = inWs($this->s['ws'], fn () => DB::table('payments_deposits')->where('order_id', $order)->value('proof_media_id'));
    inWs($this->s['ws'], fn () => DB::table('media_files')->where('id', $id)->update(['status' => 'infected']));
    inboxAs($this->headers)->get("/v1/orders/{$order}/deposit/proof", ['Accept' => 'application/json'])->assertStatus(409)->assertJsonPath('code', 'media-quarantined');
});

it('keeps the old storage where the media flag is off, and reads old proofs after it is turned on', function (): void {
    config(['trik.features.media' => 'none']);
    $order = proofOrder($this->s, 'P-3');
    receiveDeposit($this->headers, $order, UploadedFile::fake()->image('old.jpg'))->assertOk();
    $row = inWs($this->s['ws'], fn () => DB::table('payments_deposits')->where('order_id', $order)->first());
    expect($row->proof_media_id)->toBeNull()
        ->and($row->proof_disk)->toBe('local')
        ->and(Storage::disk('local')->exists($row->proof_path))->toBeTrue();

    config(['trik.features.media' => 'all']);
    inboxAs($this->headers)->get("/v1/orders/{$order}/deposit/proof")->assertOk()->assertHeader('Content-Type', 'image/jpeg');
    expect(inWs($this->s['ws'], fn () => DB::table('media_files')->count()))->toBe(0);
});

it('still refuses anything but an image', function (): void {
    $order = proofOrder($this->s, 'P-4');
    receiveDeposit($this->headers, $order, UploadedFile::fake()->createWithContent('proof.jpg', "%PDF-1.4\n%%EOF"))->assertStatus(422);
    expect(inWs($this->s['ws'], fn () => DB::table('media_files')->count()))->toBe(0);
});
