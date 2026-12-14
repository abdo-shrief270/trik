<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Confirmation\Application\Jobs\AdvanceRun;
use Modules\Confirmation\Application\Jobs\ExpireAddressRequest;

/*
 * The tick reads due runs across workspaces on the owner connection, so its fixtures are committed through that
 * connection (the test's own transaction is invisible to it) and removed afterwards.
 *
 * It uses a real queue, not Queue::fake(): the workspace goes into the payload when the job is pushed. Production once
 * pushed these after the workspace was cleared (an arrow function returned the PendingDispatch out of run()), and
 * every reminder failed with "No workspace is active": millions of failed jobs, and no reminder ever sent.
 */
beforeEach(function (): void {
    $o = DB::connection('owner');
    $this->ids = ['ws' => (string) Str::uuid7(), 'org' => (string) Str::uuid7(), 'contact' => (string) Str::uuid7(), 'order' => (string) Str::uuid7(), 'run' => (string) Str::uuid7()];
    $o->table('workspaces_organizations')->insert(['id' => $this->ids['org'], 'name' => 'Tick', 'created_at' => now(), 'updated_at' => now()]);
    $o->table('workspaces')->insert(['id' => $this->ids['ws'], 'organization_id' => $this->ids['org'], 'name' => 'Tick', 'slug' => 'tick-'.$this->ids['ws'], 'created_at' => now(), 'updated_at' => now()]);
    $o->table('contacts_contacts')->insert(['id' => $this->ids['contact'], 'workspace_id' => $this->ids['ws'], 'phone' => '201012345678', 'created_at' => now(), 'updated_at' => now()]);
    $o->table('orders_orders')->insert([
        'id' => $this->ids['order'], 'workspace_id' => $this->ids['ws'], 'contact_id' => $this->ids['contact'], 'source' => 'manual',
        'number' => '#T-1', 'status' => 'confirming', 'total' => 1000, 'customer_phone' => '201012345678', 'placed_at' => now(),
        'created_at' => now(), 'updated_at' => now(),
    ]);
    $o->table('confirmation_runs')->insert([
        'id' => $this->ids['run'], 'workspace_id' => $this->ids['ws'], 'order_id' => $this->ids['order'], 'status' => 'sent',
        'next_action_at' => now()->subMinute(), 'created_at' => now(), 'updated_at' => now(),
    ]);
});

afterEach(function (): void {
    DB::connection('owner')->table('workspaces')->where('id', $this->ids['ws'])->delete(); // cascades
    DB::connection('owner')->table('workspaces_organizations')->where('id', $this->ids['org'])->delete();
});

it('queues each due run with its workspace in the payload', function (): void {
    config(['queue.default' => 'database']);

    $this->artisan('confirmation:tick')->assertSuccessful();

    $payloads = DB::table('jobs')->pluck('payload')->map(fn (string $p): array => json_decode($p, true))
        ->filter(fn (array $p): bool => $p['displayName'] === AdvanceRun::class)->values();
    $mine = $payloads->filter(fn (array $p): bool => str_contains($p['data']['command'], $this->ids['run']))->values();

    expect($mine)->toHaveCount(1)
        ->and($mine[0]['workspace_id'] ?? null)->toBe($this->ids['ws'])
        ->and($payloads->every(fn (array $p): bool => is_string($p['workspace_id'] ?? null)))->toBeTrue();
});

it('queues the address requests nobody answered in time, with their workspace (#108)', function (): void {
    config(['queue.default' => 'database']);
    $id = (string) Str::uuid7();
    DB::connection('owner')->table('confirmation_address_requests')->insert([
        'id' => $id, 'workspace_id' => $this->ids['ws'], 'order_id' => $this->ids['order'], 'contact_phone' => '201012345678',
        'status' => 'awaiting', 'trigger' => 'agent', 'channel' => 'session', 'expires_at' => now()->subMinute(), 'created_at' => now(), 'updated_at' => now(),
    ]);

    $this->artisan('confirmation:tick')->assertSuccessful();

    $mine = DB::table('jobs')->pluck('payload')->map(fn (string $p): array => json_decode($p, true))
        ->filter(fn (array $p): bool => $p['displayName'] === ExpireAddressRequest::class && str_contains($p['data']['command'], $id))->values();
    expect($mine)->toHaveCount(1)->and($mine[0]['workspace_id'] ?? null)->toBe($this->ids['ws']);
});

it('queues the runs waiting for the customer to say what to change (#111), with their workspace', function (): void {
    config(['queue.default' => 'database']);
    DB::connection('owner')->table('confirmation_runs')->where('id', $this->ids['run'])->update(['status' => 'awaiting_change']);

    $this->artisan('confirmation:tick')->assertSuccessful();

    $mine = DB::table('jobs')->pluck('payload')->map(fn (string $p): array => json_decode($p, true))
        ->filter(fn (array $p): bool => $p['displayName'] === AdvanceRun::class && str_contains($p['data']['command'], $this->ids['run']))->values();
    expect($mine)->toHaveCount(1)->and($mine[0]['workspace_id'] ?? null)->toBe($this->ids['ws']);
});
