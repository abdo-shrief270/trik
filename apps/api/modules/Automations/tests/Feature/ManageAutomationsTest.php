<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Modules\Contacts\Application\Segments;
use Modules\Workspaces\Domain\WorkspaceRole;

require_once __DIR__.'/../AutomationsHelpers.php';

function autoKeywordDefinition(string $keyword = 'price', string $text = 'Prices are on the site'): array
{
    return ['trigger' => ['type' => 'keyword', 'keywords' => [$keyword]], 'steps' => [['id' => 'answer', 'type' => 'send_text', 'text' => ['en' => $text]]]];
}

beforeEach(function (): void {
    $this->a = autoWorkspace();
});

it('creates a draft, edits it, publishes versions and restores an older one', function (): void {
    $h = $this->a['headers'];
    // a draft may be incomplete, not wrong
    autoCreate($h, ['trigger' => ['type' => 'keyword', 'keywords' => []]])->assertUnprocessable()->assertJsonStructure(['errors' => ['definition.trigger.keywords']]);
    $created = autoCreate($h, ['trigger' => ['type' => 'keyword', 'keywords' => ['price']]], 'Price FAQ')->assertCreated()
        ->assertJsonPath('data.status', 'draft')->assertJsonPath('data.published_version', null)->assertJsonPath('data.trigger', 'keyword');
    $id = $created->json('data.id');

    // publishing it may not be incomplete
    inboxAs($h)->postJson("/v1/automations/{$id}/publish")->assertUnprocessable()->assertJsonPath('code', 'definition-invalid')
        ->assertJsonStructure(['errors' => ['definition.steps']]);

    inboxAs($h)->patchJson("/v1/automations/{$id}", ['definition' => autoKeywordDefinition(text: 'v1'), 'priority' => 20])->assertOk()
        ->assertJsonPath('data.priority', 20)->assertJsonPath('data.draft_changed', true);
    inboxAs($h)->postJson("/v1/automations/{$id}/publish")->assertOk()
        ->assertJsonPath('data.status', 'active')->assertJsonPath('data.published_version', 1)->assertJsonPath('data.draft_changed', false);
    // the same draft again: still version 1
    inboxAs($h)->postJson("/v1/automations/{$id}/publish")->assertOk()->assertJsonPath('data.published_version', 1);

    inboxAs($h)->patchJson("/v1/automations/{$id}", ['definition' => autoKeywordDefinition(text: 'v2')])->assertOk()->assertJsonPath('data.draft_changed', true);
    autoWrites($this->a['number'], '201033330001', 'price'); // the published version answers until the draft is published
    inboxAs($h)->postJson("/v1/automations/{$id}/publish")->assertOk()->assertJsonPath('data.published_version', 2);
    autoWrites($this->a['number'], '201033330002', 'price');
    expect(autoSent($this->a['ws'], '201033330001')[0]['body']['text']['body'])->toBe('v1')
        ->and(autoSent($this->a['ws'], '201033330002')[0]['body']['text']['body'])->toBe('v2');

    expect(inboxAs($h)->getJson("/v1/automations/{$id}/versions")->assertOk()->json('data.*.version'))->toBe([2, 1]);
    inboxAs($h)->postJson("/v1/automations/{$id}/versions/1/restore")->assertOk()->assertJsonPath('data.published_version', 3)
        ->assertJsonPath('data.definition.steps.0.text.en', 'v1');
    inboxAs($h)->postJson("/v1/automations/{$id}/versions/9/restore")->assertNotFound()->assertJsonPath('code', 'version-not-found');

    inboxAs($h)->getJson('/v1/automations')->assertOk()->assertJsonPath('data.0.id', $id)->assertJsonPath('data.0.live_runs', 0)
        ->assertJsonMissingPath('data.0.definition');
    expect(inWs($this->a['ws'], fn () => DB::connection('pgsql')->table('workspaces_audit_events')->where('workspace_id', $this->a['ws'])->where('action', 'like', 'automation.%')->pluck('action')->all()))
        ->toContain('automation.created', 'automation.updated', 'automation.published', 'automation.restored');
});

it('gives empty settings back as {}, never [] (the contract says object)', function (): void {
    $created = autoCreate($this->a['headers'], [...autoKeywordDefinition(text: 'v1'), 'settings' => (object) []])->assertCreated()->assertSee('"settings":{}', false);
    inboxAs($this->a['headers'])->postJson("/v1/automations/{$created->json('data.id')}/publish")->assertOk()->assertSee('"settings":{}', false);
});

it('validates definitions: unknown variables, loops, unreachable steps, limits and unknown references', function (array $definition, string $error): void {
    // a wrong value is refused when saving; what only a complete flow can show (loops, references) when publishing
    $created = autoCreate($this->a['headers'], $definition);
    $response = $created->status() === 201 ? inboxAs($this->a['headers'])->postJson("/v1/automations/{$created->json('data.id')}/publish") : $created;
    $response->assertUnprocessable()->assertJsonStructure(['errors' => [$error]]);
})->with([
    'unknown variable' => [['trigger' => ['type' => 'message_received'], 'steps' => [['id' => 'a', 'type' => 'send_text', 'text' => ['ar' => 'أهلاً {{contact.password}}']]]], 'definition.steps.0.text.ar'],
    'loop' => [['trigger' => ['type' => 'message_received'], 'steps' => [
        ['id' => 'a', 'type' => 'wait', 'minutes' => 5, 'next' => 'b'], ['id' => 'b', 'type' => 'wait', 'minutes' => 5, 'next' => 'a'],
    ]], 'definition.steps'],
    'unreachable' => [['trigger' => ['type' => 'message_received'], 'steps' => [['id' => 'a', 'type' => 'stop'], ['id' => 'b', 'type' => 'stop']]], 'definition.steps.1'],
    'missing target' => [['trigger' => ['type' => 'message_received'], 'steps' => [['id' => 'a', 'type' => 'wait', 'minutes' => 5, 'next' => 'zz']]], 'definition.steps.0.next'],
    'too long a wait' => [['trigger' => ['type' => 'message_received'], 'steps' => [['id' => 'a', 'type' => 'wait', 'minutes' => 999999]]], 'definition.steps.0.minutes'],
    'unknown tag' => [['trigger' => ['type' => 'message_received'], 'steps' => [['id' => 'a', 'type' => 'tag', 'tag_id' => '01a28511-b995-763d-9bab-2958cfa2ab71']]], 'definition.steps.0.tag_id'],
    'http webhook' => [['trigger' => ['type' => 'message_received'], 'steps' => [['id' => 'a', 'type' => 'webhook', 'url' => 'http://seller.example/']]], 'definition.steps.0.url'],
    'unknown field' => [['trigger' => ['type' => 'message_received'], 'steps' => [['id' => 'a', 'type' => 'set_field', 'key' => 'nope', 'value' => 'x']]], 'definition.steps.0.key'],
]);

it('refuses a definition over the step limit when saving', function (): void {
    $steps = [];
    for ($i = 0; $i < 51; $i++) {
        $steps[] = ['id' => "s{$i}", 'type' => 'wait', 'minutes' => 1];
    }
    autoCreate($this->a['headers'], ['trigger' => ['type' => 'message_received'], 'steps' => $steps])->assertUnprocessable()
        ->assertJsonStructure(['errors' => ['definition.steps']]);
});

it('lets owners, admins and marketers manage, supervisors and read-only members view, and agents nothing', function (): void {
    $id = autoLive($this->a['headers'], autoKeywordDefinition());
    $marketer = teammate($this->a['ws'], WorkspaceRole::Marketer);
    $supervisor = teammate($this->a['ws'], WorkspaceRole::Supervisor);
    $readOnly = teammate($this->a['ws'], WorkspaceRole::ReadOnly);
    $agent = teammate($this->a['ws'], WorkspaceRole::Agent);

    inboxAs($marketer['headers'])->postJson('/v1/automations', ['name' => 'M', 'definition' => autoKeywordDefinition('hi')])->assertCreated();
    inboxAs($marketer['headers'])->postJson("/v1/automations/{$id}/pause")->assertOk()->assertJsonPath('data.status', 'paused');
    foreach ([$supervisor, $readOnly] as $viewer) {
        inboxAs($viewer['headers'])->getJson('/v1/automations')->assertOk();
        inboxAs($viewer['headers'])->getJson("/v1/automations/{$id}/runs")->assertOk();
        inboxAs($viewer['headers'])->getJson("/v1/automations/{$id}/stats")->assertOk();
        inboxAs($viewer['headers'])->patchJson("/v1/automations/{$id}", ['name' => 'x'])->assertForbidden();
        inboxAs($viewer['headers'])->postJson("/v1/automations/{$id}/resume")->assertForbidden();
        inboxAs($viewer['headers'])->postJson("/v1/automations/{$id}/test", ['contact_id' => $id])->assertForbidden();
    }
    inboxAs($agent['headers'])->getJson('/v1/automations')->assertForbidden();
    inboxAs($agent['headers'])->getJson('/v1/automations/recipes')->assertForbidden();
});

it('keeps a marketer within their own permissions when publishing (tagging, assigning, editing customers)', function (): void {
    $marketer = teammate($this->a['ws'], WorkspaceRole::Marketer);
    $tag = inboxAs($this->a['headers'])->postJson('/v1/inbox/tags', ['name' => 'Lead', 'color' => 'red'])->assertCreated()->json('data.id');
    $id = autoCreate($marketer['headers'], ['trigger' => ['type' => 'message_received'], 'steps' => [['id' => 't', 'type' => 'tag', 'tag_id' => $tag]]])->assertCreated()->json('data.id');

    inboxAs($marketer['headers'])->postJson("/v1/automations/{$id}/publish")->assertForbidden()
        ->assertJsonPath('code', 'missing-permission')->assertJsonPath('permission', 'inbox.conversations.reply')->assertJsonPath('path', 'definition.steps.0');
    inboxAs($this->a['headers'])->postJson("/v1/automations/{$id}/publish")->assertOk();
});

it('keeps each workspace\'s automations, runs and recipes to itself', function (): void {
    $id = autoLive($this->a['headers'], autoKeywordDefinition());
    autoWrites($this->a['number'], '201033330003', 'price');
    $run = autoRuns($this->a['ws'])[0]->id;
    $other = ownerWithWorkspace('Other Store');

    inboxAs($other['headers'])->getJson('/v1/automations')->assertOk()->assertJsonCount(0, 'data');
    foreach ([['get', ''], ['patch', ''], ['delete', ''], ['post', '/publish'], ['post', '/pause'], ['get', '/versions'], ['get', '/runs'], ['get', "/runs/{$run}"], ['get', '/stats'], ['post', '/versions/1/restore']] as [$method, $path]) {
        inboxAs($other['headers'])->json($method, "/v1/automations/{$id}{$path}", ['name' => 'x'])->assertNotFound();
    }
    // nor test against another workspace's customer
    $mine = autoCreate($other['headers'], autoKeywordDefinition())->json('data.id');
    inboxAs($other['headers'])->postJson("/v1/automations/{$mine}/test", ['contact_id' => autoRuns($this->a['ws'])[0]->contact_id])->assertNotFound()
        ->assertJsonPath('code', 'contact-not-found');
    // workspace_id can't be forged
    $forged = inboxAs($other['headers'])->postJson('/v1/automations', ['name' => 'F', 'workspace_id' => $this->a['ws']])->assertCreated()->json('data.id');
    expect(inWs($other['workspace'], fn () => DB::table('automations_automations')->where('id', $forged)->value('workspace_id')))->toBe($other['workspace']);
});

it('is hidden while the feature is off', function (): void {
    config(['trik.features.automations' => 'none']);
    inboxAs($this->a['headers'])->getJson('/v1/automations')->assertNotFound();
});

it('pauses (live runs carry on), resumes and archives (live runs end, nothing new starts)', function (): void {
    $id = autoLive($this->a['headers'], ['trigger' => ['type' => 'keyword', 'keywords' => ['price']], 'steps' => [
        ['id' => 'w', 'type' => 'wait', 'minutes' => 60], ['id' => 'a', 'type' => 'send_text', 'text' => ['en' => 'later']],
    ]]);
    autoWrites($this->a['number'], '201033330004', 'price');
    inboxAs($this->a['headers'])->postJson("/v1/automations/{$id}/pause")->assertOk();
    inboxAs($this->a['headers'])->postJson("/v1/automations/{$id}/pause")->assertOk(); // already paused: nothing to do
    $draft = autoCreate($this->a['headers'], autoKeywordDefinition('x'))->json('data.id');
    inboxAs($this->a['headers'])->postJson("/v1/automations/{$draft}/resume")->assertConflict()->assertJsonPath('code', 'automation-not-paused');
    autoWrites($this->a['number'], '201033330005', 'price'); // paused: nothing new
    expect(autoRuns($this->a['ws'], $id))->toHaveCount(1);
    inboxAs($this->a['headers'])->getJson("/v1/automations/{$id}")->assertJsonPath('data.live_runs', 1);

    inboxAs($this->a['headers'])->postJson("/v1/automations/{$id}/resume")->assertOk()->assertJsonPath('data.status', 'active');
    inboxAs($this->a['headers'])->deleteJson("/v1/automations/{$id}")->assertOk()->assertJsonPath('data.status', 'archived');
    expect(autoRuns($this->a['ws'], $id)[0])->status->toBe('exited')->exit_reason->toBe('archived');
    inboxAs($this->a['headers'])->patchJson("/v1/automations/{$id}", ['name' => 'x'])->assertConflict()->assertJsonPath('code', 'automation-archived');
    inboxAs($this->a['headers'])->getJson('/v1/automations')->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $draft);
    inboxAs($this->a['headers'])->getJson('/v1/automations?status=archived')->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $id);
});

it('lists the recipe library in Arabic and English and installs a recipe as a draft to edit', function (): void {
    $recipes = inboxAs($this->a['headers'])->getJson('/v1/automations/recipes')->assertOk()->json('data');
    expect(array_column($recipes, 'key'))->toContain('confirmation_follow_up', 'abandoned_cart', 'shipping_updates', 'review_request', 'reorder', 'welcome', 'after_hours', 'faq_price')
        ->and($recipes[0]['name'])->toHaveKeys(['ar', 'en']);

    $installed = inboxAs($this->a['headers'])->postJson('/v1/automations/recipes/abandoned_cart/install', ['language' => 'en'])->assertCreated()
        ->assertJsonPath('data.status', 'draft')->assertJsonPath('data.recipe_key', 'abandoned_cart')->assertJsonPath('data.trigger', 'cart_abandoned');
    expect($installed->json('data.definition.steps.0.template'))->toMatchArray(['name' => 'abandoned_cart_en', 'language' => 'en']);
    inboxAs($this->a['headers'])->postJson("/v1/automations/{$installed->json('data.id')}/publish")->assertOk();
    inboxAs($this->a['headers'])->postJson('/v1/automations/recipes/nope/install')->assertNotFound()->assertJsonPath('code', 'recipe-not-found');

    $marketer = teammate($this->a['ws'], WorkspaceRole::Marketer);
    foreach (array_column($recipes, 'key') as $key) {
        $id = inboxAs($marketer['headers'])->postJson("/v1/automations/recipes/{$key}/install")->assertCreated()->json('data.id');
        inboxAs($marketer['headers'])->postJson("/v1/automations/{$id}/publish")->assertOk(); // every recipe is a marketer's to publish
    }
});

it('test-runs a draft against a customer without sending anything, and shows the run history and step results', function (): void {
    $id = autoLive($this->a['headers'], ['trigger' => ['type' => 'keyword', 'keywords' => ['price']], 'conditions' => [['field' => 'contact.language', 'op' => 'eq', 'value' => 'ar']], 'steps' => [
        ['id' => 'hi', 'type' => 'send_text', 'text' => ['ar' => 'أهلاً {{contact.first_name}}']],
        ['id' => 'w', 'type' => 'wait', 'minutes' => 30],
        ['id' => 'tpl', 'type' => 'send_template', 'template' => ['name' => 'order_update', 'language' => 'ar', 'params' => ['{{contact.first_name}}', '{{order.number}}']]],
    ]]);
    autoWrites($this->a['number'], '201033330006', 'السعر كام price');
    $run = autoRuns($this->a['ws'], $id)[0];
    $sentBefore = count(autoSent($this->a['ws'], '201033330006'));

    $trace = inboxAs($this->a['headers'])->postJson("/v1/automations/{$id}/test", ['contact_id' => $run->contact_id])->assertOk()->json('data');
    expect($trace['entered'])->toBeTrue()
        ->and(array_column($trace['steps'], 'would'))->toBe(['send', 'wait', 'failed'])
        ->and($trace['steps'][0]['detail']['text'])->toBe('أهلاً Mona')
        ->and($trace['steps'][2]['code'])->toBe('missing-variable')
        ->and(count(autoSent($this->a['ws'], '201033330006')))->toBe($sentBefore)
        ->and(autoRuns($this->a['ws'], $id))->toHaveCount(1);
    inboxAs($this->a['headers'])->postJson("/v1/automations/{$id}/test", ['contact_id' => $run->contact_id, 'order_id' => $run->id])->assertUnprocessable();

    $runs = inboxAs($this->a['headers'])->getJson("/v1/automations/{$id}/runs")->assertOk()->json('data');
    expect($runs[0])->toMatchArray(['id' => $run->id, 'status' => 'waiting', 'current_step' => 'w'])
        ->and($runs[0]['contact']['phone'])->toBe('201033330006');
    $marketer = teammate($this->a['ws'], WorkspaceRole::Marketer);
    expect(inboxAs($marketer['headers'])->getJson("/v1/automations/{$id}/runs")->json('data.0.contact.phone'))->not->toBe('201033330006'); // masked (#85)
    inboxAs($this->a['headers'])->getJson("/v1/automations/{$id}/runs?status=completed")->assertJsonCount(0, 'data');

    $detail = inboxAs($this->a['headers'])->getJson("/v1/automations/{$id}/runs/{$run->id}")->assertOk()->json('data');
    expect(array_column($detail['steps'], 'step_id'))->toBe(['hi', 'w'])
        ->and(array_column($detail['steps'], 'status'))->toBe(['done', 'waiting']);
    $answer = inboxAs($this->a['headers'])->getJson("/v1/automations/{$id}/stats")->assertOk();
    expect($answer->getContent())->toContain('"exits":{}')->toContain('"codes":{}'); // empty maps, not lists
    $stats = $answer->json('data');
    expect($stats['runs'])->toBe(['waiting' => 1])
        ->and(collect($stats['steps'])->firstWhere('step_id', 'hi'))->toMatchArray(['reached' => 1, 'done' => 1]);
});

it('enters only customers of a dynamic segment (#75, #124) and refuses another workspace\'s segment', function (): void {
    $segments = app(Segments::class);
    $english = inWs($this->a['ws'], fn () => $segments->create(['name' => 'English', 'definition' => ['match' => 'all', 'rules' => [['field' => 'language', 'op' => 'eq', 'value' => 'en']]]], null))->id;
    $other = ownerWithWorkspace('Other');
    $foreign = inWs($other['workspace'], fn () => $segments->create(['name' => 'All', 'definition' => ['match' => 'all', 'rules' => []]], null))->id;
    $definition = fn (string $segment): array => ['trigger' => ['type' => 'keyword', 'keywords' => ['price']], 'conditions' => [['field' => 'contact.segment', 'op' => 'member', 'value' => $segment]],
        'steps' => [['id' => 'answer', 'type' => 'send_text', 'text' => ['en' => 'Prices']]]];
    autoCreate($this->a['headers'], $definition($foreign))->assertCreated(); // a draft may name anything
    $draft = autoCreate($this->a['headers'], $definition($foreign))->json('data.id');
    inboxAs($this->a['headers'])->postJson("/v1/automations/{$draft}/publish")->assertUnprocessable()->assertJsonPath('code', 'definition-invalid');

    $id = autoLive($this->a['headers'], $definition($english));
    autoWrites($this->a['number'], '201033330101', 'price');
    expect(autoRuns($this->a['ws'], $id))->toHaveCount(0);
    inWs($this->a['ws'], fn () => DB::table('contacts_contacts')->where('phone', '201033330102')->update(['language' => 'en']));
    autoWrites($this->a['number'], '201033330102', 'hello');
    inWs($this->a['ws'], fn () => DB::table('contacts_contacts')->where('phone', '201033330102')->update(['language' => 'en']));
    autoWrites($this->a['number'], '201033330102', 'price');
    expect(autoRuns($this->a['ws'], $id))->toHaveCount(1);
});

it('refuses to save, publish or restore over somebody else\'s change, with the automation as it is now', function (): void {
    $h = $this->a['headers'];
    $created = autoCreate($h, autoKeywordDefinition(text: 'v1'))->assertCreated();
    $id = $created->json('data.id');
    $mine = (string) $created->json('data.revision');
    expect(inboxAs($h)->getJson("/v1/automations/{$id}")->json('data.revision'))->toBe($mine); // whatever order the database keeps keys in

    $theirs = inboxAs($h)->patchJson("/v1/automations/{$id}", ['definition' => autoKeywordDefinition(text: 'theirs'), 'expected_revision' => $mine])->assertOk()->json('data.revision');
    expect($theirs)->not->toBe($mine);
    inboxAs($h)->patchJson("/v1/automations/{$id}", ['definition' => autoKeywordDefinition(text: 'mine'), 'expected_revision' => $mine])->assertConflict()
        ->assertJsonPath('code', 'automation-changed')->assertJsonPath('current.revision', $theirs)->assertJsonPath('current.definition.steps.0.text.en', 'theirs');
    inboxAs($h)->postJson("/v1/automations/{$id}/publish", ['expected_revision' => $mine])->assertConflict();
    inboxAs($h)->postJson("/v1/automations/{$id}/publish", ['expected_revision' => $theirs])->assertOk()->assertJsonPath('data.published_version', 1)
        ->assertJsonPath('data.revision', $theirs); // publishing changes nothing a person typed
    inboxAs($h)->postJson("/v1/automations/{$id}/versions/1/restore", ['expected_revision' => $mine])->assertConflict();
    // a client that sends none saves as before
    inboxAs($h)->patchJson("/v1/automations/{$id}", ['name' => 'Renamed'])->assertOk()->assertJsonPath('data.definition.steps.0.text.en', 'theirs');
    inboxAs($h)->postJson("/v1/automations/{$id}/versions/1/restore")->assertOk()->assertJsonPath('data.name', 'Renamed');
});
