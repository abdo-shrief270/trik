<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Modules\Commerce\Application\Jobs\RenewShopifyToken;

/*
 * The sweep works across workspaces on the owner connection, so its fixtures are committed through that connection (the
 * test's own transaction is invisible to it) and removed afterwards.
 */
beforeEach(function (): void {
    $o = DB::connection('owner');
    $this->org = (string) Str::uuid7();
    $this->sweepWs = (string) Str::uuid7();
    $o->table('workspaces_organizations')->insert(['id' => $this->org, 'name' => 'Sweep', 'created_at' => now(), 'updated_at' => now()]);
    $o->table('workspaces')->insert(['id' => $this->sweepWs, 'organization_id' => $this->org, 'name' => 'Sweep', 'slug' => 'sweep-'.$this->sweepWs, 'created_at' => now(), 'updated_at' => now()]);
    $this->shop = function (int $daysLeft, array $with = []) use ($o): string {
        $id = (string) Str::uuid7();
        $o->table('commerce_stores')->insert(['id' => $id, 'workspace_id' => $this->sweepWs, 'platform' => 'shopify', 'shop_domain' => 's-'.substr($id, -12).'.myshopify.com', 'scopes' => 'read_orders', 'status' => 'active',
            'refresh_token' => 'x', 'refresh_expires_at' => now()->addDays($daysLeft), 'backfill' => '{}', 'created_at' => now(), 'updated_at' => now(), ...$with]);

        return $id;
    };
});

afterEach(function (): void {
    DB::connection('owner')->table('workspaces')->where('id', $this->sweepWs)->delete(); // cascades
    DB::connection('owner')->table('workspaces_organizations')->where('id', $this->org)->delete();
});

it('renews the token of a store nothing was sent to for a month, once an hour, and leaves the others', function (): void {
    Queue::fake();
    $quiet = ($this->shop)(59);
    ($this->shop)(80);                                                             // used lately
    ($this->shop)(10, ['status' => 'uninstalled', 'refresh_token' => null]);        // gone
    ($this->shop)(10, ['refresh_token' => null, 'refresh_expires_at' => null]);     // a token without an expiry

    $this->travelTo(now()->setTime(12, 8));
    Artisan::call('commerce:sweep');
    Queue::assertNotPushed(RenewShopifyToken::class);
    $this->travelTo(now()->setTime(12, 7));
    Artisan::call('commerce:sweep');
    $mine = Queue::pushed(RenewShopifyToken::class, fn (RenewShopifyToken $job): bool => $job->workspaceId === $this->sweepWs);
    expect($mine)->toHaveCount(1)->and($mine->first()->storeId)->toBe($quiet);
});
