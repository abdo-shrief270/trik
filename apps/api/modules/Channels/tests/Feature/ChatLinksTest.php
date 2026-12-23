<?php

declare(strict_types=1);

use App\Support\Realtime\Realtime;
use App\Support\Sharding\Catalog;
use App\Support\Sharding\ShardDirectory;
use App\Support\Workspaces\WorkspaceStatus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Modules\Addresses\Domain\Address;
use Modules\Channels\Application\Attribution;
use Modules\Channels\Application\ClickToChatResults;
use Modules\Orders\Application\OrderInput;
use Modules\Orders\Application\OrderItemInput;
use Modules\Orders\Application\RecordOrder;
use Modules\Orders\Domain\OrderSource;
use Modules\Orders\Domain\OrderStatus;
use Modules\WhatsApp\Application\ConnectNumber;
use Modules\WhatsApp\Application\DisconnectNumber;
use Modules\WhatsApp\Application\Jobs\SendOutgoingMessage;
use Modules\WhatsApp\Domain\Provider;
use Modules\WhatsApp\Infrastructure\Models\WhatsAppNumber;
use Modules\WhatsApp\Tests\Fixtures\CloudApi;
use Modules\Workspaces\Domain\WorkspaceRole;

const CTC_BROWSER = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 Mobile/15E148 Instagram 300.0';

/** A workspace's connected number with a known phone (the chat links' wa.me target). */
function ctcNumber(string $ws, string $pnid, string $phone = '+20 100 000 0000'): WhatsAppNumber
{
    // the Fake provider reports its own phone on connect: set ours after
    return inWs($ws, fn (): WhatsAppNumber => tap(app(ConnectNumber::class)->handle(Provider::Fake, $pnid, ['api_key' => 'k']), fn (WhatsAppNumber $n) => $n->forceFill(['display_phone_number' => $phone])->save()));
}

function ctcLink(array $headers, array $body = []): array
{
    return inboxAs($headers)->postJson('/v1/chat-links', ['name' => 'Instagram bio', 'message' => ['ar' => 'عايز أعرف أكتر', 'en' => 'Tell me more'], 'source' => 'instagram', ...$body])
        ->assertCreated()->json('data');
}

/** A public request as a phone browser would make it. */
function ctcVisit(string $path, array $headers = []): TestResponse
{
    app('auth')->forgetGuards();

    return test()->flushHeaders()->withHeaders(['User-Agent' => CTC_BROWSER, 'Accept-Language' => 'ar-EG,ar;q=0.9', ...$headers])->get($path);
}

function ctcClicks(string $ws): int
{
    return inWs($ws, fn (): int => DB::table('channels_clicks')->count());
}

function ctcOrder(string $ws, string $phone, OrderStatus $status = OrderStatus::Delivered, ?DateTimeInterface $placedAt = null, int $price = 45000): string
{
    return inWs($ws, fn (): string => app(RecordOrder::class)->handle(new OrderInput(
        source: OrderSource::Shopify, externalId: (string) random_int(1, PHP_INT_MAX), number: '#'.random_int(1000, 9999), customerPhone: $phone, customerName: 'Mona',
        address: new Address(raw: '12 شارع التحرير'), items: [new OrderItemInput('فستان', 1, $price)], placedAt: $placedAt ?? now(), status: $status,
    ))->id);
}

beforeEach(function (): void {
    Queue::fake([SendOutgoingMessage::class]);
    app()->instance(Realtime::class, new RecordingRealtime);
    $this->owner = ownerWithWorkspace('Mona Store');
    $this->ws = $this->owner['workspace'];
    $this->number = ctcNumber($this->ws, 'PNID-CTC1');
});

describe('chat links', function (): void {
    it('creates, lists, shows, edits and deletes links, with their short link, QR address and wa.me target', function (): void {
        $link = ctcLink($this->owner['headers'], ['utm' => ['source' => 'ig', 'medium' => 'bio']]);
        expect($link['code'])->toMatch('/^[0-9a-hjkmnp-tv-z]{10}$/')
            ->and($link['url'])->toBe(config('channels.short_url').'/c/'.$link['code'])
            ->and($link['qr_url'])->toBe($link['url'].'?v=q')
            ->and($link['number_id'])->toBe($this->number->id) // the first connected number by default
            ->and($link['whatsapp_url'])->toBe('https://wa.me/201000000000?text='.rawurlencode("عايز أعرف أكتر\n\nref: {$link['code']}"))
            ->and($link['utm'])->toBe(['source' => 'ig', 'medium' => 'bio', 'campaign' => null])
            ->and($link['stats'])->toBe(['clicks' => 0, 'visitors' => 0, 'conversations' => 0, 'orders' => 0, 'delivered_orders' => 0, 'delivered_revenue' => 0, 'currency' => null, 'attribution_days' => 7]);

        inboxAs($this->owner['headers'])->getJson('/v1/chat-links')->assertOk()->assertJsonPath('data.0.id', $link['id'])->assertJsonCount(1, 'data');
        inboxAs($this->owner['headers'])->getJson('/v1/chat-links?active=0')->assertOk()->assertJsonCount(0, 'data');
        inboxAs($this->owner['headers'])->getJson('/v1/chat-links?cursor=forged')->assertStatus(400);

        inboxAs($this->owner['headers'])->patchJson("/v1/chat-links/{$link['id']}", ['name' => 'Bio', 'message' => ['en' => null], 'active' => false])->assertOk()
            ->assertJsonPath('data.name', 'Bio')->assertJsonPath('data.code', $link['code']) // the code never changes
            ->assertJsonPath('data.message', ['ar' => 'عايز أعرف أكتر', 'en' => null])->assertJsonPath('data.active', false);
        inboxAs($this->owner['headers'])->patchJson("/v1/chat-links/{$link['id']}", ['message' => ['ar' => ' ']])->assertUnprocessable()->assertJsonStructure(['errors' => ['message']]);

        inboxAs($this->owner['headers'])->deleteJson("/v1/chat-links/{$link['id']}")->assertNoContent();
        inboxAs($this->owner['headers'])->getJson("/v1/chat-links/{$link['id']}")->assertNotFound();

        $actions = inWs($this->ws, fn () => DB::connection('pgsql')->table('workspaces_audit_events')->where('workspace_id', $this->ws)->where('action', 'like', 'chat_link.%')->orderBy('created_at')->orderBy('id')->pluck('action')->all());
        expect($actions)->toBe(['chat_link.created', 'chat_link.updated', 'chat_link.deleted']);
    });

    it('refuses what can\'t work, and anything of another workspace', function (): void {
        $other = ownerWithWorkspace('Other');
        $theirs = ctcNumber($other['workspace'], 'PNID-CTC9', '+20 111 111 1111');
        $theirLink = ctcLink($other['headers']);

        inboxAs($this->owner['headers'])->postJson('/v1/chat-links', ['name' => 'x', 'message' => ['ar' => 'x'], 'number_id' => $theirs->id])->assertUnprocessable()->assertJsonStructure(['errors' => ['number_id']]);
        inboxAs($this->owner['headers'])->postJson('/v1/chat-links', ['name' => 'x', 'message' => ['ar' => 'x'], 'campaign_id' => (string) Str::uuid()])->assertUnprocessable()->assertJsonStructure(['errors' => ['campaign_id']]);
        inboxAs($this->owner['headers'])->postJson('/v1/chat-links', ['name' => 'x', 'message' => []])->assertUnprocessable();
        inboxAs($this->owner['headers'])->postJson('/v1/chat-links', ['name' => 'x', 'message' => ['ar' => 'x'], 'source' => 'myspace'])->assertUnprocessable();
        inboxAs($this->owner['headers'])->postJson('/v1/chat-links', ['name' => 'x', 'message' => ['ar' => 'x'], 'code' => 'aaaaaaaaaa'])->assertCreated()->assertJsonPath('data.code', fn (string $c): bool => $c !== 'aaaaaaaaaa');

        // IDOR: another workspace's link is not found, whatever the method
        inboxAs($this->owner['headers'])->getJson("/v1/chat-links/{$theirLink['id']}")->assertNotFound();
        inboxAs($this->owner['headers'])->patchJson("/v1/chat-links/{$theirLink['id']}", ['name' => 'mine'])->assertNotFound();
        inboxAs($this->owner['headers'])->deleteJson("/v1/chat-links/{$theirLink['id']}")->assertNotFound();
        inboxAs($other['headers'])->getJson("/v1/chat-links/{$theirLink['id']}")->assertOk()->assertJsonPath('data.name', 'Instagram bio');

        config(['channels.max_links' => 1]);
        inboxAs($this->owner['headers'])->postJson('/v1/chat-links', ['name' => 'y', 'message' => ['ar' => 'y']])->assertUnprocessable()->assertJsonPath('code', 'chat-link-limit');
    });

    it('lets marketers manage links, read-only and supervisors look, agents not at all', function (): void {
        $link = ctcLink($this->owner['headers']);
        $marketer = teammate($this->ws, WorkspaceRole::Marketer);
        $readOnly = teammate($this->ws, WorkspaceRole::ReadOnly);
        $agent = teammate($this->ws, WorkspaceRole::Agent);

        ctcLink($marketer['headers'], ['name' => 'Flyer']);
        inboxAs($readOnly['headers'])->getJson('/v1/chat-links')->assertOk()->assertJsonCount(2, 'data');
        inboxAs($readOnly['headers'])->getJson('/v1/website-button')->assertOk();
        inboxAs($readOnly['headers'])->postJson('/v1/chat-links', ['name' => 'x', 'message' => ['ar' => 'x']])->assertForbidden();
        inboxAs($readOnly['headers'])->patchJson("/v1/chat-links/{$link['id']}", ['active' => false])->assertForbidden();
        inboxAs($readOnly['headers'])->putJson('/v1/website-button', ['chat_link_id' => $link['id']])->assertForbidden();
        inboxAs($agent['headers'])->getJson('/v1/chat-links')->assertForbidden();
    });
});

describe('the public link', function (): void {
    it('counts a person\'s click and sends them to wa.me with the workspace\'s number, the message and the ref', function (): void {
        $link = ctcLink($this->owner['headers']);

        ctcVisit("/c/{$link['code']}")->assertStatus(302)
            ->assertHeader('Location', 'https://wa.me/201000000000?text='.rawurlencode("عايز أعرف أكتر\n\nref: {$link['code']}"))
            ->assertHeader('Cache-Control', 'no-store, private')->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertCookieMissing('laravel_session');
        // English for a browser that asks for it; a QR scan and the website button are told apart
        ctcVisit("/c/{$link['code']}?v=q", ['Accept-Language' => 'en-GB,en;q=0.9'])->assertStatus(302)
            ->assertHeader('Location', 'https://wa.me/201000000000?text='.rawurlencode("Tell me more\n\nref: {$link['code']}"));
        ctcVisit("/c/{$link['code']}?v=b&l=en")->assertStatus(302);
        // upper case (some QR readers) works too
        ctcVisit('/c/'.strtoupper($link['code']))->assertStatus(302);

        $rows = inWs($this->ws, fn () => DB::table('channels_clicks')->orderBy('id')->get());
        expect($rows->pluck('via')->all())->toBe(['link', 'qr', 'button', 'link'])
            ->and($rows[0]->visitor)->toHaveLength(32)
            ->and(json_encode($rows))->not->toContain('127.0.0.1');

        inboxAs($this->owner['headers'])->getJson("/v1/chat-links/{$link['id']}")->assertJsonPath('data.stats.clicks', 4)->assertJsonPath('data.stats.visitors', 1);
    });

    it('redirects previews, bots, HEAD and prefetches without counting them', function (): void {
        $link = ctcLink($this->owner['headers']);
        ctcVisit("/c/{$link['code']}", ['User-Agent' => 'WhatsApp/2.23.20.0 A'])->assertStatus(302);
        ctcVisit("/c/{$link['code']}", ['User-Agent' => 'facebookexternalhit/1.1'])->assertStatus(302);
        ctcVisit("/c/{$link['code']}", ['Sec-Purpose' => 'prefetch'])->assertStatus(302);
        test()->flushHeaders()->withHeaders(['User-Agent' => CTC_BROWSER])->call('HEAD', "/c/{$link['code']}")->assertStatus(302);
        expect(ctcClicks($this->ws))->toBe(0);
    });

    it('answers the same friendly page for anything that leads nowhere, and never JSON', function (): void {
        $link = ctcLink($this->owner['headers']);
        $page = fn (string $path) => ctcVisit($path)->assertNotFound()->assertHeader('Content-Type', 'text/html; charset=utf-8')
            ->assertSee('This link isn\'t available', false)->assertDontSee('Mona Store');

        $page('/c/zzzzzzzzzz');                // unknown
        $page('/c/short');                     // not a code
        $page('/c/'.str_repeat('a', 64));
        $page("/c/{$link['code']}%20or%201=1");
        expect(ctcVisit('/c/zzzzzzzzzz')->headers->get('Content-Security-Policy'))->toStartWith("default-src 'none'; style-src 'sha256-");

        inboxAs($this->owner['headers'])->patchJson("/v1/chat-links/{$link['id']}", ['active' => false])->assertOk();
        $page("/c/{$link['code']}");           // disabled
        inboxAs($this->owner['headers'])->patchJson("/v1/chat-links/{$link['id']}", ['active' => true])->assertOk();
        ctcVisit("/c/{$link['code']}")->assertStatus(302);

        inWs($this->ws, fn () => app(DisconnectNumber::class)->handle($this->number->id));
        $page("/c/{$link['code']}");           // the number is disconnected
        expect(ctcClicks($this->ws))->toBe(1);
    });

    it('answers nothing for a suspended workspace', function (): void {
        $link = ctcLink($this->owner['headers']);
        Catalog::table('workspaces')->where('id', $this->ws)->update(['suspended_at' => now()]);
        WorkspaceStatus::invalidate($this->ws);
        ctcVisit("/c/{$link['code']}")->assertNotFound();
    });

    it('is rate limited per IP', function (): void {
        config(['channels.public_per_minute' => 3]);
        foreach (range(1, 3) as $_) {
            ctcVisit('/c/zzzzzzzzzz')->assertNotFound();
        }
        ctcVisit('/c/zzzzzzzzzz')->assertStatus(429);
    });

    it('finds a link on the second shard before any workspace is active', function (): void {
        useSecondShard();
        try {
            $owner = ownerWithWorkspace('Shard Two Store');
            expect(app(ShardDirectory::class)->of($owner['workspace']))->toBe(2);
            ctcNumber($owner['workspace'], 'PNID-CTC-S2', '+20 122 222 2222');
            $link = ctcLink($owner['headers']);
            ctcVisit("/c/{$link['code']}")->assertStatus(302)->assertHeader('Location', 'https://wa.me/201222222222?text='.rawurlencode("عايز أعرف أكتر\n\nref: {$link['code']}"));
            expect(inWs($owner['workspace'], fn (): int => DB::table('channels_clicks')->count()))->toBe(1)
                ->and(DB::connection('pgsql')->table('channels_chat_links')->where('code', $link['code'])->exists())->toBeFalse();
        } finally {
            if (! secondShardIsConfigured()) {
                DB::connection('shard_2_owner')->statement('truncate workspaces, workspaces_organizations cascade');
            }
            leaveSecondShard();
        }
    });
});

describe('where conversations come from', function (): void {
    it('tags the conversation with the link whose ref the customer sent, and counts it once', function (): void {
        $link = ctcLink($this->owner['headers']);
        deliver($this->number, customerWrites(text: "عايز أعرف أكتر\n\nref: {$link['code']}", id: 'wamid.L1', pnid: 'PNID-CTC1'));
        deliver($this->number, customerWrites(text: "عايز أعرف أكتر\n\nref: {$link['code']}", id: 'wamid.L1', pnid: 'PNID-CTC1')); // a redelivery
        $conversation = inboxAs($this->owner['headers'])->getJson('/v1/inbox/conversations')->json('data.0.id');

        inboxAs($this->owner['headers'])->getJson("/v1/inbox/conversations/{$conversation}/source")->assertOk()
            ->assertJsonPath('data.kind', 'chat_link')
            ->assertJsonPath('data.chat_link', ['id' => $link['id'], 'name' => 'Instagram bio', 'source' => 'instagram'])
            ->assertJsonPath('data.ad', null);
        inboxAs($this->owner['headers'])->getJson("/v1/chat-links/{$link['id']}")->assertJsonPath('data.stats.conversations', 1);
        // agents see it in the inbox
        $agent = teammate($this->ws, WorkspaceRole::Agent);
        inboxAs($agent['headers'])->getJson("/v1/inbox/conversations/{$conversation}/source")->assertOk()->assertJsonPath('data.kind', 'chat_link');
    });

    it('records a Click-to-WhatsApp ad from Meta\'s referral', function (): void {
        $payload = CloudApi::wrap('PNID-CTC1', [
            'contacts' => [['profile' => ['name' => 'Mona'], 'wa_id' => '201012345678']],
            'messages' => [['from' => '201012345678', 'id' => 'wamid.AD1', 'timestamp' => (string) time(), 'type' => 'text', 'text' => ['body' => 'Is this available?'],
                'referral' => ['source_url' => 'https://fb.me/abc', 'source_type' => 'ad', 'source_id' => '120200000', 'headline' => 'Winter dresses', 'body' => 'x', 'media_type' => 'image', 'image_url' => 'https://scontent/x.jpg', 'ctwa_clid' => 'ARAkLk']],
            ],
        ]);
        deliver($this->number, $payload);
        $conversation = inboxAs($this->owner['headers'])->getJson('/v1/inbox/conversations')->json('data.0.id');

        inboxAs($this->owner['headers'])->getJson("/v1/inbox/conversations/{$conversation}/source")->assertOk()
            ->assertJsonPath('data.kind', 'ad')->assertJsonPath('data.chat_link', null)
            ->assertJsonPath('data.ad', ['source_type' => 'ad', 'source_id' => '120200000', 'source_url' => 'https://fb.me/abc', 'headline' => 'Winter dresses']);
        $stored = inWs($this->ws, fn () => json_decode((string) DB::table('channels_touches')->value('ad'), true));
        expect($stored)->toHaveKey('ctwa_clid', 'ARAkLk')->not->toHaveKey('image_url');
    });

    it('ignores another workspace\'s ref, plain messages, and answers null without a source', function (): void {
        $other = ownerWithWorkspace('Other');
        ctcNumber($other['workspace'], 'PNID-CTC9', '+20 111 111 1111');
        $theirLink = ctcLink($other['headers']);
        deliver($this->number, customerWrites(text: "ref: {$theirLink['code']}", id: 'wamid.X1', pnid: 'PNID-CTC1'));
        $conversation = inboxAs($this->owner['headers'])->getJson('/v1/inbox/conversations')->json('data.0.id');

        inboxAs($this->owner['headers'])->getJson("/v1/inbox/conversations/{$conversation}/source")->assertOk()->assertJsonPath('data', null);
        inboxAs($other['headers'])->getJson("/v1/inbox/conversations/{$conversation}/source")->assertNotFound();
        expect(inWs($other['workspace'], fn (): int => DB::table('channels_touches')->count()))->toBe(0);
    });

    it('counts a ref only on the number the link opens', function (): void {
        $second = ctcNumber($this->ws, 'PNID-CTC2', '+20 100 000 0002');
        $link = ctcLink($this->owner['headers'], ['number_id' => $second->id]);
        deliver($this->number, customerWrites(text: "ref: {$link['code']}", id: 'wamid.N1', pnid: 'PNID-CTC1'));
        expect(inWs($this->ws, fn (): int => DB::table('channels_touches')->count()))->toBe(0);

        deliver($second, customerWrites(text: "ref: {$link['code']}", id: 'wamid.N2', pnid: 'PNID-CTC2'));
        expect(inWs($this->ws, fn (): int => DB::table('channels_touches')->where('chat_link_id', $link['id'])->count()))->toBe(1);
    });
});

describe('attribution', function (): void {
    it('gives a link the orders of the customers it brought, within the window, with delivered revenue', function (): void {
        $link = ctcLink($this->owner['headers']);
        deliver($this->number, customerWrites(from: '201012345678', text: "ref: {$link['code']}", id: 'wamid.A1', pnid: 'PNID-CTC1'));

        ctcOrder($this->ws, '01012345678', OrderStatus::Delivered, now()->addHour(), 45000);
        ctcOrder($this->ws, '01012345678', OrderStatus::New, now()->addDays(2), 30000);
        ctcOrder($this->ws, '01012345678', OrderStatus::Delivered, now()->addDays(Attribution::windowDays() + 1)); // outside the window
        ctcOrder($this->ws, '01099999999', OrderStatus::Delivered, now()->addHour()); // someone else

        inboxAs($this->owner['headers'])->getJson("/v1/chat-links/{$link['id']}")->assertOk()
            ->assertJsonPath('data.stats.orders', 2)->assertJsonPath('data.stats.delivered_orders', 1)
            ->assertJsonPath('data.stats.delivered_revenue', 45000 + 5000 * 0)->assertJsonPath('data.stats.currency', 'EGP');
    });

    it('gives an order to the newest touch: a campaign message after the link wins', function (): void {
        $link = ctcLink($this->owner['headers']);
        deliver($this->number, customerWrites(from: '201012345678', text: "ref: {$link['code']}", id: 'wamid.A1', pnid: 'PNID-CTC1'));
        $campaignId = (string) Str::uuid7();
        $this->travel(1)->hours();
        inWs($this->ws, fn () => DB::table('whatsapp_broadcast_sends')->insert([
            'id' => (string) Str::uuid7(), 'workspace_id' => $this->ws, 'number_id' => $this->number->id, 'broadcast_id' => $campaignId,
            'contact_phone' => '201012345678', 'template' => 'summer_sale', 'status' => 'delivered', 'sent_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]));
        $this->travel(1)->hours();
        $order = ctcOrder($this->ws, '01012345678');

        $row = inWs($this->ws, fn () => DB::table('channels_attributions')->where('order_id', $order)->first());
        expect($row->kind)->toBe('campaign_message')->and($row->campaign_id)->toBe($campaignId)->and($row->chat_link_id)->toBeNull();
        $results = inWs($this->ws, fn () => app(ClickToChatResults::class)->forCampaigns([$campaignId]));
        expect($results[$campaignId])->toMatchArray(['orders' => 1, 'delivered_orders' => 1, 'delivered_revenue' => 45000, 'window_days' => 7]);
        inboxAs($this->owner['headers'])->getJson("/v1/chat-links/{$link['id']}")->assertJsonPath('data.stats.orders', 0);
    });
});

describe('the website button', function (): void {
    it('starts unconfigured, saves once with a key that never changes, and serves its script', function (): void {
        inboxAs($this->owner['headers'])->getJson('/v1/website-button')->assertOk()
            ->assertJsonPath('data.configured', false)->assertJsonPath('data.snippet', null)->assertJsonPath('data.position', 'right');
        $link = ctcLink($this->owner['headers'], ['name' => 'Website', 'source' => 'website']);

        $saved = inboxAs($this->owner['headers'])->putJson('/v1/website-button', [
            'chat_link_id' => $link['id'], 'position' => 'left', 'colour' => 'dark', 'greeting' => ['ar' => 'محتاج مساعدة؟', 'en' => 'Need help?'], 'language' => 'auto',
        ])->assertOk()->assertJsonPath('data.configured', true)->assertJsonPath('data.enabled', true)->json('data');
        expect($saved['script_url'])->toMatch('#/w/[0-9a-hjkmnp-tv-z]{16}\.js$#')
            ->and($saved['snippet'])->toBe('<script src="'.$saved['script_url'].'" async></script>');
        $again = inboxAs($this->owner['headers'])->putJson('/v1/website-button', ['chat_link_id' => $link['id'], 'colour' => 'light'])->assertOk()->json('data');
        expect($again['script_url'])->toBe($saved['script_url'])->and($again['position'])->toBe('left');

        $path = (string) parse_url($saved['script_url'], PHP_URL_PATH);
        $js = ctcVisit($path)->assertOk()->assertHeader('Content-Type', 'text/javascript; charset=utf-8')
            ->assertHeader('Cross-Origin-Resource-Policy', 'cross-origin')->assertCookieMissing('laravel_session');
        expect($js->getContent())->toContain($link['url'].'?v=b')->toContain('محتاج مساعدة؟')
            ->not->toContain('innerHTML')->not->toContain('document.cookie')->not->toContain('localStorage');

        // a link the button uses can't be deleted; a disabled button draws nothing
        inboxAs($this->owner['headers'])->deleteJson("/v1/chat-links/{$link['id']}")->assertConflict()->assertJsonPath('code', 'chat-link-in-use');
        inboxAs($this->owner['headers'])->putJson('/v1/website-button', ['chat_link_id' => $link['id'], 'enabled' => false])->assertOk();
        ctcVisit($path)->assertNotFound();
        ctcVisit('/w/zzzzzzzzzzzzzzzz.js')->assertNotFound()->assertHeader('Content-Type', 'text/javascript; charset=utf-8');
    });

    it('escapes the greeting inside the script and refuses another workspace\'s link', function (): void {
        $link = ctcLink($this->owner['headers']);
        $saved = inboxAs($this->owner['headers'])->putJson('/v1/website-button', ['chat_link_id' => $link['id'], 'greeting' => ['en' => '</script><script>alert(1)</script>"\'']])->assertOk()->json('data');
        $js = (string) ctcVisit((string) parse_url($saved['script_url'], PHP_URL_PATH))->assertOk()->getContent();
        expect($js)->not->toContain('</script>')->not->toContain('<script>');

        $other = ownerWithWorkspace('Other');
        ctcNumber($other['workspace'], 'PNID-CTC9', '+20 111 111 1111');
        $theirLink = ctcLink($other['headers']);
        inboxAs($this->owner['headers'])->putJson('/v1/website-button', ['chat_link_id' => $theirLink['id']])->assertUnprocessable()->assertJsonStructure(['errors' => ['chat_link_id']]);
        inboxAs($this->owner['headers'])->putJson('/v1/website-button', ['chat_link_id' => $link['id'], 'colour' => 'lime'])->assertUnprocessable();
    });
});
