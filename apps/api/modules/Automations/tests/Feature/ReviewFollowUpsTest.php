<?php

declare(strict_types=1);

use App\Support\Sharding\Catalog;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Modules\Automations\Application\InboundMatches;
use Modules\Contacts\Application\ContactDirectory;
use Modules\Identity\Infrastructure\Models\User;
use Modules\WhatsApp\Infrastructure\Providers\FakeWhatsApp;
use Modules\Workspaces\Domain\WorkspaceRole;
use Modules\Workspaces\Infrastructure\Models\CustomRole;
use Modules\Workspaces\Infrastructure\Models\WorkspaceMember;

require_once __DIR__.'/../AutomationsHelpers.php';
require_once __DIR__.'/../../../Commerce/tests/StoreApiHelpers.php';

/* Review follow-ups of 2026-12-22: the message cap per run, template lookups outside the run's lock, keyword answers
   that don't start, Persian letters, carts at a batch boundary, and names for people who may not see customers. */
beforeEach(function (): void {
    $this->a = autoWorkspace();
});

/** @return list<string> the texts sent to a phone */
function arfTexts(string $ws, string $phone): array
{
    return array_map(fn (array $m): string => $m['body']['text']['body'] ?? $m['body']['template']['name'] ?? '', autoSent($ws, $phone));
}

it('stops a run at the message cap: the step past it fails the run, audited', function (): void {
    config(['automations.max_messages_per_run' => 2]);
    $id = autoLive($this->a['headers'], ['trigger' => ['type' => 'keyword', 'keywords' => ['price']], 'steps' => [
        ['id' => 'a', 'type' => 'send_text', 'text' => ['en' => 'one']],
        ['id' => 'b', 'type' => 'send_text', 'text' => ['en' => 'two']],
        ['id' => 'c', 'type' => 'send_text', 'text' => ['en' => 'three']],
    ]], 'Chatty');

    autoWrites($this->a['number'], '201044440001', 'price');

    expect(arfTexts($this->a['ws'], '201044440001'))->toBe(['one', 'two']);
    $run = autoRuns($this->a['ws'], $id)[0];
    expect($run->status)->toBe('failed')
        ->and(json_decode((string) $run->error, true)['code'])->toBe('message-cap-reached')
        ->and(collect(autoSteps($this->a['ws'], $run->id))->pluck('code', 'step_id')->all())->toMatchArray(['c' => 'message-cap-reached']);
    // the workspace log lives in the catalog (ADR 0015), read inside the workspace (row-level security)
    $audit = inWs($this->a['ws'], fn () => Catalog::table('workspaces_audit_events')->where('action', 'automation.message_cap_reached')->get());
    expect($audit)->toHaveCount(1)
        ->and(json_decode((string) $audit[0]->data, true))->toMatchArray(['automation_id' => $id, 'run_id' => $run->id, 'cap' => 2, 'step_id' => 'c']);
});

it('looks up a template\'s approval before the run\'s row is locked', function (): void {
    $fake = app(FakeWhatsApp::class);
    autoLive($this->a['headers'], ['trigger' => ['type' => 'keyword', 'keywords' => ['status']], 'steps' => [
        ['id' => 'tpl', 'type' => 'send_template', 'template' => ['name' => 'order_update', 'language' => 'ar', 'params' => ['{{contact.first_name}}', 'x']]],
    ]], 'Status');
    $listingsAtLock = [];
    DB::listen(function (QueryExecuted $q) use (&$listingsAtLock, $fake): void {
        if (str_contains($q->sql, 'automations_runs') && str_contains($q->sql, 'for update')) {
            $listingsAtLock[] = $fake->templateListings;
        }
    });
    $before = $fake->templateListings;

    autoWrites($this->a['number'], '201044440002', 'status');

    expect(arfTexts($this->a['ws'], '201044440002'))->toBe(['order_update'])
        ->and($fake->templateListings - $before)->toBe(1) // asked once
        ->and($listingsAtLock)->not->toBeEmpty()
        ->and($listingsAtLock[0] - $before)->toBe(1); // already asked when the row was locked
});

it('lets "message received" answer when the keyword rule\'s run doesn\'t start, and only then', function (): void {
    autoLive($this->a['headers'], ['trigger' => ['type' => 'keyword', 'keywords' => ['price']], 'settings' => ['once_per_contact' => true],
        'steps' => [['id' => 'a', 'type' => 'send_text', 'text' => ['en' => 'Price answer']]]], 'Once');
    autoLive($this->a['headers'], ['trigger' => ['type' => 'message_received'], 'steps' => [['id' => 'b', 'type' => 'send_text', 'text' => ['en' => 'Hello']]]], 'Any');

    autoWrites($this->a['number'], '201044440003', 'price', 'wamid.F1'); // the keyword answers, "any" stays back
    expect(arfTexts($this->a['ws'], '201044440003'))->toBe(['Price answer']);

    autoWrites($this->a['number'], '201044440003', 'price', 'wamid.F2'); // once per customer: the keyword won't start
    expect(arfTexts($this->a['ws'], '201044440003'))->toBe(['Price answer', 'Hello']);

    autoWrites($this->a['number'], '201044440003', 'price', 'wamid.F2'); // redelivered: nothing more
    expect(arfTexts($this->a['ws'], '201044440003'))->toBe(['Price answer', 'Hello']);
});

it('tells the welcome message a keyword answers only when its run starts for that customer', function (): void {
    autoLive($this->a['headers'], ['trigger' => ['type' => 'keyword', 'keywords' => ['price']], 'settings' => ['once_per_contact' => true],
        'steps' => [['id' => 'a', 'type' => 'send_text', 'text' => ['en' => 'Price answer']]]], 'Once');
    autoWrites($this->a['number'], '201044440004', 'hello');
    $contact = (string) inWs($this->a['ws'], fn () => app(ContactDirectory::class)->idForPhone('201044440004'));
    $answers = fn (?string $c): bool => inWs($this->a['ws'], fn (): bool => app(InboundMatches::class)->answers($this->a['ws'], 'price?', $c));

    expect($answers($contact))->toBeTrue()->and($answers(null))->toBeTrue();
    autoWrites($this->a['number'], '201044440004', 'price');
    expect($answers($contact))->toBeTrue(); // its own answer, just started
    $this->travel(InboundMatches::RECENT_SECONDS + 5)->seconds();
    expect($answers($contact))->toBeFalse() // once per customer: it won't answer again
        ->and($answers(null))->toBeTrue(); // without the customer, as before

    // a blocked customer: no keyword answer
    inWs($this->a['ws'], fn () => DB::table('contacts_contacts')->where('id', $contact)->update(['blocked_at' => now()]));
    expect($answers($contact))->toBeFalse();
});

it('answers a keyword written with the Persian yeh and kaf', function (): void {
    autoLive($this->a['headers'], ['trigger' => ['type' => 'keyword', 'keywords' => ['كيف']],
        'steps' => [['id' => 'a', 'type' => 'send_text', 'text' => ['en' => 'How-to']]]], 'How');

    autoWrites($this->a['number'], '201044440005', 'کیف');
    expect(arfTexts($this->a['ws'], '201044440005'))->toBe(['How-to']);
});

it('reminds every cart when a batch boundary falls among carts updated at the same moment', function (): void {
    config(['trik.features.commerce' => 'all', 'trik.features.commerce_custom' => 'all', 'automations.scheduled_batch' => 2]);
    [, $key] = customStore($this->a);
    $id = autoLive($this->a['headers'], ['trigger' => ['type' => 'cart_abandoned', 'after_minutes' => 60], 'steps' => [
        ['id' => 'remind', 'type' => 'send_template', 'template' => ['name' => 'order_update', 'language' => 'ar', 'params' => ['{{contact.first_name}}', '{{cart.url}}']]],
    ]], 'Carts');
    storeApi($key, 'POST', 'carts', ['carts' => array_map(fn (int $i): array => ['external_id' => "cart-{$i}", 'phone' => "0102222001{$i}", 'name' => 'Mona Ali',
        'total' => 1000, 'items' => [['title' => 'Scarf', 'quantity' => 1]], 'recovery_url' => "https://shop.example/cart/{$i}"], [1, 2, 3, 4, 5])])->assertSuccessful();
    $same = now()->startOfSecond();
    inWs($this->a['ws'], fn () => DB::table('commerce_carts')->update(['source_updated_at' => $same])); // one moment for all five

    $this->travel(90)->minutes();
    foreach (range(1, 4) as $_) {
        autoTick($this->a['ws']);
    }

    expect(autoRuns($this->a['ws'], $id))->toHaveCount(5);
    expect(inWs($this->a['ws'], fn () => DB::table('automations_automations')->where('id', $id)->value('cursor_key')))->toContain('|');
});

it('masks customers\' names in run history and test runs for someone without contacts.contacts.view', function (): void {
    $id = autoLive($this->a['headers'], ['trigger' => ['type' => 'keyword', 'keywords' => ['price']], 'steps' => [
        ['id' => 'hi', 'type' => 'send_text', 'text' => ['ar' => 'أهلاً {{contact.first_name}}', 'en' => 'Hi {{contact.name}}']],
        ['id' => 'w', 'type' => 'wait', 'minutes' => 30],
    ]]);
    autoWrites($this->a['number'], '201044440006', 'price');
    $run = autoRuns($this->a['ws'], $id)[0];

    $role = inWs($this->a['ws'], fn () => CustomRole::query()->create(['name' => 'Automation builder', 'permissions' => ['automations.automations.view', 'automations.automations.manage']]));
    $user = User::factory()->create();
    WorkspaceMember::query()->create(['workspace_id' => $this->a['ws'], 'user_id' => $user->id, 'role' => WorkspaceRole::Custom, 'custom_role_id' => $role->id]);
    $builder = ['Authorization' => 'Bearer '.$user->createToken('t')->plainTextToken, 'X-Workspace-Id' => $this->a['ws']];

    expect(inboxAs($builder)->getJson("/v1/automations/{$id}/runs")->assertOk()->json('data.0.contact.name'))->toBe('M•••')
        ->and(inboxAs($builder)->getJson("/v1/automations/{$id}/runs/{$run->id}")->assertOk()->json('data.contact.name'))->toBe('M•••')
        ->and(inboxAs($builder)->postJson("/v1/automations/{$id}/test", ['contact_id' => $run->contact_id])->assertOk()->json('data.steps.0.detail.text'))->toBe('أهلاً M•••');

    // with the permission (the owner, a marketer): the name as it is
    $marketer = teammate($this->a['ws'], WorkspaceRole::Marketer);
    expect(inboxAs($marketer['headers'])->getJson("/v1/automations/{$id}/runs")->json('data.0.contact.name'))->toBe('Mona Ali')
        ->and(inboxAs($this->a['headers'])->postJson("/v1/automations/{$id}/test", ['contact_id' => $run->contact_id])->json('data.steps.0.detail.text'))->toBe('أهلاً Mona');
});
