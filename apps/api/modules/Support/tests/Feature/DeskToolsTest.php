<?php

declare(strict_types=1);

use App\Support\Sharding\Catalog;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Modules\Platform\Domain\PlatformRole;

require_once __DIR__.'/../../../Platform/tests/PlatformHelpers.php';

/* The desk's tools for the refreshed HQ (ui-refresh H8, H9): first reply time, saved replies, a support access link on the ticket. */

beforeEach(function (): void {
    Notification::fake();
    $this->seller = ownerWithWorkspace('Laila Store');
    $this->agentUser = paUser(PlatformRole::Support);
    $this->agent = paSignIn($this->agentUser);
});

/** A seller's ticket about their workspace. @return array<string, mixed> */
function dtTicket(array $who, bool $withWorkspace = true): array
{
    app('auth')->forgetGuards();
    $headers = $who['headers'];
    if (! $withWorkspace) {
        unset($headers['X-Workspace-Id']);
    }

    return test()->flushHeaders()->withHeaders([...$headers, 'Idempotency-Key' => (string) Str::uuid()])
        ->postJson('/v1/support/tickets', ['subject' => 'Messages failing', 'body' => 'Since Sunday customers get nothing'])->assertCreated()->json('data');
}

it('measures how long the seller waited for the first reply', function (): void {
    $t = dtTicket($this->seller);
    expect(paAs($this->agent)->getJson("/v1/admin/desk/tickets/{$t['id']}")->json('data.first_reply_seconds'))->toBeNull();
    $this->travel(17)->minutes();
    paAs($this->agent)->postJson("/v1/admin/desk/tickets/{$t['id']}/messages", ['body' => 'Found it'])->assertCreated()
        ->assertJsonPath('data.first_reply_seconds', fn ($s) => $s >= 1019 && $s <= 1021);
    expect(paAs($this->agent)->getJson('/v1/admin/desk/tickets?view=all')->json('data.0.first_reply_seconds'))->toBeGreaterThanOrEqual(1019);
});

it('loads more tickets, each once', function (): void {
    $ids = [dtTicket($this->seller)['id'], dtTicket($this->seller)['id'], dtTicket($this->seller)['id']];
    $first = paAs($this->agent)->getJson('/v1/admin/desk/tickets?view=all&per_page=2')->assertOk();
    $second = paAs($this->agent)->getJson('/v1/admin/desk/tickets?view=all&per_page=2&cursor='.urlencode((string) $first->json('meta.next_cursor')))->assertOk();
    expect([...$first->json('data.*.id'), ...$second->json('data.*.id')])->toHaveCount(3)->toEqualCanonicalizing($ids);
});

it('keeps saved replies: support adds and edits them, leads remove them, audited without the text', function (): void {
    $r = paAs($this->agent)->postJson('/v1/admin/desk/saved-replies', ['title' => 'Quality drop', 'body' => 'WhatsApp lowered the quality of your number…', 'language' => 'en'])
        ->assertCreated()->json('data');
    paAs($this->agent)->postJson('/v1/admin/desk/saved-replies', ['title' => 'quality drop', 'body' => 'x'])->assertUnprocessable(); // titles are unique, any case
    paAs($this->agent)->postJson('/v1/admin/desk/saved-replies', ['title' => 'رد عربي', 'body' => 'نص', 'language' => 'ar'])->assertCreated();
    paAs($this->agent)->patchJson("/v1/admin/desk/saved-replies/{$r['id']}", ['body' => 'Updated text'])->assertOk()->assertJsonPath('data.body', 'Updated text');

    expect(paAs($this->agent)->getJson('/v1/admin/desk/saved-replies')->json('data.*.title'))->toBe(['Quality drop', 'رد عربي'])
        ->and(paAs($this->agent)->getJson('/v1/admin/desk/saved-replies?language=ar')->json('data.*.title'))->toBe(['رد عربي']);

    paAs($this->agent)->deleteJson("/v1/admin/desk/saved-replies/{$r['id']}")->assertForbidden(); // support can't remove
    $lead = paSignIn(paUser(PlatformRole::Admin));
    paAs($lead)->deleteJson("/v1/admin/desk/saved-replies/{$r['id']}")->assertNoContent();
    paAs($lead)->deleteJson("/v1/admin/desk/saved-replies/{$r['id']}")->assertNotFound();
    $engineer = paSignIn(paUser(PlatformRole::Engineer));
    paAs($engineer)->postJson('/v1/admin/desk/saved-replies', ['title' => 'Nope', 'body' => 'x'])->assertForbidden(); // engineers only read the desk

    $audit = Catalog::table('platform_audit_events')->where('action', 'like', 'desk.saved_reply_%')->get();
    expect($audit->pluck('action')->all())->toContain('desk.saved_reply_created')->toContain('desk.saved_reply_deleted')
        ->and($audit->pluck('data')->implode(' '))->not->toContain('WhatsApp lowered');
});

it('puts a support access link on the ticket, noted for staff only, never the link', function (): void {
    $t = dtTicket($this->seller);
    $res = paAs($this->agent)->postJson("/v1/admin/desk/tickets/{$t['id']}/support-access", ['mode' => 'act', 'duration' => '1h', 'message' => 'To fix the confirmations'])
        ->assertCreated();
    $link = (string) $res->json('data.link');
    expect($link)->toContain('support_request=')
        ->and(collect($res->json('data.ticket.events'))->firstWhere('kind', 'access')['data'])->toMatchArray(['mode' => 'act', 'duration' => '1h'])
        ->and($res->json('data.ticket.seller.workspace.support_access'))->toBeNull(); // asked, not granted
    $token = Str::after($link, 'support_request=');
    expect(Catalog::table('support_ticket_events')->where('ticket_id', $t['id'])->where('kind', 'access')->value('data'))->not->toContain($token)
        ->and(Catalog::table('platform_audit_events')->where('action', 'support_access.requested')->value('reason'))->toBe("Ticket #{$t['number']}");

    // the seller never sees the access note
    app('auth')->forgetGuards();
    expect(test()->flushHeaders()->withHeaders($this->seller['headers'])->getJson("/v1/support/tickets/{$t['id']}")->json('data.events.*.kind'))->not->toContain('access');

    // a ticket without a workspace, staff without support sessions, and an unknown ticket
    $loose = dtTicket($this->seller, withWorkspace: false);
    paAs($this->agent)->postJson("/v1/admin/desk/tickets/{$loose['id']}/support-access", ['mode' => 'view', 'duration' => '1h'])->assertStatus(409)->assertJsonPath('code', 'ticket-no-workspace');
    $admin = paSignIn(paUser(PlatformRole::Admin));
    paAs($admin)->postJson("/v1/admin/desk/tickets/{$t['id']}/support-access", ['mode' => 'view', 'duration' => '1h'])->assertForbidden();
    paAs($this->agent)->postJson('/v1/admin/desk/tickets/'.Str::uuid().'/support-access', ['mode' => 'view', 'duration' => '1h'])->assertNotFound();
    paAs($this->agent)->postJson("/v1/admin/desk/tickets/{$t['id']}/support-access", ['mode' => 'root', 'duration' => '1h'])->assertUnprocessable();
});
