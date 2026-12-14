<?php

declare(strict_types=1);

use App\Support\Sharding\Catalog;
use App\Support\Sharding\ShardDirectory;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Modules\Identity\Domain\Totp;
use Modules\Platform\Application\Demo\DemoDataset;
use Modules\Platform\Application\Demo\DemoGuard;
use Modules\Workspaces\Application\SandboxWorkspaces;

/*
 * `trik:demo` (and `make demo`): the demo organisation with two lab workspaces, ~150 orders, an inbox, consents,
 * campaigns, a ticket and an HQ login. Re-run safe, refuses production, sends nothing.
 */

function demoOrganizations(): int
{
    return Catalog::table('workspaces_organizations')->where('name', DemoDataset::ORGANIZATION)->count();
}

/** @return array<string, array<string, mixed>> the demo workspaces' numbers, by name */
function demoCounts(): array
{
    $out = [];
    $orgId = (string) Catalog::table('workspaces_organizations')->where('name', DemoDataset::ORGANIZATION)->value('id');
    foreach (Catalog::table('workspaces')->where('organization_id', $orgId)->get(['id', 'name', 'sandbox']) as $workspace) {
        $out[(string) $workspace->name] = app(TenantContext::class)->run((string) $workspace->id, fn (): array => [
            'id' => (string) $workspace->id,
            'sandbox' => (bool) $workspace->sandbox,
            'shard' => app(ShardDirectory::class)->of((string) $workspace->id),
            'orders' => DB::table('orders_orders')->count(),
            'statuses' => DB::table('orders_orders')->distinct()->pluck('status')->sort()->values()->all(),
            'stages' => DB::table('orders_orders')->distinct()->pluck('stage')->sort()->values()->all(),
            'risk' => DB::table('risk_assessments')->selectRaw('count(*) filter (where score < 35) as low, count(*) filter (where score between 35 and 69) as medium, count(*) filter (where score >= 70) as high')->first(),
            'low_confidence' => DB::table('orders_orders')->where('address_confidence', '<', 60)->count(),
            'governorates' => DB::table('orders_orders')->whereNotNull(DB::raw("address->>'governorate'"))->distinct()->count(DB::raw("address->>'governorate'")),
            'items' => DB::table('orders_items')->count(),
            'timeline' => DB::table('orders_events')->count(),
            'runs' => DB::table('confirmation_runs')->count(),
            'contacts' => DB::table('contacts_contacts')->count(),
            'conversations' => DB::table('inbox_conversations')->count(),
            'messages' => DB::table('whatsapp_messages')->count(),
            'numbers' => DB::table('whatsapp_numbers')->pluck('provider')->all(),
            'stores' => DB::table('commerce_stores')->count(),
            'campaigns' => DB::table('campaigns_campaigns')->orderBy('status')->pluck('status')->all(),
            'sends' => DB::table('whatsapp_broadcast_sends')->count(),
            'stop' => DB::table('contacts_consents')->where('source', 'stop_word')->count(),
            'confirmation' => (bool) DB::table('confirmation_settings')->value('enabled'),
        ]);
    }

    return $out;
}

it('creates the demo organisation: two lab workspaces, 150 orders in every state and risk level, inbox, consents, campaigns', function (): void {
    Mail::fake();

    expect(Artisan::call('trik:demo'))->toBe(0);
    $output = Artisan::output();

    $counts = demoCounts();
    expect($counts)->toHaveCount(2)->and(array_keys($counts))->toContain('Nile Electronics');
    $fashion = collect($counts)->first(fn (array $c, string $name): bool => str_contains($name, 'Layla'));
    $electronics = $counts['Nile Electronics'];

    expect($fashion['orders'])->toBe(90)->and($electronics['orders'])->toBe(60);
    foreach ([$fashion, $electronics] as $w) {
        expect($w['sandbox'])->toBeTrue()                       // lab workspaces: the lab provider only, nothing is sent
            ->and($w['numbers'])->toBe(['lab'])
            ->and($w['stores'])->toBe(1)
            ->and($w['statuses'])->toBe(['awaiting_deposit', 'cancelled', 'confirmed', 'confirming', 'delivered', 'new', 'ready_to_ship', 'returned', 'shipped'])
            ->and($w['stages'])->toBe(['awaiting_customer', 'cancelled', 'confirmed', 'needs_call', 'new'])
            ->and((int) $w['risk']->low)->toBeGreaterThan(0)->and((int) $w['risk']->medium)->toBeGreaterThan(0)->and((int) $w['risk']->high)->toBeGreaterThan(0)
            ->and($w['low_confidence'])->toBeGreaterThan(0)->and($w['low_confidence'])->toBeLessThan($w['orders'] / 3)
            ->and($w['governorates'])->toBeGreaterThan(3)
            ->and($w['items'])->toBeGreaterThanOrEqual($w['orders'])
            ->and($w['timeline'])->toBeGreaterThan($w['orders'] * 2)
            ->and($w['runs'])->toBeGreaterThan(0)->and($w['runs'])->toBeLessThan($w['orders'])
            ->and($w['conversations'])->toBeGreaterThan(20)->and($w['messages'])->toBeGreaterThan(100)
            ->and($w['campaigns'])->toBe(['completed', 'draft'])
            ->and($w['sends'])->toBeGreaterThan(20)
            ->and($w['stop'])->toBe(4)
            ->and($w['confirmation'])->toBeTrue();
    }

    // people: owner, admin and agent of the seller app, and an HQ owner with two-step sign-in
    foreach (DemoDataset::emails() as $email) {
        expect(Catalog::table('users')->where('email', $email)->count())->toBe(1);
    }
    expect(Catalog::table('platform_admins')->whereNull('revoked_at')->where('role', 'owner')->count())->toBe(1)
        ->and(Catalog::table('support_tickets')->count())->toBe(1)
        ->and(Catalog::table('workspaces_members')->whereIn('workspace_id', array_column($counts, 'id'))->where('role', 'agent')->count())->toBe(2)
        ->and($output)->toContain(DemoDataset::PASSWORD)->toContain(DemoDataset::STAFF_SECRET)->toContain('nothing is sent');

    // nothing left the process: no mail
    Mail::assertNothingSent();
    Mail::assertNothingQueued();
});

it('is safe to run again: the second run creates nothing, --fresh rebuilds only the demo', function (): void {
    expect(Artisan::call('trik:demo'))->toBe(0);
    $first = demoCounts();
    $users = Catalog::table('users')->count();
    $workspaces = Catalog::table('workspaces')->count();

    // another seller, who must survive --fresh
    $other = ownerWithWorkspace('Not Demo');

    expect(Artisan::call('trik:demo'))->toBe(0)
        ->and(Artisan::output())->toContain('already exists')
        ->and(demoOrganizations())->toBe(1)
        ->and(demoCounts())->toEqual($first)
        ->and(Catalog::table('users')->count())->toBe($users + 1)
        ->and(Catalog::table('workspaces')->count())->toBe($workspaces + 1);

    expect(Artisan::call('trik:demo', ['--fresh' => true]))->toBe(0)
        ->and(demoOrganizations())->toBe(1)
        ->and(Catalog::table('users')->whereIn('email', array_values(DemoDataset::emails()))->count())->toBe(4)
        ->and(array_map(fn (array $c): int => $c['orders'], array_values(demoCounts())))->toBe([90, 60])
        ->and(Catalog::table('support_tickets')->count())->toBe(1)
        ->and(Catalog::table('platform_admins')->whereNull('revoked_at')->count())->toBe(1)
        ->and(Catalog::table('users')->where('id', $other['user']->id)->exists())->toBeTrue()
        ->and(Catalog::table('workspaces')->where('id', $other['workspace'])->exists())->toBeTrue()
        ->and(Catalog::table('workspaces')->count())->toBe($workspaces + 1);
});

it('gives the printed logins access: the seller app with the password, HQ with the password and the authenticator code', function (): void {
    Artisan::call('trik:demo');
    $emails = DemoDataset::emails();

    $signIn = fn (string $email) => test()->flushHeaders()->postJson('/v1/auth/login', ['email' => $email, 'password' => DemoDataset::PASSWORD, 'device_name' => 'demo']);
    $token = $signIn($emails['owner'])->assertOk()->json('token');
    $signIn($emails['agent'])->assertOk();

    $workspaces = test()->flushHeaders()->withHeader('Authorization', "Bearer {$token}")->getJson('/v1/workspaces')->assertOk()->json('data');
    expect($workspaces)->toHaveCount(2);
    app('auth')->forgetGuards();
    $orders = test()->flushHeaders()->withHeaders(['Authorization' => "Bearer {$token}", 'X-Workspace-Id' => $workspaces[0]['id']])->getJson('/v1/orders')->assertOk();
    expect(count($orders->json('data')))->toBeGreaterThan(20);

    app('auth')->forgetGuards();
    test()->flushHeaders()->postJson('/v1/admin/session', ['email' => $emails['staff'], 'password' => DemoDataset::PASSWORD, 'code' => Totp::code(DemoDataset::STAFF_SECRET, Totp::step(now()->getTimestamp()))])
        ->assertCreated()->assertJsonStructure(['data' => ['token']]);
});

it('refuses to run in production, with or without the acknowledgement, and creates nothing', function (): void {
    config(['app.env' => 'production']);

    expect(Artisan::call('trik:demo'))->toBe(1)
        ->and(Artisan::output())->toContain('production');
    expect(Artisan::call('trik:demo', ['--i-know-this-is-not-production' => true]))->toBe(1);
    expect(Artisan::call('trik:demo', ['--fresh' => true, '--i-know-this-is-not-production' => true]))->toBe(1);

    expect(demoOrganizations())->toBe(0)
        ->and(Catalog::table('users')->whereIn('email', array_values(DemoDataset::emails()))->count())->toBe(0);
});

it('needs --i-know-this-is-not-production outside local, testing and demo', function (): void {
    config(['app.env' => 'staging']);

    expect(Artisan::call('trik:demo'))->toBe(1)
        ->and(Artisan::output())->toContain('staging')->toContain('--i-know-this-is-not-production')
        ->and(demoOrganizations())->toBe(0);

    expect(Artisan::call('trik:demo', ['--i-know-this-is-not-production' => true]))->toBe(0)
        ->and(demoOrganizations())->toBe(1);
});

it('refuses --fresh over a half-deleted demo instead of guessing', function (): void {
    Artisan::call('trik:demo');
    Catalog::table('workspaces')->where('organization_id', Catalog::table('workspaces_organizations')->where('name', DemoDataset::ORGANIZATION)->value('id'))
        ->get(['id'])->each(fn (object $w): int => app(SandboxWorkspaces::class)->delete((string) $w->id) ? 1 : 0);
    Catalog::table('workspaces_organizations')->where('name', DemoDataset::ORGANIZATION)->delete();

    expect(Artisan::call('trik:demo'))->toBe(1)
        ->and(Artisan::output())->toContain('--fresh');
    expect(Artisan::call('trik:demo', ['--fresh' => true]))->toBe(0)
        ->and(demoOrganizations())->toBe(1);
});

describe('the guard', function (): void {
    it('decides from the environment and the database host', function (string $environment, string $host, bool $acknowledged, bool $refused): void {
        expect(DemoGuard::refusal($environment, $host, $acknowledged) !== null)->toBe($refused);
    })->with([
        'production, plain' => ['production', '127.0.0.1', false, true],
        'production, acknowledged' => ['production', '127.0.0.1', true, true],
        'production in capitals' => ['Production', 'localhost', true, true],
        'local on this machine' => ['local', '127.0.0.1', false, false],
        'local in Docker' => ['local', 'postgres', false, false],
        'testing' => ['testing', 'localhost', false, false],
        'demo' => ['demo', '::1', false, false],
        'local on a remote database' => ['local', 'db.example.com', false, true],
        'local on a remote database, acknowledged' => ['local', 'db.example.com', true, false],
        'staging' => ['staging', '127.0.0.1', false, true],
        'staging, acknowledged' => ['staging', '127.0.0.1', true, false],
        'a cloud database address' => ['local', '10.0.3.7', false, true],
    ]);
});

describe('on a second shard', function (): void {
    beforeEach(function (): void {
        useSecondShard();
        config(['shards.placement' => 2]);
    });

    afterEach(function (): void {
        app(TenantContext::class)->forget();
        if (! secondShardIsConfigured()) {
            DB::connection('shard_2_owner')->statement('truncate workspaces, workspaces_organizations cascade');
        }
        leaveSecondShard();
    });

    it('puts both workspaces on their home shard through the normal creation path', function (): void {
        expect(Artisan::call('trik:demo'))->toBe(0);

        foreach (demoCounts() as $w) {
            expect($w['shard'])->toBe(2)->and($w['orders'])->toBeGreaterThanOrEqual(60)->and($w['conversations'])->toBeGreaterThan(20);
        }
    });
});
