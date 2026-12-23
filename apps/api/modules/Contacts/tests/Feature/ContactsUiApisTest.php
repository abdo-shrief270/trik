<?php

declare(strict_types=1);

use App\Support\Realtime\Realtime;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Modules\Contacts\Application\ContactDirectory;
use Modules\Contacts\Infrastructure\Models\Contact;
use Modules\WhatsApp\Application\Jobs\SendOutgoingMessage;
use Modules\Workspaces\Domain\WorkspaceRole;

/*
 * The customers screens' APIs (W10, W11, W33): add a customer, filter by tag and see the tags, save the list's filters
 * as a segment, and the workspace's consent at a glance.
 */
beforeEach(function (): void {
    config(['trik.features.campaigns' => 'all', 'trik.features.crm' => 'all']);
    Queue::fake([SendOutgoingMessage::class]);
    app()->instance(Realtime::class, new RecordingRealtime);
});

function cuiCreate(array $headers, array $body): TestResponse
{
    return inboxAs([...$headers, 'Idempotency-Key' => 'c-'.Str::uuid()])->postJson('/v1/contacts', $body);
}

it('adds a customer by phone, once, for people who see phones and may edit customers', function (): void {
    $owner = ownerWithWorkspace('Add Store');
    $res = cuiCreate($owner['headers'], ['phone' => '010 1234 5678', 'name' => 'Mona Adel', 'email' => 'Mona@Example.com'])->assertCreated()
        ->assertJsonPath('data.name', 'Mona Adel')->assertJsonPath('data.phone', '201012345678')->assertJsonPath('data.email', 'mona@example.com');
    $id = (string) $res->json('data.id');

    // the same number again: 409 with the existing id
    cuiCreate($owner['headers'], ['phone' => '+201012345678'])->assertConflict()->assertJsonPath('code', 'contact-exists')->assertJsonPath('contact_id', $id);
    cuiCreate($owner['headers'], ['phone' => 'abc'])->assertUnprocessable()->assertJsonValidationErrors('phone');
    cuiCreate($owner['headers'], [])->assertUnprocessable();
    inboxAs($owner['headers'])->postJson('/v1/contacts', ['phone' => '01099999999'])->assertStatus(400); // the idempotency key is required

    // a marketer sees customers but may not add them; without contacts.pii.view the answer would say who is a customer
    $marketer = teammate($owner['workspace'], WorkspaceRole::Marketer);
    cuiCreate($marketer['headers'], ['phone' => '01011111111'])->assertForbidden();
    $agent = teammate($owner['workspace'], WorkspaceRole::Agent);
    cuiCreate($agent['headers'], ['phone' => '01022222222'])->assertCreated();

    // another workspace: its own customers, the same number is new there
    $other = ownerWithWorkspace('Other Store');
    cuiCreate($other['headers'], ['phone' => '01012345678'])->assertCreated();
    expect(inWs($owner['workspace'], fn () => Contact::query()->count()))->toBe(2)
        ->and(inWs($other['workspace'], fn () => Contact::query()->count()))->toBe(1);
});

it('filters the customers by an inbox tag and shows each one\'s tags', function (): void {
    $box = inboxWithConversation('Tag Store');
    $tag = inboxAs($box['headers'])->postJson('/v1/inbox/tags', ['name' => 'VIP', 'color' => 'blue'])->assertCreated()->json('data.id');
    inboxAs($box['headers'])->patchJson("/v1/inbox/conversations/{$box['conversation']}", ['tag_ids' => [$tag]])->assertOk();
    inWs($box['workspace'], fn () => app(ContactDirectory::class)->resolve(['201099999999' => 'Untagged']));

    $all = inboxAs($box['headers'])->getJson('/v1/contacts')->assertOk()->json('data');
    expect($all)->toHaveCount(2);
    $tagged = inboxAs($box['headers'])->getJson("/v1/contacts?tag={$tag}")->assertOk()->json('data');
    expect($tagged)->toHaveCount(1)->and($tagged[0]['tag_ids'])->toBe([$tag]);
    inboxAs($box['headers'])->getJson('/v1/contacts?tag='.Str::uuid())->assertOk()->assertJsonCount(0, 'data');
    inboxAs($box['headers'])->getJson('/v1/contacts?tag=nope')->assertUnprocessable();

    // another workspace's tag id finds nothing here
    $other = inboxWithConversation('Other Tag Store', '201055555555');
    $theirs = inboxAs($other['headers'])->postJson('/v1/inbox/tags', ['name' => 'VIP', 'color' => 'blue'])->json('data.id');
    inboxAs($other['headers'])->patchJson("/v1/inbox/conversations/{$other['conversation']}", ['tag_ids' => [$theirs]])->assertOk();
    inboxAs($box['headers'])->getJson("/v1/contacts?tag={$theirs}")->assertOk()->assertJsonCount(0, 'data');
});

it('saves the list\'s filters as a segment that matches the same customers', function (): void {
    $box = inboxWithConversation('Segment Store');
    $tag = inboxAs($box['headers'])->postJson('/v1/inbox/tags', ['name' => 'Follow up', 'color' => 'blue'])->json('data.id');
    inboxAs($box['headers'])->patchJson("/v1/inbox/conversations/{$box['conversation']}", ['tag_ids' => [$tag]])->assertOk();
    inWs($box['workspace'], fn () => app(ContactDirectory::class)->resolve(['201099999999' => 'Other']));

    $seg = inboxAs([...$box['headers'], 'Idempotency-Key' => 's-'.Str::uuid()])->postJson('/v1/crm/segments', ['name' => 'Tagged, not blocked', 'filters' => ['tag' => $tag, 'blocked' => false]])
        ->assertCreated()->assertJsonPath('data.definition.match', 'all')->json('data');
    expect(collect($seg['definition']['rules'])->pluck('field')->all())->toEqualCanonicalizing(['tag', 'blocked']);
    inboxAs($box['headers'])->getJson("/v1/crm/segments/{$seg['id']}/contacts")->assertOk()->assertJsonCount(1, 'data');

    inboxAs([...$box['headers'], 'Idempotency-Key' => 's-'.Str::uuid()])->postJson('/v1/crm/segments', ['name' => 'Bad', 'filters' => ['q' => 'mona']])->assertUnprocessable();
    inboxAs([...$box['headers'], 'Idempotency-Key' => 's-'.Str::uuid()])->postJson('/v1/crm/segments', ['name' => 'Bad', 'filters' => ['tier' => 'gold']])->assertUnprocessable();
    $agent = teammate($box['workspace'], WorkspaceRole::Agent);
    inboxAs([...$agent['headers'], 'Idempotency-Key' => 's-'.Str::uuid()])->postJson('/v1/crm/segments', ['name' => 'No', 'filters' => ['tag' => $tag]])->assertForbidden();
});

it('sums up the workspace\'s consent and the latest changes, masked for people without phones', function (): void {
    $owner = ownerWithWorkspace('Consent Store');
    // by phone: resolve() promises the ids, not their order
    ['201011111111' => $a, '201022222222' => $b] = inWs($owner['workspace'], fn (): array => app(ContactDirectory::class)->resolve(['201011111111' => 'Aya', '201022222222' => 'Basma']));
    inWs($owner['workspace'], fn () => app(ContactDirectory::class)->resolve(['201033333333' => 'Carma']));
    inboxAs($owner['headers'])->putJson("/v1/contacts/{$a}/consent", ['purpose' => 'marketing', 'status' => 'granted', 'attested' => true])->assertOk();
    inboxAs($owner['headers'])->putJson("/v1/contacts/{$b}/consent", ['purpose' => 'marketing', 'status' => 'granted', 'attested' => true])->assertOk();
    inboxAs($owner['headers'])->putJson("/v1/contacts/{$b}/consent", ['purpose' => 'marketing', 'status' => 'revoked'])->assertOk();

    $res = inboxAs($owner['headers'])->getJson('/v1/contacts/consent/summary')->assertOk()->assertJsonPath('data.total_contacts', 3);
    expect(collect($res->json('data.purposes'))->firstWhere('purpose', 'marketing'))->toBe(['purpose' => 'marketing', 'granted' => 1, 'revoked' => 1, 'unknown' => 1])
        ->and(collect($res->json('data.recent'))->firstWhere('status', 'revoked')['contact']['phone'])->toBe('201022222222')
        ->and($res->json('data.recent'))->toHaveCount(3);

    $reader = teammate($owner['workspace'], WorkspaceRole::Marketer); // consent, no phones
    expect(inboxAs($reader['headers'])->getJson('/v1/contacts/consent/summary')->assertOk()->json('data.recent.*.contact.phone'))->not->toContain('201022222222', '201011111111');
    $confirmer = teammate($owner['workspace'], WorkspaceRole::ConfirmationAgent);
    inboxAs($confirmer['headers'])->getJson('/v1/contacts/consent/summary')->assertForbidden();
    $other = ownerWithWorkspace('Other');
    inboxAs($other['headers'])->getJson('/v1/contacts/consent/summary')->assertOk()->assertJsonPath('data.total_contacts', 0)->assertJsonCount(0, 'data.recent');
    config(['trik.features.campaigns' => 'none']);
    inboxAs($owner['headers'])->getJson('/v1/contacts/consent/summary')->assertNotFound();
});
