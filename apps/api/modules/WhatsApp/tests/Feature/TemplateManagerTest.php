<?php

declare(strict_types=1);

use App\Support\Sharding\Catalog;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Modules\WhatsApp\Application\TemplateManager;
use Modules\WhatsApp\Domain\Inbound\TemplateStatusUpdate;
use Modules\WhatsApp\Domain\TemplateReview;
use Modules\WhatsApp\Infrastructure\Models\ManagedTemplate;
use Modules\WhatsApp\Infrastructure\Models\WhatsAppNumber;
use Modules\WhatsApp\Infrastructure\Providers\FakeWhatsApp;
use Modules\WhatsApp\Infrastructure\Providers\LabProvider;
use Modules\Workspaces\Domain\WorkspaceRole;

/* The template manager (#52) and the template library (#53). */

beforeEach(function (): void {
    Http::preventStrayRequests();
    $this->owner = ownerWithWorkspace('Nour Store');
    $this->ws = $this->owner['workspace'];
    $this->number = tmNumber($this->owner['headers'], 'fake-tm-1');
});

function tmNumber(array $headers, string $externalId): string
{
    return inboxAs($headers)->postJson('/v1/whatsapp/numbers', ['provider' => 'fake', 'external_id' => $externalId, 'waba_id' => '7000111', 'credentials' => ['api_key' => 'x']])
        ->assertCreated()->json('data.id');
}

function tmPost(array $headers, string $url, array $body): TestResponse
{
    return inboxAs($headers)->withHeader('Idempotency-Key', (string) str()->uuid())->postJson($url, $body);
}

function tmBody(string $number, array $overrides = []): array
{
    return [
        'number_id' => $number, 'name' => 'order_shipped', 'language' => 'ar', 'category' => 'utility',
        'header' => ['format' => 'text', 'text' => 'طلبك اتشحن'],
        'body' => 'أهلاً {{1}}، طلبك رقم {{2}} اتشحن وهيوصلك خلال يومين.',
        'examples' => ['منى', '1048'],
        'footer' => 'متجر نور',
        'buttons' => [['type' => 'quick_reply', 'text' => 'تمام'], ['type' => 'url', 'text' => 'تتبع الشحنة', 'url' => 'https://shop.example.com/track']],
        ...$overrides,
    ];
}

/** A template status webhook, as Meta sends it (account-level: the WABA's id). */
function tmStatus(string $numberId, string $name, string $event, ?string $reason = null, string $language = 'ar'): void
{
    $number = inWs(test()->ws, fn () => WhatsAppNumber::query()->findOrFail($numberId));
    deliver($number, ['object' => 'whatsapp_business_account', 'entry' => [['id' => '7000111', 'changes' => [[
        'field' => 'message_template_status_update',
        'value' => array_filter(['event' => $event, 'message_template_id' => 'fake-'.$name, 'message_template_name' => $name, 'message_template_language' => $language, 'reason' => $reason]),
    ]]]]]);
}

it('creates a draft with header, variables, footer and buttons, in Meta\'s shape', function (): void {
    $r = tmPost($this->owner['headers'], '/v1/whatsapp/templates', tmBody($this->number))->assertCreated();

    expect($r->json('data'))->toMatchArray(['status' => 'draft', 'name' => 'order_shipped', 'language' => 'ar', 'category' => 'utility', 'footer' => 'متجر نور', 'test_number' => false])
        ->and($r->json('data.header'))->toBe(['format' => 'text', 'text' => 'طلبك اتشحن', 'example' => null])
        ->and($r->json('data.buttons.1'))->toMatchArray(['type' => 'url', 'url' => 'https://shop.example.com/track'])
        ->and($r->json('data.components'))->toBe([
            ['type' => 'HEADER', 'format' => 'TEXT', 'text' => 'طلبك اتشحن'],
            ['type' => 'BODY', 'text' => 'أهلاً {{1}}، طلبك رقم {{2}} اتشحن وهيوصلك خلال يومين.', 'example' => ['body_text' => [['منى', '1048']]]],
            ['type' => 'FOOTER', 'text' => 'متجر نور'],
            ['type' => 'BUTTONS', 'buttons' => [['type' => 'QUICK_REPLY', 'text' => 'تمام'], ['type' => 'URL', 'text' => 'تتبع الشحنة', 'url' => 'https://shop.example.com/track']]],
        ])
        ->and($r->json('data.problems.errors'))->toBe([]);
    expect(app(FakeWhatsApp::class)->templates)->toBeEmpty(); // a draft stays in Trik

    inboxAs($this->owner['headers'])->getJson('/v1/whatsapp/templates?status=draft')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $r->json('data.id'));
    inboxAs($this->owner['headers'])->getJson('/v1/whatsapp/templates?status=approved')->assertOk()->assertJsonCount(0, 'data');
    tmPost($this->owner['headers'], '/v1/whatsapp/templates', tmBody($this->number))->assertConflict()->assertJsonPath('code', 'template-exists');
});

it('submits, then follows WhatsApp\'s decision from webhooks, with a suggested fix for a rejection', function (): void {
    $id = tmPost($this->owner['headers'], '/v1/whatsapp/templates', tmBody($this->number))->json('data.id');
    inboxAs($this->owner['headers'] + ['Idempotency-Key' => (string) Str::uuid()])->postJson("/v1/whatsapp/templates/{$id}/submit")->assertOk()
        ->assertJsonPath('data.status', 'pending')->assertJsonPath('data.provider_template_id', 'fake-order_shipped');
    expect(app(FakeWhatsApp::class)->templates)->toHaveKey('order_shipped');
    // still under review: it can't be changed
    inboxAs($this->owner['headers'])->patchJson("/v1/whatsapp/templates/{$id}", ['body' => 'أهلاً {{1}}، طلبك {{2}} في الطريق.'])
        ->assertConflict()->assertJsonPath('code', 'template-not-editable');

    tmStatus($this->number, 'order_shipped', 'REJECTED', 'INCORRECT_CATEGORY');
    $t = inboxAs($this->owner['headers'])->getJson("/v1/whatsapp/templates/{$id}")->assertOk();
    expect($t->json('data.status'))->toBe('rejected')
        ->and($t->json('data.rejection.reason'))->toBe('INCORRECT_CATEGORY')
        ->and($t->json('data.rejection.suggestion.code'))->toBe('change-category')
        ->and($t->json('data.rejection.suggestion.ar'))->not->toBe('');

    // edit and resubmit: edited in place at the provider
    inboxAs($this->owner['headers'])->patchJson("/v1/whatsapp/templates/{$id}", ['category' => 'marketing', 'footer' => 'ابعت STOP لو مش عايز رسايل', 'submit' => true])
        ->assertOk()->assertJsonPath('data.status', 'pending')->assertJsonPath('data.rejection', null)->assertJsonPath('data.category', 'marketing');
    expect(app(FakeWhatsApp::class)->templates['order_shipped']->category)->toBe('marketing');

    tmStatus($this->number, 'order_shipped', 'APPROVED');
    inboxAs($this->owner['headers'])->getJson("/v1/whatsapp/templates/{$id}")->assertJsonPath('data.status', 'approved');
    tmStatus($this->number, 'order_shipped', 'PAUSED');
    inboxAs($this->owner['headers'])->getJson("/v1/whatsapp/templates/{$id}")->assertJsonPath('data.status', 'paused');
    expect(inWs($this->ws, fn () => Catalog::table('workspaces_audit_events')->where('workspace_id', $this->ws)->where('action', 'whatsapp.template_submitted')->count()))->toBe(2);
});

it('keeps button links to https, drafts included (they are shown in the app)', function (): void {
    foreach (['javascript:alert(1)', 'data:text/html,x', 'http://shop.example.com'] as $url) {
        tmPost($this->owner['headers'], '/v1/whatsapp/templates', tmBody($this->number, ['buttons' => [['type' => 'url', 'text' => 'Open', 'url' => $url]]]))
            ->assertUnprocessable()->assertJsonValidationErrors(['buttons.0.url']);
    }
});

it('refuses to submit what WhatsApp would reject, and says why', function (): void {
    $bad = tmBody($this->number, ['body' => '{{1}} طلبك رقم {{3}}', 'examples' => ['منى']]);
    $draft = tmPost($this->owner['headers'], '/v1/whatsapp/templates', $bad)->assertCreated(); // a draft may be unfinished
    expect(array_column($draft->json('data.problems.errors'), 'code'))->toContain('variables-not-sequential', 'variable-at-edge', 'examples-missing');

    tmPost($this->owner['headers'], '/v1/whatsapp/templates', [...$bad, 'name' => 'bad_two', 'submit' => true])
        ->assertUnprocessable()->assertJsonPath('code', 'template-invalid');
    inboxAs($this->owner['headers'] + ['Idempotency-Key' => (string) Str::uuid()])->postJson("/v1/whatsapp/templates/{$draft->json('data.id')}/submit")->assertUnprocessable()->assertJsonPath('code', 'template-invalid');
    expect(app(FakeWhatsApp::class)->templates)->toBeEmpty();
});

it('deletes a draft locally and a submitted template at the provider too (every language of the name)', function (): void {
    $draft = tmPost($this->owner['headers'], '/v1/whatsapp/templates', tmBody($this->number, ['name' => 'just_a_draft']))->json('data.id');
    inboxAs($this->owner['headers'] + ['Idempotency-Key' => (string) Str::uuid()])->deleteJson("/v1/whatsapp/templates/{$draft}")->assertNoContent();

    $ar = tmPost($this->owner['headers'], '/v1/whatsapp/templates', tmBody($this->number, ['submit' => true]))->assertCreated()->json('data.id');
    tmPost($this->owner['headers'], '/v1/whatsapp/templates', tmBody($this->number, ['language' => 'en', 'body' => 'Hi {{1}}, your order {{2}} is on its way.', 'examples' => ['Mona', '1048']]))->assertCreated();
    inboxAs($this->owner['headers'] + ['Idempotency-Key' => (string) Str::uuid()])->deleteJson("/v1/whatsapp/templates/{$ar}")->assertNoContent();

    expect(app(FakeWhatsApp::class)->templates)->not->toHaveKey('order_shipped');
    // the English draft was never submitted: it stays
    inboxAs($this->owner['headers'])->getJson('/v1/whatsapp/templates')->assertJsonCount(1, 'data')->assertJsonPath('data.0.language', 'en');
});

it('serves the library in three dialects with the variables Trik\'s flows fill in, and "use this" makes a draft', function (): void {
    $all = inboxAs($this->owner['headers'])->getJson('/v1/whatsapp/template-library')->assertOk()->json('data');
    expect(count($all))->toBe(33)
        ->and(array_values(array_unique(array_column($all, 'dialect'))))->toEqualCanonicalizing(['ar_eg', 'ar_gulf', 'en'])
        ->and(array_values(array_unique(array_column($all, 'use_case'))))->toEqualCanonicalizing(['confirmation', 'address_request', 'shipping_update', 'review_request', 'reorder', 'abandoned_cart']);
    inboxAs($this->owner['headers'])->getJson('/v1/whatsapp/template-library?use_case=shipping_update&dialect=en')->assertOk()->assertJsonCount(6, 'data');

    // the confirmation matches what the confirmation engine and the Lab expect, word for word
    $conf = collect($all)->firstWhere('key', 'order_confirmation.ar_eg');
    expect($conf['name'])->toBe('order_confirmation_ar')->and($conf['body'])->toBe(LabProvider::APPROVED['order_confirmation_ar']['body'])
        ->and($conf['buttons'])->toBe(LabProvider::APPROVED['order_confirmation_ar']['buttons']);
    // every library entry is one WhatsApp would accept
    foreach ($all as $entry) {
        $draft = TemplateReview::components(null, $entry['body'], $entry['examples'], $entry['footer'], array_map(fn ($b) => ['type' => 'quick_reply', 'text' => $b], $entry['buttons']));
        expect(TemplateReview::check($draft, $entry['category'])['errors'])->toBe([], $entry['key']);
    }

    $used = tmPost($this->owner['headers'], '/v1/whatsapp/template-library/review_request.ar_gulf/use', ['number_id' => $this->number])->assertCreated();
    expect($used->json('data'))->toMatchArray(['status' => 'draft', 'name' => 'review_request_ar_gulf', 'library_key' => 'review_request.ar_gulf', 'language' => 'ar'])
        ->and(array_column($used->json('data.buttons'), 'text'))->toBe(['ممتاز', 'زين', 'غير راضي']);
    tmPost($this->owner['headers'], '/v1/whatsapp/template-library/review_request.ar_gulf/use', ['number_id' => $this->number])->assertConflict();
    tmPost($this->owner['headers'], '/v1/whatsapp/template-library/review_request.ar_gulf/use', ['number_id' => $this->number, 'name' => 'my_review', 'submit' => true])
        ->assertCreated()->assertJsonPath('data.status', 'pending');
    tmPost($this->owner['headers'], '/v1/whatsapp/template-library/nothing_here.en/use', ['number_id' => $this->number])->assertNotFound();
});

it('approves templates on the test number at once, flagged as such', function (): void {
    $test = tmPost($this->owner['headers'], '/v1/whatsapp/test-number', [])->assertCreated()->json('data.id');
    $r = tmPost($this->owner['headers'], '/v1/whatsapp/templates', tmBody($test, ['submit' => true]))->assertCreated();
    expect($r->json('data.status'))->toBe('approved')->and($r->json('data.test_number'))->toBeTrue();
    // the send check knows it right away
    inboxAs($this->owner['headers'])->getJson("/v1/whatsapp/numbers/{$test}/templates")->assertOk()->assertJsonFragment(['name' => 'order_shipped']);
});

it('tracks templates made through the number\'s template endpoint too', function (): void {
    inboxAs($this->owner['headers'] + ['Idempotency-Key' => (string) Str::uuid()])->postJson("/v1/whatsapp/numbers/{$this->number}/templates", [
        'name' => 'legacy_one', 'language' => 'en', 'category' => 'utility', 'components' => [['type' => 'BODY', 'text' => 'Hello there, your order is ready.']],
    ])->assertCreated();
    tmStatus($this->number, 'legacy_one', 'APPROVED', null, 'en');
    inboxAs($this->owner['headers'])->getJson('/v1/whatsapp/templates')->assertJsonPath('data.0.name', 'legacy_one')->assertJsonPath('data.0.status', 'approved');
});

it('keeps templates inside their workspace (IDOR) and needs the templates permissions', function (): void {
    $id = tmPost($this->owner['headers'], '/v1/whatsapp/templates', tmBody($this->number))->json('data.id');
    $other = ownerWithWorkspace('Other');
    tmNumber($other['headers'], 'fake-tm-other');

    inboxAs($other['headers'])->getJson("/v1/whatsapp/templates/{$id}")->assertNotFound();
    inboxAs($other['headers'])->patchJson("/v1/whatsapp/templates/{$id}", ['body' => 'x'])->assertNotFound();
    inboxAs($other['headers'] + ['Idempotency-Key' => (string) Str::uuid()])->postJson("/v1/whatsapp/templates/{$id}/submit")->assertNotFound();
    inboxAs($other['headers'] + ['Idempotency-Key' => (string) Str::uuid()])->deleteJson("/v1/whatsapp/templates/{$id}")->assertNotFound();
    inboxAs($other['headers'])->getJson('/v1/whatsapp/templates')->assertJsonCount(0, 'data');
    // another workspace's number can't be named
    tmPost($other['headers'], '/v1/whatsapp/templates', tmBody($this->number))->assertNotFound()->assertJsonPath('code', 'number-not-found');
    tmPost($other['headers'], '/v1/whatsapp/template-library/abandoned_cart.en/use', ['number_id' => $this->number])->assertNotFound();

    $marketer = teammate($this->ws, WorkspaceRole::Marketer);
    inboxAs($marketer['headers'])->getJson('/v1/whatsapp/templates')->assertOk()->assertJsonCount(1, 'data');
    inboxAs($marketer['headers'])->getJson('/v1/whatsapp/template-library')->assertOk();
    tmPost($marketer['headers'], '/v1/whatsapp/templates', tmBody($this->number, ['name' => 'nope']))->assertForbidden();
    inboxAs($marketer['headers'] + ['Idempotency-Key' => (string) Str::uuid()])->postJson("/v1/whatsapp/templates/{$id}/submit")->assertForbidden();
    tmPost($marketer['headers'], '/v1/whatsapp/template-library/abandoned_cart.en/use', ['number_id' => $this->number])->assertForbidden();
});

it('says when the provider can\'t edit a submitted template (360dialog)', function (): void {
    Http::fake([
        'waba-v2.360dialog.io/v1/configs/webhook' => Http::response(['url' => 'set']),
        'waba-v2.360dialog.io/v1/configs/templates' => Http::response(['id' => 'tpl-9', 'status' => 'submitted'], 201),
    ]);
    $d360 = inboxAs($this->owner['headers'])->postJson('/v1/whatsapp/numbers', ['provider' => '360dialog', 'external_id' => 'ch-9', 'credentials' => ['api_key' => 'k']])->assertCreated()->json('data.id');
    $id = tmPost($this->owner['headers'], '/v1/whatsapp/templates', tmBody($d360, ['submit' => true]))->assertCreated()->json('data.id');
    inWs($this->ws, fn () => ManagedTemplate::query()->whereKey($id)->update(['status' => 'rejected']));

    inboxAs($this->owner['headers'])->patchJson("/v1/whatsapp/templates/{$id}", ['footer' => 'جديد', 'submit' => true])
        ->assertUnprocessable()->assertJsonPath('code', 'template-edit-unsupported');
});

it('needs an Idempotency-Key to submit or delete a template, and a retry reaches WhatsApp once', function (): void {
    $id = tmPost($this->owner['headers'], '/v1/whatsapp/templates', tmBody($this->number))->json('data.id');
    inboxAs($this->owner['headers'])->postJson("/v1/whatsapp/templates/{$id}/submit")->assertStatus(400)->assertJsonPath('code', 'idempotency-key-required');
    inboxAs($this->owner['headers'])->deleteJson("/v1/whatsapp/templates/{$id}")->assertStatus(400)->assertJsonPath('code', 'idempotency-key-required');
    inboxAs($this->owner['headers'])->postJson("/v1/whatsapp/numbers/{$this->number}/templates", [
        'name' => 'legacy_two', 'language' => 'en', 'category' => 'utility', 'components' => [['type' => 'BODY', 'text' => 'Hello there.']],
    ])->assertStatus(400)->assertJsonPath('code', 'idempotency-key-required');
    inboxAs($this->owner['headers'])->deleteJson("/v1/whatsapp/numbers/{$this->number}/templates/legacy_two")->assertStatus(400);
    expect(app(FakeWhatsApp::class)->templates)->toBeEmpty();

    $key = ['Idempotency-Key' => (string) Str::uuid()];
    inboxAs($this->owner['headers'] + $key)->postJson("/v1/whatsapp/templates/{$id}/submit")->assertOk()->assertJsonPath('data.status', 'pending');
    inboxAs($this->owner['headers'] + $key)->postJson("/v1/whatsapp/templates/{$id}/submit")->assertOk()->assertHeader('Idempotent-Replayed', 'true');
    expect(app(FakeWhatsApp::class)->templates)->toHaveCount(1);
});

it('applies a template status to the numbers of the same WABA only: a number without a WABA matches itself', function (): void {
    $bare = fn (string $id): string => inboxAs($this->owner['headers'])->postJson('/v1/whatsapp/numbers', ['provider' => 'fake', 'external_id' => $id, 'credentials' => ['api_key' => 'x']])
        ->assertCreated()->json('data.id');
    [$one, $two] = [$bare('fake-no-waba-1'), $bare('fake-no-waba-2')];
    $t1 = tmPost($this->owner['headers'], '/v1/whatsapp/templates', tmBody($one))->assertCreated()->json('data.id');
    $t2 = tmPost($this->owner['headers'], '/v1/whatsapp/templates', tmBody($two))->assertCreated()->json('data.id');
    inWs($this->ws, fn () => ManagedTemplate::query()->whereIn('id', [$t1, $t2])->update(['status' => 'pending']));

    $changed = inWs($this->ws, fn () => app(TemplateManager::class)->applyStatus($one, new TemplateStatusUpdate('', null, 'order_shipped', 'ar', 'APPROVED')));

    expect($changed)->toBe(1)
        ->and(inWs($this->ws, fn () => ManagedTemplate::query()->whereKey($t1)->value('status')))->toBe('approved')
        ->and(inWs($this->ws, fn () => ManagedTemplate::query()->whereKey($t2)->value('status')))->toBe('pending');
});
