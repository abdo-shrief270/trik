<?php

declare(strict_types=1);

use App\Support\Sharding\Catalog;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Modules\Billing\Infrastructure\Notifications\BillingNotice;
use Modules\Identity\Infrastructure\Models\User;
use Modules\Workspaces\Application\CreateWorkspace;
use Modules\Workspaces\Domain\OrganizationRole;
use Modules\Workspaces\Http\Middleware\ResolveOrganization;
use Modules\Workspaces\Infrastructure\Models\OrganizationMember;
use Modules\Workspaces\Infrastructure\Models\Workspace;

require_once __DIR__.'/../BillingHelpers.php';

/* The organization's billing page and contact (#371): plans stay per workspace. */

function billOrg(User $user, string $org, string $method, string $path, array $body = []): TestResponse
{
    app('auth')->forgetGuards();
    app()->forgetScopedInstances();

    return test()->flushHeaders()->withHeaders(['Authorization' => 'Bearer '.$user->createToken('t')->plainTextToken, ResolveOrganization::HEADER => $org])
        ->json($method, $path, $body);
}

beforeEach(function (): void {
    Notification::fake();
    config(['trik.features.billing' => 'all']);
    $this->seller = ownerWithWorkspace('Brand A');
    $this->a = $this->seller['workspace'];
    $this->owner = $this->seller['user'];
    $this->org = (string) Catalog::table('workspaces')->where('id', $this->a)->value('organization_id');
    $this->b = app(CreateWorkspace::class)->forUser('Brand B', $this->owner->id, $this->org)->id;
    $this->billing = User::factory()->create();
    OrganizationMember::query()->create(['organization_id' => $this->org, 'user_id' => $this->billing->id, 'role' => OrganizationRole::Billing]);
    $this->member = User::factory()->create();
    OrganizationMember::query()->create(['organization_id' => $this->org, 'user_id' => $this->member->id, 'role' => OrganizationRole::Member]);
    inboxAs($this->seller['headers'])->getJson('/v1/billing/subscription')->assertOk();
    billOrder($this->a, 'A1');
});

it('shows the billing role every workspace\'s plan, usage and invoices, without being in any of them', function (): void {
    $r = billPost($this->seller['headers'], '/v1/billing/subscription', ['plan' => 'starter', 'start_now' => true])->assertOk()->json('data');

    $page = billOrg($this->billing, $this->org, 'GET', '/v1/organization/billing')->assertOk()->json('data');
    expect(array_column(array_column($page['workspaces'], 'workspace'), 'name'))->toBe(['Brand A', 'Brand B'])
        ->and($page['workspaces'][0])->toMatchArray(['status' => 'trialing', 'plan' => 'starter', 'access' => 'full', 'amount_due' => 49_900, 'usage' => ['used' => 1, 'included' => 100]])
        ->and($page['workspaces'][1])->toMatchArray(['status' => null, 'amount_due' => 0, 'usage' => null])
        ->and($page['contact'])->toBeNull();

    $invoices = billOrg($this->billing, $this->org, 'GET', '/v1/organization/billing/invoices')->assertOk()->json('data');
    expect($invoices)->toHaveCount(1)->and($invoices[0]['workspace'])->toBe(['id' => $this->a, 'name' => 'Brand A']);
    billOrg($this->billing, $this->org, 'GET', "/v1/organization/billing/invoices/{$r['invoice']['id']}/html")->assertOk();

    // the billing role still can't read the workspace's own data
    app('auth')->forgetGuards();
    test()->flushHeaders()->withHeaders(['Authorization' => 'Bearer '.$this->billing->createToken('t')->plainTextToken, 'X-Workspace-Id' => $this->a])
        ->getJson('/v1/billing/invoices')->assertForbidden();
});

it('keeps it to owners and the billing role, and to the organization\'s own invoices', function (): void {
    billOrg($this->member, $this->org, 'GET', '/v1/organization/billing')->assertForbidden();
    billOrg($this->member, $this->org, 'PUT', '/v1/organization/billing/contact', ['email' => 'x@example.com'])->assertForbidden();
    billOrg($this->owner, $this->org, 'GET', '/v1/organization/billing')->assertOk();

    $stranger = ownerWithWorkspace('Elsewhere');
    $r = billPost($stranger['headers'], '/v1/billing/subscription', ['plan' => 'starter', 'start_now' => true])->assertOk()->json('data');
    $strangerOrg = (string) Catalog::table('workspaces')->where('id', $stranger['workspace'])->value('organization_id');
    billOrg($this->billing, $this->org, 'GET', "/v1/organization/billing/invoices/{$r['invoice']['id']}/html")->assertNotFound();
    expect(billOrg($this->billing, $this->org, 'GET', '/v1/organization/billing/invoices')->json('data'))->toBe([]);
    billOrg($this->billing, $strangerOrg, 'GET', '/v1/organization/billing')->assertForbidden();
});

it('keeps a billing contact that later invoices print and money emails reach', function (): void {
    billOrg($this->billing, $this->org, 'PUT', '/v1/organization/billing/contact', ['email' => 'bad'])->assertUnprocessable();
    billOrg($this->billing, $this->org, 'PUT', '/v1/organization/billing/contact', ['email' => 'Accounts@Brand.example', 'company_name' => 'Brand LLC <b>', 'tax_id' => '123-456-789'])
        ->assertOk()->assertJsonPath('data.email', 'accounts@brand.example')->assertJsonPath('data.tax_id', '123-456-789');
    expect(Catalog::table('workspaces_organization_audit_events')->where('organization_id', $this->org)->where('action', 'billing.contact_changed')->count())->toBe(1);

    $r = billPost($this->seller['headers'], '/v1/billing/subscription', ['plan' => 'starter', 'start_now' => true])->assertOk()->json('data');
    expect($r['invoice']['billing_contact'])->toMatchArray(['email' => 'accounts@brand.example', 'company_name' => 'Brand LLC <b>']);
    $html = inboxAs($this->seller['headers'])->get("/v1/billing/invoices/{$r['invoice']['id']}/html")->getContent();
    expect($html)->toContain('Brand LLC &lt;b&gt;')->toContain('123-456-789');

    billPost($this->seller['headers'], "/v1/billing/payments/{$r['checkout']['payment_id']}/fake-complete", ['outcome' => 'paid'])->assertOk();
    Notification::assertSentOnDemand(BillingNotice::class, fn (BillingNotice $n, array $channels, object $notifiable): bool => $n->kind === 'payment_received' && $notifiable->routes['mail'] === 'accounts@brand.example');
});

it('lists workspaces created in the same second in a fixed order (by id)', function (): void {
    // written last with the lowest id: without the id in the order, Postgres returns it last (or anywhere)
    // on its organization's shard, like the others (the two-shard job places them on shard 2; read together they must share one)
    $shard = (int) Catalog::table('workspaces')->where('id', $this->a)->value('shard');
    $first = Workspace::query()->forceCreate(['id' => '00000000-0000-7000-8000-000000000001', 'name' => 'Brand C', 'slug' => 'brand-c-tie', 'organization_id' => $this->org, 'shard' => $shard])->id;
    Catalog::table('workspaces')->where('organization_id', $this->org)->update(['created_at' => '2026-12-01 10:00:00']);

    $billing = billOrg($this->billing, $this->org, 'GET', '/v1/organization/billing')->assertOk()->json('data.workspaces');
    $names = billOrg($this->owner, $this->org, 'GET', '/v1/organization/workspaces')->assertOk()->json('data');
    expect(array_column(array_column($billing, 'workspace'), 'id'))->toBe([$first, $this->a, $this->b])
        ->and(array_column($names, 'id'))->toBe([$first, $this->a, $this->b]);
});
