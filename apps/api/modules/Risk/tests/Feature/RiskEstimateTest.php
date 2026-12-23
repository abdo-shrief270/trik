<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Queue;
use Modules\Orders\Application\RecordOrder;
use Modules\Risk\Infrastructure\Models\RiskAssessment;
use Modules\WhatsApp\Application\Jobs\SendOutgoingMessage;
use Modules\Workspaces\Domain\WorkspaceRole;
use Modules\Workspaces\Infrastructure\Models\CustomRole;
use Modules\Workspaces\Infrastructure\Models\WorkspaceMember;

/* The new-order form's refusal risk (W7): before the order exists, nothing stored. */
beforeEach(function (): void {
    config(['trik.features.risk' => 'all']);
    Queue::fake([SendOutgoingMessage::class]);
    $this->owner = ownerWithWorkspace('Estimate Store');
    $this->ws = $this->owner['workspace'];
});

it('estimates a new customer\'s risk with the seller\'s rules, and stores nothing', function (): void {
    $res = inboxAs($this->owner['headers'])->postJson('/v1/risk/estimate', ['phone' => '01012345678', 'total' => 95000])->assertOk()
        ->assertJsonPath('data.estimate', true)->assertJsonPath('data.history.orders', 0);
    expect(collect($res->json('data.reasons'))->pluck('code')->all())->toContain('baseline', 'first_order')
        ->and($res->json('data.threshold'))->toBeInt()->and($res->json('data.flagged'))->toBe($res->json('data.score') >= $res->json('data.threshold'));

    // prepaid keeps less of the score; an address the courier can't use adds to it
    $prepaid = inboxAs($this->owner['headers'])->postJson('/v1/risk/estimate', ['phone' => '01012345678', 'total' => 95000, 'payment_method' => 'prepaid'])->json('data.score');
    expect($prepaid)->toBeLessThanOrEqual($res->json('data.score'));
    $vague = inboxAs($this->owner['headers'])->postJson('/v1/risk/estimate', ['phone' => '01012345678', 'total' => 95000, 'address' => ['raw' => 'x']])->assertOk();
    expect(collect($vague->json('data.reasons'))->pluck('code')->all())->toContain('address_incomplete');
    expect(inWs($this->ws, fn () => RiskAssessment::query()->count()))->toBe(0);
});

it('counts the customer\'s own history with this seller only', function (): void {
    inWs($this->ws, fn () => app(RecordOrder::class)->handle(powerupOrder('E-1', '01012345678')));
    inboxAs($this->owner['headers'])->postJson('/v1/risk/estimate', ['phone' => '+20 10 1234 5678', 'total' => 1000])->assertOk()->assertJsonPath('data.history.orders', 1);

    $other = ownerWithWorkspace('Other');
    inboxAs($other['headers'])->postJson('/v1/risk/estimate', ['phone' => '01012345678', 'total' => 1000])->assertOk()->assertJsonPath('data.history.orders', 0);
});

it('validates, and needs the permission to create orders and the risk feature', function (): void {
    inboxAs($this->owner['headers'])->postJson('/v1/risk/estimate', ['phone' => 'abc', 'total' => 1000])->assertUnprocessable()->assertJsonValidationErrors('phone');
    inboxAs($this->owner['headers'])->postJson('/v1/risk/estimate', ['phone' => '01012345678', 'total' => -1])->assertUnprocessable();
    $marketer = teammate($this->ws, WorkspaceRole::Marketer);
    inboxAs($marketer['headers'])->postJson('/v1/risk/estimate', ['phone' => '01012345678', 'total' => 1000])->assertForbidden();
    // a role that creates orders but sees masked phones: the estimate would tell which numbers are customers (#85)
    $role = inWs($this->ws, fn () => CustomRole::query()->create(['name' => 'Order taker', 'permissions' => ['orders.orders.create', 'orders.orders.view']]));
    $masked = teammate($this->ws, WorkspaceRole::Custom);
    WorkspaceMember::query()->where('user_id', $masked['user']->id)->update(['custom_role_id' => $role->id]);
    inboxAs($masked['headers'])->postJson('/v1/risk/estimate', ['phone' => '01012345678', 'total' => 1000])->assertForbidden()->assertJsonPath('code', 'pii-required');
    inboxAs(teammate($this->ws, WorkspaceRole::Agent)['headers'])->postJson('/v1/risk/estimate', ['phone' => '01012345678', 'total' => 1000])->assertOk();
    config(['trik.features.risk' => 'none']);
    inboxAs($this->owner['headers'])->postJson('/v1/risk/estimate', ['phone' => '01012345678', 'total' => 1000])->assertNotFound();
});
