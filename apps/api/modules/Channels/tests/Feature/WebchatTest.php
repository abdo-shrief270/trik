<?php

declare(strict_types=1);

use App\Support\Realtime\Realtime;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Modules\Channels\Domain\FirstName;
use Modules\Contacts\Application\ContactDirectory;
use Modules\WhatsApp\Application\ConnectNumber;
use Modules\WhatsApp\Domain\Provider;
use Modules\WhatsApp\Infrastructure\Models\WhatsAppNumber;
use Modules\Workspaces\Domain\WorkspaceRole;

require_once dirname(__DIR__).'/ChannelsHelpers.php';

const WP26_SITE = 'https://shop.example';

beforeEach(function (): void {
    app()->instance(Realtime::class, $this->realtime = new RecordingRealtime);
    config(['services.centrifugo.token_secret' => str_repeat('s', 40)]);
});

/** A website chat widget for the site, through the API. */
function wp26Widget(array $headers, array $body = []): array
{
    return inboxAs($headers)->postJson('/v1/channels/web-widgets', ['name' => 'Shop site', 'allowed_origins' => [WP26_SITE.'/'], 'greeting' => ['ar' => 'أهلاً بيك', 'en' => 'Hi'], ...$body])
        ->assertCreated()->json('data');
}

/** A call from the seller's site (the browser sets Origin); no cookies, no token of the team. */
function wp26Visitor(string $method, string $path, array $body = [], ?string $token = null, string $origin = WP26_SITE): TestResponse
{
    app('auth')->forgetGuards();
    $headers = array_filter(['Origin' => $origin, 'Accept' => 'application/json', 'X-Visitor-Token' => $token]);

    return test()->flushHeaders()->withHeaders($headers)->json($method, $path, $body);
}

it('lets an owner set up a widget for their own https sites only', function (): void {
    $owner = ownerWithWorkspace();
    $widget = wp26Widget($owner['headers']);
    expect($widget['kind'])->toBe('webchat')
        ->and(strlen($widget['webchat']['key']))->toBe(16)
        ->and($widget['webchat']['allowed_origins'])->toBe([WP26_SITE]);

    foreach (['http://shop.example', 'https://shop.example/path', 'javascript:alert(1)', 'https://user:pw@shop.example', '*'] as $bad) {
        inboxAs($owner['headers'])->postJson('/v1/channels/web-widgets', ['name' => 'x', 'allowed_origins' => [$bad]])->assertStatus(422);
    }
    inboxAs($owner['headers'])->postJson('/v1/channels/web-widgets', ['name' => 'local', 'allowed_origins' => ['http://localhost:3000']])->assertCreated();

    $other = ownerWithWorkspace('B');
    inboxAs($other['headers'])->patchJson("/v1/channels/web-widgets/{$widget['id']}", ['allowed_origins' => ['https://evil.example']])->assertNotFound();
    $b = inboxWithConversation('C');
    $bLink = inboxAs($b['headers'])->postJson('/v1/chat-links', ['name' => 'B', 'message' => ['ar' => 'x']])->json('data.id');
    inboxAs($owner['headers'])->patchJson("/v1/channels/web-widgets/{$widget['id']}", ['chat_link_id' => $bLink])->assertStatus(422);
});

it('talks only to the widget\'s own sites, and only while it is on', function (): void {
    $owner = ownerWithWorkspace();
    $key = wp26Widget($owner['headers'])['webchat']['key'];

    $session = wp26Visitor('POST', "/webchat/{$key}/session")->assertCreated()
        ->assertHeader('Access-Control-Allow-Origin', WP26_SITE)->assertHeaderMissing('Access-Control-Allow-Credentials')->assertHeaderMissing('Set-Cookie');
    expect($session->json('data.greeting.ar'))->toBe('أهلاً بيك')
        ->and($session->json('data.visitor_token'))->toStartWith('wv1.')
        ->and($session->json('data.realtime.channel'))->toStartWith('webchat:');

    wp26Visitor('POST', "/webchat/{$key}/session", [], null, 'https://evil.example')->assertForbidden()->assertHeaderMissing('Access-Control-Allow-Origin');
    wp26Visitor('POST', "/webchat/{$key}/session", [], null, 'https://shop.example.evil.example')->assertForbidden();
    wp26Visitor('POST', "/webchat/{$key}/session", [], null, '')->assertForbidden();
    wp26Visitor('POST', '/webchat/zzzzzzzzzzzzzzzz/session')->assertNotFound()->assertJsonPath('code', 'webchat-not-found');
    wp26Visitor('POST', "/webchat/{$key}x/session")->assertNotFound();

    $preflight = test()->flushHeaders()->call('OPTIONS', "/webchat/{$key}/messages", [], [], [], ['HTTP_ORIGIN' => WP26_SITE, 'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST']);
    $preflight->assertNoContent()->assertHeader('Access-Control-Allow-Origin', WP26_SITE);
    expect($preflight->headers->get('Access-Control-Allow-Headers'))->toContain('X-Visitor-Token');
    test()->flushHeaders()->call('OPTIONS', "/webchat/{$key}/messages", [], [], [], ['HTTP_ORIGIN' => 'https://evil.example'])->assertForbidden();

    $widgetId = inboxAs($owner['headers'])->getJson('/v1/channels/accounts?kind=webchat')->json('data.0.id');
    inboxAs($owner['headers'])->patchJson("/v1/channels/web-widgets/{$widgetId}", ['enabled' => false])->assertOk();
    wp26Visitor('POST', "/webchat/{$key}/session")->assertNotFound();
    inboxAs($owner['headers'])->patchJson("/v1/channels/web-widgets/{$widgetId}", ['enabled' => true])->assertOk();
    wp26FeatureOff($owner['workspace'], 'webchat');
    wp26Visitor('POST', "/webchat/{$key}/session")->assertNotFound();
});

it('brings a visitor\'s messages to the inbox and the team\'s replies back to the visitor', function (): void {
    $owner = ownerWithWorkspace();
    $key = wp26Widget($owner['headers'])['webchat']['key'];
    $token = wp26Visitor('POST', "/webchat/{$key}/session")->json('data.visitor_token');

    wp26Visitor('POST', "/webchat/{$key}/messages", ['text' => 'عندكم توصيل للإسكندرية؟', 'name' => '<b>Mona</b>'], $token)->assertCreated()->assertJsonPath('data.from', 'visitor');
    $conversation = inboxAs($owner['headers'])->getJson('/v1/inbox/conversations')->assertOk()->json('data.0');
    expect($conversation['channel'])->toBe('webchat')
        ->and($conversation['contact']['name'])->toBe('Mona')
        ->and($conversation['window']['open'])->toBeTrue()
        ->and($conversation['unread_count'])->toBe(1);

    $agent = teammate($owner['workspace'], WorkspaceRole::Agent);
    inboxAs($agent['headers'])->withHeader('Idempotency-Key', 'w-1')->postJson("/v1/inbox/conversations/{$conversation['id']}/messages", ['type' => 'text', 'text' => 'أيوه، يومين'])
        ->assertStatus(202)->assertJsonPath('data.status', 'sent');
    $pushed = collect($this->realtime->sent)->firstWhere('data.type', 'message.created');
    expect($pushed['channel'])->toStartWith('webchat:')
        ->and($pushed['data']['message']['from'])->toBe('business')
        ->and($pushed['data']['message'])->not->toHaveKey('sent_by');

    $mine = wp26Visitor('GET', "/webchat/{$key}/messages", [], $token)->assertOk()->json('data');
    expect(array_column($mine, 'from'))->toBe(['visitor', 'business'])
        ->and(array_column($mine, 'text'))->toBe(['عندكم توصيل للإسكندرية؟', 'أيوه، يومين']);
    expect(wp26Visitor('GET', "/webchat/{$key}/messages?after={$mine[0]['id']}", [], $token)->json('data'))->toHaveCount(1);

    // the same visitor coming back keeps their conversation
    $again = wp26Visitor('POST', "/webchat/{$key}/session", ['visitor_token' => $token])->json('data.visitor_token');
    wp26Visitor('POST', "/webchat/{$key}/messages", ['text' => 'تمام'], $again)->assertCreated();
    expect(inboxAs($owner['headers'])->getJson('/v1/inbox/conversations')->json('data'))->toHaveCount(1);
});

it('refuses forged tokens, another widget\'s token, and keeps visitors apart', function (): void {
    $owner = ownerWithWorkspace();
    $key = wp26Widget($owner['headers'])['webchat']['key'];
    $key2 = wp26Widget($owner['headers'], ['name' => 'Second'])['webchat']['key'];
    $token = wp26Visitor('POST', "/webchat/{$key}/session")->json('data.visitor_token');
    $other = wp26Visitor('POST', "/webchat/{$key}/session")->json('data.visitor_token');
    wp26Visitor('POST', "/webchat/{$key}/messages", ['text' => 'private question'], $token)->assertCreated();

    expect(wp26Visitor('GET', "/webchat/{$key}/messages", [], $other)->assertOk()->json('data'))->toBe([]);
    wp26Visitor('GET', "/webchat/{$key2}/messages", [], $token)->assertStatus(401)->assertJsonPath('code', 'visitor-token-invalid')->assertHeader('Access-Control-Allow-Origin', WP26_SITE);
    [$prefix, $payload, $sig] = explode('.', $token);
    $forged = $prefix.'.'.rtrim(strtr(base64_encode(Str::uuid().'|'.Str::uuid().'|'.(time() + 999)), '+/', '-_'), '=').'.'.$sig;
    wp26Visitor('GET', "/webchat/{$key}/messages", [], $forged)->assertStatus(401);
    wp26Visitor('GET', "/webchat/{$key}/messages", [], 'wv1.x.y')->assertStatus(401);
    wp26Visitor('GET', "/webchat/{$key}/messages")->assertStatus(401);
    $this->travel(31)->days();
    wp26Visitor('GET', "/webchat/{$key}/messages", [], $token)->assertStatus(401);
});

it('drops a bot that fills the hidden field, and limits floods', function (): void {
    $owner = ownerWithWorkspace();
    $key = wp26Widget($owner['headers'])['webchat']['key'];
    $token = wp26Visitor('POST', "/webchat/{$key}/session")->json('data.visitor_token');

    wp26Visitor('POST', "/webchat/{$key}/messages", ['text' => 'buy cheap', 'website' => 'http://spam.example'], $token)->assertCreated();
    expect(inWs($owner['workspace'], fn (): int => DB::table('channels_messages')->count()))->toBe(0);
    wp26Visitor('POST', "/webchat/{$key}/messages", ['text' => 'http://a.example http://b.example www.c.example https://d.example'], $token)->assertStatus(422)->assertJsonPath('code', 'too-many-links');
    wp26Visitor('POST', "/webchat/{$key}/messages", ['text' => '   '], $token)->assertStatus(422);
    wp26Visitor('POST', "/webchat/{$key}/messages", ['text' => str_repeat('x', 2001)], $token)->assertStatus(422);

    config(['channels.webchat.messages_per_minute' => 2]);
    wp26Visitor('POST', "/webchat/{$key}/messages", ['text' => 'one'], $token)->assertCreated();
    wp26Visitor('POST', "/webchat/{$key}/messages", ['text' => 'two'], $token)->assertStatus(429)->assertHeader('Retry-After');

    config(['channels.webchat.new_visitors_per_hour' => 0]);
    $fresh = wp26Visitor('POST', "/webchat/{$key}/session")->json('data.visitor_token');
    wp26Visitor('POST', "/webchat/{$key}/messages", ['text' => 'new'], $fresh)->assertStatus(429);
});

it('continues on WhatsApp: the customer\'s ref suggests (never links) their WhatsApp customer', function (): void {
    $owner = ownerWithWorkspace();
    $number = inWs($owner['workspace'], fn (): WhatsAppNumber => tap(app(ConnectNumber::class)->handle(Provider::Fake, 'PNID-WC-1', ['api_key' => 'k']), fn (WhatsAppNumber $n) => $n->forceFill(['display_phone_number' => '+20 100 000 0000'])->save()));
    $link = inboxAs($owner['headers'])->postJson('/v1/chat-links', ['name' => 'Site chat', 'message' => ['ar' => 'كملت من الموقع', 'en' => 'From the site']])->assertCreated()->json('data');
    $key = wp26Widget($owner['headers'], ['chat_link_id' => $link['id']])['webchat']['key'];
    $session = wp26Visitor('POST', "/webchat/{$key}/session")->json('data');
    expect($session['whatsapp'])->toBeTrue();
    wp26Visitor('POST', "/webchat/{$key}/messages", ['text' => 'hello'], $session['visitor_token'])->assertCreated();

    $handoff = wp26Visitor('POST', "/webchat/{$key}/handoff", ['language' => 'en'], $session['visitor_token'])->assertCreated()->json('data');
    expect($handoff['url'])->toStartWith('https://wa.me/201000000000?text=');
    parse_str((string) parse_url($handoff['url'], PHP_URL_QUERY), $q);
    expect($q['text'])->toStartWith("From the site\n\nref: ");
    $code = substr($q['text'], -10);

    deliver($number, customerWrites(from: '201011112222', text: $q['text'], id: 'wamid.HO1', pnid: 'PNID-WC-1'));
    $contact = inWs($owner['workspace'], fn (): string => (string) app(ContactDirectory::class)->idForPhone('201011112222'));
    $identity = inWs($owner['workspace'], fn () => DB::table('channels_identities')->first());
    expect($identity->suggested_contact_id)->toBe($contact)
        ->and($identity->contact_id)->toBeNull()
        ->and(inWs($owner['workspace'], fn () => DB::table('channels_handoffs')->where('code', $code)->value('contact_id')))->toBe($contact)
        ->and(inWs($owner['workspace'], fn () => DB::table('channels_touches')->where('contact_id', $contact)->value('chat_link_id')))->toBe($link['id']);
    inboxAs($owner['headers'])->getJson("/v1/channels/identities/{$identity->id}")->assertOk()->assertJsonPath('data.suggested_contact_id', $contact);

    // a code is used once: someone else sending it later proves nothing
    deliver($number, customerWrites(from: '201033334444', text: $q['text'], id: 'wamid.HO2', pnid: 'PNID-WC-1'));
    expect(inWs($owner['workspace'], fn () => DB::table('channels_identities')->value('suggested_contact_id')))->toBe($contact);
});

it('offers no WhatsApp hand-off without a working chat link', function (): void {
    $owner = ownerWithWorkspace();
    $key = wp26Widget($owner['headers'])['webchat']['key'];
    $token = wp26Visitor('POST', "/webchat/{$key}/session")->json('data.visitor_token');
    wp26Visitor('POST', "/webchat/{$key}/handoff", [], $token)->assertStatus(409)->assertJsonPath('code', 'handoff-unavailable');
});

it('shows the shop, who answered by first name only, and what the team has seen (A15)', function (): void {
    $owner = ownerWithWorkspace('Laila Fashion');
    $widget = wp26Widget($owner['headers'], ['logo_url' => 'https://shop.example/logo.png']);
    expect($widget['webchat']['logo_url'])->toBe('https://shop.example/logo.png');
    foreach (['http://shop.example/logo.png', 'javascript:alert(1)', 'data:image/png;base64,x'] as $bad) {
        inboxAs($owner['headers'])->patchJson("/v1/channels/web-widgets/{$widget['id']}", ['logo_url' => $bad])->assertUnprocessable();
    }
    $key = $widget['webchat']['key'];
    $session = wp26Visitor('POST', "/webchat/{$key}/session")->assertCreated()->json('data');
    expect($session['shop'])->toBe(['name' => 'Laila Fashion', 'logo_url' => 'https://shop.example/logo.png']);
    $token = $session['visitor_token'];

    expect(wp26Visitor('GET', "/webchat/{$key}/messages", [], $token)->json('meta.seen_up_to'))->toBeNull();
    $first = wp26Visitor('POST', "/webchat/{$key}/messages", ['text' => 'Hello?'], $token)->json('data');
    expect($first['agent'])->toBeNull()->and(wp26Visitor('GET', "/webchat/{$key}/messages", [], $token)->json('meta.seen_up_to'))->toBeNull();

    // the team opens the conversation: seen, and told on the visitor's own channel
    $conversation = inboxAs($owner['headers'])->getJson('/v1/inbox/conversations')->json('data.0.id');
    inboxAs($owner['headers'])->postJson("/v1/inbox/conversations/{$conversation}/read")->assertOk();
    expect(wp26Visitor('GET', "/webchat/{$key}/messages", [], $token)->json('meta.seen_up_to'))->toBe($first['id']);
    $seen = collect($this->realtime->sent)->where('data.type', 'messages.seen')->values();
    expect($seen)->toHaveCount(1)->and($seen[0]['channel'])->toBe($session['realtime']['channel'])->and($seen[0]['data'])->toBe(['type' => 'messages.seen', 'seen_up_to' => $first['id']]);

    // what they write next isn't seen yet; earlier messages stay seen
    $this->travel(5)->seconds();
    wp26Visitor('POST', "/webchat/{$key}/messages", ['text' => 'Anyone?'], $token)->assertCreated();
    expect(wp26Visitor('GET', "/webchat/{$key}/messages", [], $token)->json('meta.seen_up_to'))->toBe($first['id']);

    $agent = teammate($owner['workspace'], WorkspaceRole::Agent);
    $agent['user']->forceFill(['name' => 'Karim Abdelaziz'])->save();
    $this->travel(5)->seconds();
    inboxAs($agent['headers'])->withHeader('Idempotency-Key', 'fn-1')->postJson("/v1/inbox/conversations/{$conversation}/messages", ['type' => 'text', 'text' => 'Hi!'])->assertStatus(202);
    $page = wp26Visitor('GET', "/webchat/{$key}/messages", [], $token);
    expect($page->json('data.2.agent'))->toBe('Karim')->and($page->getContent())->not->toContain('Abdelaziz')->not->toContain($agent['user']->id)
        ->and($page->json('meta.seen_up_to'))->toBe($page->json('data.1.id')) // answered means seen
        ->and(collect($this->realtime->sent)->last(fn (array $m): bool => ($m['data']['type'] ?? '') === 'message.created')['data']['message']['agent'])->toBe('Karim');
});

it('keeps compound first names and hides an email used as a name', function (): void {
    expect(FirstName::of('Karim Ali'))->toBe('Karim')->and(FirstName::of('عبد الرحمن محمد'))->toBe('عبد الرحمن')
        ->and(FirstName::of('Abdel Rahman Aly'))->toBe('Abdel Rahman')->and(FirstName::of('karim@example.com'))->toBeNull()->and(FirstName::of('  '))->toBeNull();
});
