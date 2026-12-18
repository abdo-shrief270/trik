<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Couriers\Application\Jobs\ExpireRescue;
use Modules\Couriers\Application\Jobs\PollShipment;
use Modules\Couriers\Application\Jobs\SendRescue;
use Modules\Couriers\Application\Jobs\SendReviewRequest;

/*
 * couriers:tick reads due review requests across workspaces on each shard's owner connection, so its fixtures are
 * committed through that connection (the test's own transaction is invisible to it) and removed afterwards. A real
 * queue: the workspace goes into the payload when the job is pushed.
 */
beforeEach(function (): void {
    $o = DB::connection('owner');
    $this->ids = ['ws' => (string) Str::uuid7(), 'org' => (string) Str::uuid7(), 'contact' => (string) Str::uuid7(), 'order' => (string) Str::uuid7(),
        'due' => (string) Str::uuid7(), 'later' => (string) Str::uuid7()];
    $o->table('workspaces_organizations')->insert(['id' => $this->ids['org'], 'name' => 'Tick', 'created_at' => now(), 'updated_at' => now()]);
    $o->table('workspaces')->insert(['id' => $this->ids['ws'], 'organization_id' => $this->ids['org'], 'name' => 'Tick', 'slug' => 'tick-'.$this->ids['ws'], 'created_at' => now(), 'updated_at' => now()]);
    $o->table('contacts_contacts')->insert(['id' => $this->ids['contact'], 'workspace_id' => $this->ids['ws'], 'phone' => '201012345678', 'created_at' => now(), 'updated_at' => now()]);
    foreach (['order' => 'T-1', 'later' => 'T-2'] as $key => $number) {
        $o->table('orders_orders')->insert([
            'id' => $key === 'order' ? $this->ids['order'] : $this->ids['later'], 'workspace_id' => $this->ids['ws'], 'contact_id' => $this->ids['contact'], 'source' => 'manual',
            'number' => $number, 'status' => 'delivered', 'total' => 1000, 'customer_phone' => '201012345678', 'placed_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }
    $o->table('couriers_order_messages')->insert([
        ['id' => $this->ids['due'], 'workspace_id' => $this->ids['ws'], 'order_id' => $this->ids['order'], 'kind' => 'review', 'status' => 'scheduled', 'due_at' => now()->subMinute(), 'created_at' => now(), 'updated_at' => now()],
        ['id' => (string) Str::uuid7(), 'workspace_id' => $this->ids['ws'], 'order_id' => $this->ids['later'], 'kind' => 'review', 'status' => 'scheduled', 'due_at' => now()->addHour(), 'created_at' => now(), 'updated_at' => now()],
    ]);
});

afterEach(function (): void {
    DB::connection('owner')->table('workspaces')->where('id', $this->ids['ws'])->delete(); // cascades
    DB::connection('owner')->table('workspaces_organizations')->where('id', $this->ids['org'])->delete();
});

it('queues the review requests whose time came, each with its workspace (#114)', function (): void {
    config(['queue.default' => 'database']);

    $this->artisan('couriers:tick')->assertSuccessful();

    $mine = DB::table('jobs')->pluck('payload')->map(fn (string $p): array => json_decode($p, true))
        ->filter(fn (array $p): bool => $p['displayName'] === SendReviewRequest::class && ($p['workspace_id'] ?? null) === $this->ids['ws'])->values();
    expect($mine)->toHaveCount(1)->and($mine[0]['data']['command'])->toContain($this->ids['due']);
});

it('queues due rescues, expiries and tracking polls, each with its workspace, and skips final parcels (WP20)', function (): void {
    config(['queue.default' => 'database']);
    $o = DB::connection('owner');
    $ids = ['poll' => (string) Str::uuid7(), 'done' => (string) Str::uuid7(), 'rescue' => (string) Str::uuid7(), 'expiring' => (string) Str::uuid7()];
    $o->table('couriers_shipments')->insert([
        ['id' => $ids['poll'], 'workspace_id' => $this->ids['ws'], 'order_id' => $this->ids['order'], 'provider' => 'fake', 'tracking_number' => 'FAKE-T1', 'kind' => 'delivery', 'status' => 'in_transit', 'next_poll_at' => now()->subMinute(), 'created_at' => now(), 'updated_at' => now()],
        ['id' => $ids['done'], 'workspace_id' => $this->ids['ws'], 'order_id' => $this->ids['later'], 'provider' => 'fake', 'tracking_number' => 'FAKE-T2', 'kind' => 'delivery', 'status' => 'delivered', 'next_poll_at' => now()->subMinute(), 'created_at' => now(), 'updated_at' => now()],
    ]);
    $o->table('couriers_rescues')->insert([
        ['id' => $ids['rescue'], 'workspace_id' => $this->ids['ws'], 'order_id' => $this->ids['order'], 'shipment_id' => $ids['poll'], 'attempt' => 1, 'status' => 'scheduled', 'customer_phone' => '201012345678', 'due_at' => now()->subMinute(), 'expires_at' => null, 'created_at' => now(), 'updated_at' => now()],
        ['id' => $ids['expiring'], 'workspace_id' => $this->ids['ws'], 'order_id' => $this->ids['order'], 'shipment_id' => $ids['poll'], 'attempt' => 2, 'status' => 'sent', 'customer_phone' => '201012345678', 'due_at' => null, 'expires_at' => now()->subMinute(), 'created_at' => now(), 'updated_at' => now()],
    ]);

    $this->artisan('couriers:tick')->assertSuccessful();

    $mine = DB::table('jobs')->pluck('payload')->map(fn (string $p): array => json_decode($p, true))
        ->filter(fn (array $p): bool => ($p['workspace_id'] ?? null) === $this->ids['ws']);
    $of = fn (string $class) => $mine->where('displayName', $class)->values();
    expect($of(SendRescue::class))->toHaveCount(1)
        ->and($of(SendRescue::class)[0]['data']['command'])->toContain($ids['rescue'])
        ->and($of(ExpireRescue::class)[0]['data']['command'])->toContain($ids['expiring'])
        ->and($of(PollShipment::class))->toHaveCount(1)
        ->and($of(PollShipment::class)[0]['data']['command'])->toContain($ids['poll']);
});
