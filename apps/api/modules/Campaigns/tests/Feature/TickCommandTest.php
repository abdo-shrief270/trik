<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Campaigns\Application\Jobs\StartCampaignJob;

/*
 * The tick reads due campaigns across workspaces on each shard's owner connection, so its fixtures are committed
 * through that connection (the test's own transaction is invisible to it) and removed afterwards. A real (database)
 * queue: the workspace must be in each start job's payload (the #478 lesson).
 */
beforeEach(function (): void {
    $o = DB::connection('owner');
    $this->ids = ['org' => (string) Str::uuid7(), 'ws' => (string) Str::uuid7(), 'suspended' => (string) Str::uuid7()];
    $o->table('workspaces_organizations')->insert(['id' => $this->ids['org'], 'name' => 'Tick', 'created_at' => now(), 'updated_at' => now()]);
    foreach (['ws', 'suspended'] as $k) {
        $o->table('workspaces')->insert(['id' => $this->ids[$k], 'organization_id' => $this->ids['org'], 'name' => $k, 'slug' => 'tick-'.$this->ids[$k], 'created_at' => now(), 'updated_at' => now(),
            'suspended_at' => $k === 'suspended' ? now() : null]);
        $number = (string) Str::uuid7();
        $o->table('whatsapp_numbers')->insert(['id' => $number, 'workspace_id' => $this->ids[$k], 'provider' => 'fake', 'external_id' => 'PNID-'.$number, 'credentials' => '', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        foreach (['due' => now()->subMinute(), 'later' => now()->addHour()] as $when => $at) {
            $this->ids["{$k}-{$when}"] = (string) Str::uuid7();
            $o->table('campaigns_campaigns')->insert(['id' => $this->ids["{$k}-{$when}"], 'workspace_id' => $this->ids[$k], 'name' => $when, 'number_id' => $number,
                'template_name' => 'summer_sale', 'template_language' => 'ar', 'template_category' => 'marketing', 'status' => 'scheduled', 'schedule_at' => $at]);
        }
    }
});

afterEach(function (): void {
    DB::connection('owner')->table('workspaces')->whereIn('id', [$this->ids['ws'], $this->ids['suspended']])->delete(); // cascades
    DB::connection('owner')->table('workspaces_organizations')->where('id', $this->ids['org'])->delete();
});

it('queues the start of each due campaign with its workspace, and skips suspended workspaces', function (): void {
    config(['queue.default' => 'database']);

    $this->artisan('campaigns:tick')->assertSuccessful()->expectsOutputToContain('Queued 1 start(s)');

    $payloads = DB::table('jobs')->pluck('payload')->map(fn (string $p): array => json_decode($p, true))
        ->filter(fn (array $p): bool => $p['displayName'] === StartCampaignJob::class)->values();

    expect($payloads)->toHaveCount(1)
        ->and($payloads[0]['workspace_id'] ?? null)->toBe($this->ids['ws'])
        ->and(unserialize($payloads[0]['data']['command'])->campaignId)->toBe($this->ids['ws-due']);

    // unique while queued: a second tick doesn't pile up another start
    $this->artisan('campaigns:tick')->assertSuccessful();
    expect(DB::table('jobs')->where('payload', 'like', '%StartCampaignJob%')->count())->toBe(1);
});
