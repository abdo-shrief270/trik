<?php

declare(strict_types=1);

use App\Support\Realtime\Realtime;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Modules\Channels\Application\ClickToChatResults;
use Modules\Contacts\Application\ContactConsents;
use Modules\Contacts\Domain\ConsentPurpose;
use Modules\Contacts\Domain\ConsentSource;
use Modules\WhatsApp\Application\ConnectNumber;
use Modules\WhatsApp\Application\Jobs\SendOutgoingMessage;
use Modules\WhatsApp\Domain\Messages\TemplateMessage;
use Modules\WhatsApp\Domain\Provider;
use Modules\WhatsApp\Domain\Template;
use Modules\WhatsApp\Infrastructure\Models\WhatsAppNumber;
use Modules\WhatsApp\Infrastructure\Providers\FakeWhatsApp;
use Modules\Workspaces\Domain\WorkspaceRole;

/** A Fake number whose approved marketing template has a tracked URL button and a body link variable. */
function linkCampaignNumber(string $ws, string $pnid = 'PNID-LC1'): WhatsAppNumber
{
    $fake = app(FakeWhatsApp::class);
    $base = config('channels.short_url').'/r/';
    $fake->templates['link_sale'] = new Template('link_sale', 'ar', 'APPROVED', 'MARKETING', [
        ['type' => 'BODY', 'text' => 'أهلا {{1}}، التخفيضات هنا: {{2}}'],
        ['type' => 'BUTTONS', 'buttons' => [['type' => 'URL', 'text' => 'Shop', 'url' => $base.'{{1}}'], ['type' => 'URL', 'text' => 'Site', 'url' => 'https://shop.example/{{1}}']]],
    ]);

    return inWs($ws, fn (): WhatsAppNumber => app(ConnectNumber::class)->handle(Provider::Fake, $pnid, ['api_key' => 'k']));
}

function linkCampaign(array $headers, string $numberId, array $links): TestResponse
{
    return inboxAs($headers)->postJson('/v1/campaigns', [
        'name' => 'Sale', 'number_id' => $numberId,
        'template' => ['name' => 'link_sale', 'language' => 'ar', 'components' => [['type' => 'body', 'parameters' => [['type' => 'text', 'text' => 'Mona'], ['type' => 'text', 'text' => 'link']]]]],
        'tracked_links' => $links,
    ]);
}

beforeEach(function (): void {
    Queue::fake([SendOutgoingMessage::class]);
    app()->instance(Realtime::class, new RecordingRealtime);
    config(['trik.features.campaigns' => 'all', 'campaigns.quiet_hours' => '22:00-09:00']);
    $this->travelTo(CarbonImmutable::parse('2026-12-15 12:00', 'Africa/Cairo'));
    $this->owner = ownerWithWorkspace('Laila Fashion');
    $this->ws = $this->owner['workspace'];
    $this->number = linkCampaignNumber($this->ws);
});

it('checks tracked links against the approved template', function (array $links, string $field): void {
    linkCampaign($this->owner['headers'], $this->number->id, $links)->assertUnprocessable()->assertJsonStructure(['errors' => [$field]]);
})->with([
    'a button that isn\'t Trik\'s short link' => [[['url' => 'https://shop.example/sale', 'place' => 'button', 'position' => 1]], 'tracked_links.0.position'],
    'a button that doesn\'t exist' => [[['url' => 'https://shop.example/sale', 'place' => 'button', 'position' => 5]], 'tracked_links.0.position'],
    'a body variable that doesn\'t exist' => [[['url' => 'https://shop.example/sale', 'place' => 'body', 'position' => 3]], 'tracked_links.0.position'],
    'twice the same place' => [[['url' => 'https://a.example', 'place' => 'body', 'position' => 2], ['url' => 'https://b.example', 'place' => 'body', 'position' => 2]], 'tracked_links.1.position'],
    'not https' => [[['url' => 'http://shop.example', 'place' => 'body', 'position' => 2]], 'tracked_links.0.url'],
    'a script' => [[['url' => 'javascript:alert(1)', 'place' => 'body', 'position' => 2]], 'tracked_links.0.url'],
    'too many' => [array_fill(0, 4, ['url' => 'https://a.example', 'place' => 'body', 'position' => 2]), 'tracked_links'],
]);

it('sends each recipient their own link and records who clicked, by contact, never by phone', function (): void {
    $phones = ['201200000001', '201200000002', '201200000003'];
    inWs($this->ws, fn () => app(ContactConsents::class)->grantPhones($phones, ConsentPurpose::Marketing, ConsentSource::CsvImport, null, true));
    $campaign = linkCampaign($this->owner['headers'], $this->number->id, [
        ['url' => 'https://shop.example/sale?utm_source=whatsapp', 'place' => 'button', 'position' => 0],
        ['url' => 'https://shop.example/new', 'place' => 'body', 'position' => 2],
    ])->assertCreated()->assertJsonCount(2, 'data.tracked_links')->json('data');
    $button = collect($campaign['tracked_links'])->firstWhere('place', 'button');

    // editing the draft keeps a link's code at its place
    $edited = inboxAs($this->owner['headers'])->patchJson("/v1/campaigns/{$campaign['id']}", ['tracked_links' => [['url' => 'https://shop.example/sale2', 'place' => 'button', 'position' => 0]]])
        ->assertOk()->assertJsonCount(1, 'data.tracked_links')->json('data.tracked_links.0');
    expect($edited['code'])->toBe($button['code'])->and($edited['url'])->toBe('https://shop.example/sale2');
    inboxAs($this->owner['headers'])->patchJson("/v1/campaigns/{$campaign['id']}", ['tracked_links' => [
        ['url' => 'https://shop.example/sale2', 'place' => 'button', 'position' => 0], ['url' => 'https://shop.example/new', 'place' => 'body', 'position' => 2],
    ]])->assertOk();

    // a draft's link leads nowhere (the short domain is no redirect to any URL before the campaign goes out)
    test()->flushHeaders()->withHeaders(['User-Agent' => 'Mozilla/5.0 (Linux; Android 14) AppleWebKit/537.36 Chrome/131.0 Mobile Safari/537.36'])
        ->get('/r/'.$button['code'])->assertNotFound()->assertHeader('Content-Type', 'text/html; charset=utf-8');

    inboxAs([...$this->owner['headers'], 'Idempotency-Key' => (string) Str::uuid()])->postJson("/v1/campaigns/{$campaign['id']}/send")->assertStatus(202);

    $sent = app(FakeWhatsApp::class)->sent;
    expect($sent)->toHaveCount(3);
    $suffixes = [];
    foreach ($sent as $s) {
        /** @var TemplateMessage $m */
        $m = $s['message'];
        $buttonParam = collect($m->components)->firstWhere('type', 'button')['parameters'][0]['text'];
        $bodyParams = collect($m->components)->firstWhere('type', 'body')['parameters'];
        expect($buttonParam)->toStartWith($button['code'])->toHaveLength(32)
            ->and($bodyParams[0]['text'])->toBe('Mona')
            ->and($bodyParams[1]['text'])->toStartWith(config('channels.short_url').'/r/')
            ->and(json_encode($m->components))->not->toContain('trik-link')->not->toContain($s['to']->digits);
        $suffixes[$s['to']->digits] = $buttonParam;
    }
    expect(array_unique($suffixes))->toHaveCount(3);

    // the second recipient clicks twice, a forged token once, a preview once
    $browser = ['User-Agent' => 'Mozilla/5.0 (Linux; Android 14) AppleWebKit/537.36 Chrome/131.0 Mobile Safari/537.36'];
    test()->flushHeaders()->withHeaders($browser)->get('/r/'.$suffixes['201200000002'])->assertStatus(302)->assertHeader('Location', 'https://shop.example/sale2');
    test()->flushHeaders()->withHeaders($browser)->get('/r/'.$suffixes['201200000002'])->assertStatus(302);
    test()->flushHeaders()->withHeaders($browser)->get('/r/'.$button['code'].str_repeat('A', 22))->assertStatus(302)->assertHeader('Location', 'https://shop.example/sale2');
    test()->flushHeaders()->withHeaders(['User-Agent' => 'WhatsApp/2.23.20.0 A'])->get('/r/'.$suffixes['201200000003'])->assertStatus(302);
    test()->flushHeaders()->withHeaders($browser)->get('/r/zzzzzzzzzz')->assertNotFound();
    test()->flushHeaders()->withHeaders($browser)->get('/r/'.$button['code'].'short')->assertNotFound();

    $clicks = inWs($this->ws, fn () => DB::table('channels_clicks')->whereNotNull('tracked_link_id')->get());
    $contact = inWs($this->ws, fn () => DB::table('contacts_contacts')->where('phone', '201200000002')->value('id'));
    expect($clicks)->toHaveCount(3)
        ->and($clicks->pluck('contact_id')->filter()->unique()->values()->all())->toBe([$contact])
        ->and(json_encode($clicks))->not->toContain('201200000002');

    $results = inWs($this->ws, fn () => app(ClickToChatResults::class)->forCampaigns([$campaign['id']]))[$campaign['id']];
    expect($results['clicks'])->toBe(3)->and($results['unique_clickers'])->toBe(1)
        ->and(collect($results['links'])->firstWhere('id', $button['id'])['clicks'])->toBe(3);

    inboxAs($this->owner['headers'])->getJson("/v1/campaigns/{$campaign['id']}/clicks")->assertOk()
        ->assertJsonCount(2, 'data')->assertJsonPath('data.0.contact_id', $contact)->assertJsonPath('data.0.link_id', $button['id']);
    inboxAs($this->owner['headers'])->getJson("/v1/campaigns/{$campaign['id']}/clicks?cursor=forged")->assertStatus(400);

    // the click is a touch: an order now goes to the campaign
    expect(inWs($this->ws, fn () => DB::table('channels_touches')->where('contact_id', $contact)->value('kind')))->toBe('campaign_click');

    // another workspace, and agents, see nothing
    $other = ownerWithWorkspace('Other');
    inboxAs($other['headers'])->getJson("/v1/campaigns/{$campaign['id']}/clicks")->assertNotFound();
    $agent = teammate($this->ws, WorkspaceRole::Agent);
    inboxAs($agent['headers'])->getJson("/v1/campaigns/{$campaign['id']}/clicks")->assertForbidden();
});
