<?php

declare(strict_types=1);

use App\Support\Realtime\Realtime;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\Queue;
use Modules\Addresses\Domain\Address;
use Modules\Identity\Infrastructure\Models\User;
use Modules\Orders\Application\OrderInput;
use Modules\Orders\Application\OrderItemInput;
use Modules\Orders\Application\RecordOrder;
use Modules\Orders\Domain\OrderSource;
use Modules\WhatsApp\Application\Jobs\SendOutgoingMessage;
use Modules\Workspaces\Application\CreateWorkspace;
use Modules\Workspaces\Domain\OrganizationRole;
use Modules\Workspaces\Domain\WorkspaceRole;
use Modules\Workspaces\Http\Middleware\ResolveOrganization;
use Modules\Workspaces\Infrastructure\Models\OrganizationMember;
use Modules\Workspaces\Infrastructure\Models\WorkspaceMember;

function orgReportAs(User $user, string $orgId): TestCase
{
    app('auth')->forgetGuards();
    app()->forgetScopedInstances();

    return test()->flushHeaders()->withHeaders(['Authorization' => 'Bearer '.$user->createToken('t')->plainTextToken, ResolveOrganization::HEADER => $orgId]);
}

function orgReportOrders(string $ws, int $count): void
{
    for ($i = 1; $i <= $count; $i++) {
        inWs($ws, fn () => app(RecordOrder::class)->handle(new OrderInput(OrderSource::Shopify, "{$ws}-{$i}", "#{$i}", '0101234567'.$i, 'Mona', new Address(raw: 'الدقي'), [new OrderItemInput('x', 1, 10000)], now())));
    }
}

beforeEach(function (): void {
    Queue::fake([SendOutgoingMessage::class]);
    app()->instance(Realtime::class, new RecordingRealtime);
    $this->owner = User::factory()->create();
    $this->a = app(CreateWorkspace::class)->forUser('Brand A', $this->owner->id);
    $this->b = app(CreateWorkspace::class)->forUser('Brand B', $this->owner->id);
    $this->org = $this->a->organizationId;
    orgReportOrders($this->a->id, 3);
    orgReportOrders($this->b->id, 2);
});

it("shows the organization's brands side by side, read-only (#372)", function (): void {
    $data = orgReportAs($this->owner, $this->org)->getJson('/v1/organization/reports/brands')->assertOk()->json('data');
    $brands = collect($data['brands'])->keyBy('name');
    expect($brands->keys()->sort()->values()->all())->toBe(['Brand A', 'Brand B'])
        ->and($brands['Brand A']['stages']['placed'])->toBe(3)
        ->and($brands['Brand B']['stages']['placed'])->toBe(2)
        ->and($data['totals']['stages']['placed'])->toBe(5)
        ->and($data['totals']['message_costs'])->toHaveKeys(['messages', 'billable', 'free', 'cost_micros'])
        ->and($data['hidden'])->toBe(0);

    $csv = orgReportAs($this->owner, $this->org)->get('/v1/organization/reports/brands.csv')->assertOk()->assertHeader('Content-Type', 'text/csv; charset=utf-8')->getContent();
    expect((string) $csv)->toContain('Brand A')->toContain('all');
    orgReportAs($this->owner, $this->org)->getJson('/v1/organization/reports/brands?from=2026-13-01')->assertUnprocessable();
});

it('shows a viewer only the brands where they may see reports', function (): void {
    // an organization admin who is an agent in A and an admin in B sees B only
    $admin = User::factory()->create();
    OrganizationMember::query()->create(['organization_id' => $this->org, 'user_id' => $admin->id, 'role' => OrganizationRole::Admin]);
    WorkspaceMember::query()->create(['workspace_id' => $this->a->id, 'user_id' => $admin->id, 'role' => WorkspaceRole::Agent]);
    WorkspaceMember::query()->create(['workspace_id' => $this->b->id, 'user_id' => $admin->id, 'role' => WorkspaceRole::Admin]);
    $data = orgReportAs($admin, $this->org)->getJson('/v1/organization/reports/brands')->assertOk()->json('data');
    expect(collect($data['brands'])->pluck('name')->all())->toBe(['Brand B'])->and($data['totals']['stages']['placed'])->toBe(2)->and($data['hidden'])->toBe(1);

    // members and billing contacts don't get the report; outsiders aren't in the organization
    $member = User::factory()->create();
    OrganizationMember::query()->create(['organization_id' => $this->org, 'user_id' => $member->id, 'role' => OrganizationRole::Member]);
    WorkspaceMember::query()->create(['workspace_id' => $this->a->id, 'user_id' => $member->id, 'role' => WorkspaceRole::Admin]);
    orgReportAs($member, $this->org)->getJson('/v1/organization/reports/brands')->assertForbidden();
    $outsider = User::factory()->create();
    app(CreateWorkspace::class)->forUser('Theirs', $outsider->id);
    orgReportAs($outsider, $this->org)->getJson('/v1/organization/reports/brands')->assertForbidden();
});
