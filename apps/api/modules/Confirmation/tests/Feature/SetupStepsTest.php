<?php

declare(strict_types=1);

use App\Support\Sharding\Catalog;
use Modules\Commerce\Domain\Platform;
use Modules\Commerce\Domain\StoreStatus;
use Modules\Commerce\Infrastructure\Models\Store;
use Modules\Confirmation\Application\SetupPerson;
use Modules\Confirmation\Application\SetupSteps;
use Modules\Orders\Infrastructure\Models\Order;
use Modules\WhatsApp\Application\ConnectNumber;
use Modules\WhatsApp\Application\Exceptions\ProviderRequestFailed;
use Modules\WhatsApp\Domain\Provider;
use Modules\WhatsApp\Domain\Template;
use Modules\WhatsApp\Infrastructure\Models\ManagedTemplate;
use Modules\WhatsApp\Infrastructure\Models\WhatsAppNumber;
use Modules\WhatsApp\Infrastructure\Providers\FakeWhatsApp;
use Modules\Workspaces\Domain\WorkspaceRole;

/* The setup checklist (GET /v1/workspace/setup): the one source of the seller's home page and of "Start a shop" in Trik HQ. */

beforeEach(function (): void {
    config(['trik.features.commerce' => 'all', 'trik.features.own_meta_app' => 'all']);
    $this->owner = ownerWithWorkspace('Laila Shop');
    $this->ws = $this->owner['workspace'];
});

/** @return array<string, string> */
function setupStates(?array $headers = null): array
{
    return array_column(inboxAs($headers ?? test()->owner['headers'])->getJson('/v1/workspace/setup')->assertOk()->json('data'), 'state', 'id');
}

/** @return array<string, mixed> one step as staff see it */
function setupFact(string $id, bool $askWhatsApp = false): array
{
    return array_column(inWs(test()->ws, fn (): array => app(SetupSteps::class)->forStaff(new SetupPerson(null, null), $askWhatsApp)), null, 'id')[$id];
}

function setupNumber(string $externalId = 'PNID-S1'): WhatsAppNumber
{
    return inWs(test()->ws, fn (): WhatsAppNumber => app(ConnectNumber::class)->handle(Provider::Fake, $externalId, ['api_key' => 'k']));
}

/** @return list<array<string, mixed>> a body and the three buttons of a confirmation */
function confirmComponents(int $buttons = 3): array
{
    return [['type' => 'BODY', 'text' => 'طلبك وصل'], ['type' => 'BUTTONS', 'buttons' => array_map(fn (int $i): array => ['type' => 'QUICK_REPLY', 'text' => "زرار {$i}"], range(1, $buttons))]];
}

function setupTemplate(WhatsAppNumber $number, string $status, array $extra = []): void
{
    inWs(test()->ws, fn () => ManagedTemplate::query()->create(['number_id' => $number->id, 'name' => 'order_confirmation_'.str()->lower(str()->random(5)), 'language' => 'ar', 'category' => 'utility',
        'status' => $status, 'components' => confirmComponents(), 'submitted_at' => now()->subDay(), 'status_changed_at' => now()->subHours(3), ...$extra]));
}

it('starts with the email done and the rest to do, only the last two optional', function (): void {
    $steps = inboxAs($this->owner['headers'])->getJson('/v1/workspace/setup')->assertOk()->assertHeader('Cache-Control', 'no-cache, private')->json('data');
    expect(array_column($steps, 'state', 'id'))->toBe(['email' => 'done', 'whatsapp' => 'todo', 'template' => 'todo', 'store' => 'todo', 'confirmation' => 'todo', 'first_order' => 'todo', 'team' => 'todo', 'two_factor' => 'todo'])
        ->and(array_column(array_filter($steps, fn (array $s): bool => $s['optional']), 'id'))->toBe(['team', 'two_factor'])
        ->and(array_keys($steps[0]))->toBe(['id', 'optional', 'state']); // a seller is told nothing more here
});

it('follows what the shop really has, to the first confirmed order', function (): void {
    $number = setupNumber();
    setupTemplate($number, 'approved');
    inWs($this->ws, function (): void {
        Store::query()->create(['platform' => Platform::EasyOrders, 'shop_domain' => 'laila.example.test', 'scopes' => '', 'status' => StoreStatus::Active, 'installed_at' => now(), 'backfill' => ['status' => 'done']]);
        Order::factory()->create();
    });
    expect(setupStates())->toMatchArray(['whatsapp' => 'done', 'template' => 'done', 'store' => 'done', 'confirmation' => 'todo', 'first_order' => 'todo']);

    inboxAs($this->owner['headers'])->putJson('/v1/confirmation/settings', ['enabled' => true, 'template_name' => 'order_confirmation'])->assertOk();
    inWs($this->ws, fn () => Order::factory()->confirmed()->create());
    teammate($this->ws, WorkspaceRole::Agent);
    expect(setupStates())->toMatchArray(['confirmation' => 'done', 'first_order' => 'done', 'team' => 'done']);
});

it('leaves the store out where the store connection is off, and is done with it for a shop without one', function (): void {
    inboxAs($this->owner['headers'])->patchJson('/v1/workspace/settings', ['without_store' => true])->assertOk();
    expect(setupStates()['store'])->toBe('done')->and(setupFact('store')['note'])->toBe('without_store');
    config(['trik.features.commerce' => 'none']);
    expect(setupStates()['store'])->toBe('off')->and(setupFact('store')['waits_for'])->toBe('features');
});

it('remembers since when the confirmation is on, not since the last change of its settings', function (): void {
    $save = fn (array $body) => inboxAs($this->owner['headers'])->putJson('/v1/confirmation/settings', $body)->assertOk();
    $this->travelTo('2026-12-20 10:00:00');
    $save(['template_name' => 'order_confirmation']);
    expect(setupFact('confirmation'))->toMatchArray(['state' => 'todo', 'at' => null]);
    $this->travelTo('2026-12-23 10:00:00');
    $save(['enabled' => true]);
    $this->travelTo('2026-12-25 10:00:00');
    $save(['enabled' => true, 'max_reminders' => 2]);
    expect(setupFact('confirmation'))->toMatchArray(['state' => 'done', 'at' => '2026-12-23T10:00:00+00:00']);
    $save(['enabled' => false]);
    expect(setupFact('confirmation'))->toMatchArray(['state' => 'todo', 'at' => null]);
});

describe('the first confirmation message', function (): void {
    beforeEach(function (): void {
        $this->number = setupNumber();
        $this->fake = app(FakeWhatsApp::class);
        $this->fake->templates = [];
    });

    it('is approved, in review or refused as WhatsApp said, with the day', function (string $status, string $state, ?string $note, string $at): void {
        setupTemplate($this->number, $status);
        $step = setupFact('template');
        expect($step)->toMatchArray(['state' => $state, 'note' => $note])
            ->and(abs(strtotime((string) $step['at']) - ($at === 'sent' ? now()->subDay() : now()->subHours(3))->getTimestamp()))->toBeLessThan(5);
    })->with([['approved', 'done', null, 'decided'], ['pending', 'pending', null, 'sent'], ['in_appeal', 'pending', null, 'sent'], ['rejected', 'todo', 'rejected', 'decided']]);

    it('knows a message made in Meta\'s own pages, and asks WhatsApp once for it', function (): void {
        $this->fake->templates = ['theirs' => new Template('theirs', 'ar', 'APPROVED', 'UTILITY', confirmComponents())];
        expect(setupStates()['template'])->toBe('done')->and(setupStates()['template'])->toBe('done')
            ->and($this->fake->templateListings)->toBe(1)
            ->and($this->fake->templateDeadlines[0])->toBeLessThanOrEqual(5);
    });

    it('asks WhatsApp for the shop itself, and for staff only when somebody presses for it', function (): void {
        $this->fake->templates = ['theirs' => new Template('theirs', 'ar', 'APPROVED', 'UTILITY', confirmComponents())];
        expect(setupFact('template'))->toMatchArray(['state' => 'unknown', 'note' => 'not_asked'])
            ->and($this->fake->templateListings)->toBe(0)
            ->and(setupFact('template', true))->toMatchArray(['state' => 'done', 'note' => null])
            ->and($this->fake->templateListings)->toBe(1);
        // known from then on, long after the list is too old for a send
        $this->travel(2)->days();
        expect(setupFact('template'))->toMatchArray(['state' => 'done'])->and($this->fake->templateListings)->toBe(1);
        $this->travel(40)->days();
        expect(setupFact('template'))->toMatchArray(['state' => 'unknown', 'note' => 'not_asked']);
    });

    it('says what Trik tracks without asking, for staff', function (): void {
        setupTemplate($this->number, 'pending');
        expect(setupFact('template')['state'])->toBe('pending')->and($this->fake->templateListings)->toBe(0);
    });

    it('leaves a WhatsApp that doesn\'t answer alone for a minute, however often the page is opened', function (): void {
        $this->fake->templatesFailure = new ProviderRequestFailed('down', retryable: true);
        foreach (range(1, 4) as $_) {
            expect(setupStates()['template'])->toBe('unknown');
        }
        expect(setupFact('template', true))->toMatchArray(['state' => 'unknown', 'note' => null])->and($this->fake->templateListings)->toBe(1);
        $this->fake->templatesFailure = null;
        $this->fake->templates = ['theirs' => new Template('theirs', 'ar', 'APPROVED', 'UTILITY', confirmComponents())];
        $this->travel(61)->seconds();
        expect(setupStates()['template'])->toBe('done')->and($this->fake->templateListings)->toBe(2);
    });

    it('never counts a message that can\'t ask for a confirmation, unless the shop chose it', function (): void {
        $this->fake->templates = ['hello_world' => new Template('hello_world', 'en_US', 'APPROVED', 'UTILITY', [['type' => 'BODY', 'text' => 'Hello']]),
            'code' => new Template('code', 'ar', 'APPROVED', 'AUTHENTICATION', confirmComponents()), 'two' => new Template('two', 'ar', 'APPROVED', 'UTILITY', confirmComponents(2))];
        setupTemplate($this->number, 'draft');
        expect(setupStates()['template'])->toBe('todo');
        inboxAs($this->owner['headers'])->putJson('/v1/confirmation/settings', ['template_name' => 'two'])->assertOk();
        expect(setupStates()['template'])->toBe('done');
    });

    it('says it doesn\'t know when WhatsApp doesn\'t answer, and the page still opens', function (): void {
        $this->fake->templatesFailure = new ProviderRequestFailed('down', retryable: true);
        expect(setupStates())->toMatchArray(['whatsapp' => 'done', 'template' => 'unknown', 'confirmation' => 'todo']);
        // what Trik tracks itself needs no answer
        setupTemplate($this->number, 'approved');
        expect(setupStates()['template'])->toBe('done');
    });

    it('is not answered by a number that was disconnected', function (): void {
        setupTemplate($this->number, 'approved');
        inWs($this->ws, fn () => WhatsAppNumber::query()->whereKey($this->number->id)->update(['status' => 'disconnected']));
        expect(setupStates())->toMatchArray(['whatsapp' => 'todo', 'template' => 'todo']);
    });
});

it('waits for the people who were invited, until one joins', function (): void {
    inboxAs([...$this->owner['headers'], 'Idempotency-Key' => 'inv-1'])->postJson('/v1/workspace/invitations', ['email' => 'nour@example.test', 'role' => 'agent'])->assertCreated();
    expect(setupStates()['team'])->toBe('pending')->and(setupFact('team'))->toMatchArray(['state' => 'pending', 'count' => 1])->and(setupFact('team')['at'])->not->toBeNull();
    teammate($this->ws, WorkspaceRole::Agent);
    expect(setupFact('team'))->toMatchArray(['state' => 'done', 'count' => 2]);
});

it('tells a member only what their role may see, and an unconfirmed person to confirm first', function (): void {
    $marketer = teammate($this->ws, WorkspaceRole::Marketer);
    $may = fn (string $permission): bool => in_array($permission, WorkspaceRole::Marketer->grants(), true) || WorkspaceRole::Marketer->grants() === ['*'];
    $states = setupStates($marketer['headers']);
    foreach (['whatsapp' => 'whatsapp.numbers.view', 'store' => 'commerce.stores.view', 'confirmation' => 'confirmation.settings.view', 'first_order' => 'orders.orders.view', 'team' => 'workspace.members.view'] as $id => $permission) {
        expect($states[$id] === 'no_access')->toBe(! $may($permission), $id);
    }
    expect($states)->toContain('no_access');

    Catalog::table('users')->where('id', $this->owner['user']->id)->update(['email_verified_at' => null]);
    expect(setupStates())->toBe(['email' => 'todo', 'whatsapp' => 'needs_email', 'template' => 'needs_email', 'store' => 'needs_email', 'confirmation' => 'needs_email', 'first_order' => 'needs_email', 'team' => 'done', 'two_factor' => 'todo']);
});

it('is a member\'s only, of their own workspace', function (): void {
    $other = ownerWithWorkspace('Another');
    inboxAs(['Authorization' => $other['headers']['Authorization'], 'X-Workspace-Id' => $this->ws])->getJson('/v1/workspace/setup')->assertForbidden();
    test()->flushHeaders();
    app('auth')->forgetGuards();
    test()->getJson('/v1/workspace/setup')->assertUnauthorized();
});
