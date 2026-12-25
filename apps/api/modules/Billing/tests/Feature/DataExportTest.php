<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Modules\Billing\Infrastructure\Notifications\BillingNotice;
use Modules\Workspaces\Domain\WorkspaceRole;

require_once __DIR__.'/../BillingHelpers.php';

/* Data export on exit (#153): the whole workspace as CSVs in a zip, owners only. */

beforeEach(function (): void {
    Notification::fake();
    Storage::fake('local');
    config(['trik.features.billing' => 'all']);
    $this->seller = ownerWithWorkspace('Export Store');
    $this->ws = $this->seller['workspace'];
    $this->h = $this->seller['headers'];
});

it('builds a zip of the workspace\'s data in the queue, emails the owner and lets them download it', function (): void {
    billOrder($this->ws, 'E1');
    billOrder($this->ws, 'E2');
    inWs($this->ws, fn () => DB::table('orders_orders')->where('external_id', 'E1')->update(['note' => '=HYPERLINK("http://evil")']));
    billOrder(ownerWithWorkspace('Other')['workspace'], 'OTHER-1');

    $export = billPost($this->h, '/v1/billing/exports')->assertStatus(202)->json('data');
    $list = inboxAs($this->h)->getJson('/v1/billing/exports')->assertOk()->json('data');
    expect($list[0])->toMatchArray(['id' => $export['id'], 'status' => 'ready'])->and($list[0]['counts'])->toMatchArray(['orders' => 2, 'order_items' => 2, 'contacts' => 2, 'messages' => 0]);
    Notification::assertSentOnDemand(BillingNotice::class, fn (BillingNotice $n, array $c, object $to): bool => $n->kind === 'export_ready'
        && $to->routes['mail'] === $this->seller['user']->email && str_contains($n->url, "export={$export['id']}"));

    $response = inboxAs($this->h)->get("/v1/billing/exports/{$export['id']}/download")->assertOk();
    $zipPath = tempnam(sys_get_temp_dir(), 'test-zip');
    file_put_contents($zipPath, $response->streamedContent());
    $zip = new ZipArchive;
    expect($zip->open($zipPath))->toBeTrue();
    expect(collect(range(0, $zip->numFiles - 1))->map(fn (int $i): string => (string) $zip->getNameIndex($i))->sort()->values()->all())
        ->toBe(['campaigns.csv', 'contacts.csv', 'conversations.csv', 'messages.csv', 'order_items.csv', 'orders.csv']);
    $orders = (string) $zip->getFromName('orders.csv');
    expect($orders)->toContain('E1')->toContain('E2')->not->toContain('OTHER-1')->toContain("'=HYPERLINK");
    $zip->close();
    @unlink($zipPath);
});

it('lists messages by the time they were written, also one that WhatsApp delivered late', function (): void {
    $inbox = inboxWithConversation('Late Store', minutesAgo: 60);
    foreach ([5 => 'wamid.newer', 9 => 'wamid.older'] as $minutesAgo => $id) {
        deliver($inbox['number'], customerWrites(id: $id, pnid: $inbox['number']->external_id, minutesAgo: $minutesAgo));
    }
    $id = billPost($inbox['headers'], '/v1/billing/exports')->assertStatus(202)->json('data.id');
    $zipPath = tempnam(sys_get_temp_dir(), 'test-zip');
    file_put_contents($zipPath, inboxAs($inbox['headers'])->get("/v1/billing/exports/{$id}/download")->assertOk()->streamedContent());
    $zip = new ZipArchive;
    $zip->open($zipPath);
    $rows = array_map(fn (string $l): array => str_getcsv($l, escape: ''), array_slice(explode("\n", trim((string) $zip->getFromName('messages.csv'))), 1));
    $zip->close();
    @unlink($zipPath);
    $times = array_map(fn (array $r): int => (int) strtotime((string) $r[11]), $rows);
    $sorted = $times;
    sort($sorted);
    expect($times)->toHaveCount(3)->toBe($sorted);
});

it('is for owners only, of their own workspace, a few times a day, and expires', function (): void {
    config(['billing.exports.per_day' => 2]);
    $admin = teammate($this->ws, WorkspaceRole::Admin);
    billPost($admin['headers'], '/v1/billing/exports')->assertForbidden();
    inboxAs($admin['headers'])->getJson('/v1/billing/exports')->assertForbidden();

    $id = billPost($this->h, '/v1/billing/exports')->assertStatus(202)->json('data.id');
    inboxAs($admin['headers'])->get("/v1/billing/exports/{$id}/download")->assertForbidden();
    $other = ownerWithWorkspace('Other');
    inboxAs($other['headers'])->get("/v1/billing/exports/{$id}/download")->assertNotFound();

    billPost($this->h, '/v1/billing/exports')->assertStatus(202);
    billPost($this->h, '/v1/billing/exports')->assertStatus(429)->assertJsonPath('code', 'export-limit');

    $this->travel(73)->hours();
    config(['sanctum.expiration' => null]);
    inboxAs($this->h)->get("/v1/billing/exports/{$id}/download")->assertStatus(410)->assertJsonPath('code', 'export-unavailable');
    billCycle($this->ws);
    expect(inboxAs($this->h)->getJson('/v1/billing/exports')->json('data.1.status'))->toBe('expired');
    expect(Storage::disk('local')->allFiles("exports/{$this->ws}"))->toBe([]);
});
