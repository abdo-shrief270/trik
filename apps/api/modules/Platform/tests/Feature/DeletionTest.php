<?php

declare(strict_types=1);

use App\Support\Sharding\Catalog;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Modules\Platform\Domain\PlatformRole;
use Modules\Platform\Infrastructure\Notifications\WorkspaceDeletionNotice;
use Tests\TestCase;

require_once __DIR__.'/../PlatformHelpers.php';

beforeEach(function (): void {
    Notification::fake();
    $this->adminStaff = paUser(PlatformRole::Admin);
    $this->admin = paSignIn($this->adminStaff);
    $this->ownerStaff = paUser(PlatformRole::Owner);
    $this->owner = paSignIn($this->ownerStaff);
    $this->seller = ownerWithWorkspace('Laila Store');
});

function sellerCall(array $seller): TestCase
{
    app('auth')->forgetGuards();

    return test()->flushHeaders()->withHeaders($seller['headers']);
}

describe('deleting a workspace (#427)', function (): void {
    it('needs a request, then an owner\'s approval; suspends the workspace and tells everyone; runs 24 hours later', function (): void {
        $ws = $this->seller['workspace'];
        paAs($this->admin)->postJson("/v1/admin/workspaces/{$ws}/deletion", ['reason' => 'seller asked on WhatsApp', 'confirm_name' => 'Laila'])
            ->assertUnprocessable()->assertJsonValidationErrors('confirm_name');
        $id = paAs($this->admin)->postJson("/v1/admin/workspaces/{$ws}/deletion", ['reason' => 'seller asked on WhatsApp', 'confirm_name' => 'Laila Store'])
            ->assertCreated()->assertJsonPath('data.status', 'requested')->assertJsonPath('data.yours', true)->json('data.id');
        paAs($this->admin)->postJson("/v1/admin/workspaces/{$ws}/deletion", ['reason' => 'again', 'confirm_name' => 'Laila Store'])
            ->assertStatus(409)->assertJsonPath('code', 'deletion-open');
        Notification::assertSentOnDemand(WorkspaceDeletionNotice::class, fn (WorkspaceDeletionNotice $n, array $c, object $to) => $n->staff && $n->kind === 'requested' && $to->routes['mail'] === $this->ownerStaff['user']->email);

        // nothing changes for the seller yet, and an admin can't approve
        sellerCall($this->seller)->getJson('/v1/inbox/conversations')->assertOk();
        paAs($this->admin)->postJson("/v1/admin/deletions/{$id}/approve")->assertForbidden();
        paAs($this->admin)->getJson("/v1/admin/workspaces/{$ws}")->assertJsonPath('data.deletion.status', 'requested');

        $d = paAs($this->owner)->postJson("/v1/admin/deletions/{$id}/approve")->assertOk()->assertJsonPath('data.status', 'scheduled')->json('data');
        expect(abs(now()->addHours(24)->diffInSeconds($d['run_after'])))->toBeLessThan(5)
            ->and($d['approved_by'])->toBe($this->ownerStaff['user']->email);
        sellerCall($this->seller)->getJson('/v1/inbox/conversations')->assertStatus(423); // suspended now
        Notification::assertSentOnDemand(WorkspaceDeletionNotice::class, fn (WorkspaceDeletionNotice $n, array $c, object $to) => ! $n->staff && $n->kind === 'scheduled' && $to->routes['mail'] === $this->seller['user']->email);
        paAs($this->owner)->postJson("/v1/admin/deletions/{$id}/approve")->assertStatus(409)->assertJsonPath('code', 'deletion-not-pending');
        // the suspension it relies on can't be lifted by hand: cancel the deletion instead
        paAs($this->admin)->postJson("/v1/admin/workspaces/{$ws}/reactivate", ['reason' => 'oops'])->assertStatus(409)->assertJsonPath('code', 'deletion-scheduled');

        // not due yet
        Artisan::call('platform:run-deletions');
        expect(Catalog::table('workspaces')->where('id', $ws)->exists())->toBeTrue();

        expect(Catalog::table('platform_audit_events')->where('target_id', $id)->orderBy('at')->orderBy('id')->pluck('action')->all())
            ->toBe(['workspace.deletion_requested', 'workspace.deletion_approved']);
        expect(paAs($this->admin)->getJson('/v1/admin/deletions?status=open')->assertOk()->json('data.0.id'))->toBe($id);
    });

    it('never lets anyone approve their own request', function (): void {
        $id = paAs($this->owner)->postJson("/v1/admin/workspaces/{$this->seller['workspace']}/deletion", ['reason' => 'test account', 'confirm_name' => 'Laila Store'])
            ->assertCreated()->json('data.id');
        paAs($this->owner)->postJson("/v1/admin/deletions/{$id}/approve")->assertStatus(409)->assertJsonPath('code', 'four-eyes');
        $second = paSignIn(paUser(PlatformRole::Owner));
        paAs($second)->postJson("/v1/admin/deletions/{$id}/approve")->assertOk();
    });

    it('cancels before it runs: lifts the suspension it added, keeps one that was already there', function (): void {
        $ws = $this->seller['workspace'];
        $id = paAs($this->admin)->postJson("/v1/admin/workspaces/{$ws}/deletion", ['reason' => 'seller asked', 'confirm_name' => 'Laila Store'])->json('data.id');
        paAs($this->owner)->postJson("/v1/admin/deletions/{$id}/approve")->assertOk();
        paAs($this->admin)->postJson("/v1/admin/deletions/{$id}/cancel", [])->assertUnprocessable();
        paAs($this->admin)->postJson("/v1/admin/deletions/{$id}/cancel", ['reason' => 'seller changed their mind'])->assertOk()->assertJsonPath('data.status', 'cancelled');
        sellerCall($this->seller)->getJson('/v1/inbox/conversations')->assertOk();
        Notification::assertSentOnDemand(WorkspaceDeletionNotice::class, fn (WorkspaceDeletionNotice $n) => ! $n->staff && $n->kind === 'cancelled');
        paAs($this->admin)->postJson("/v1/admin/deletions/{$id}/cancel", ['reason' => 'again'])->assertStatus(409);

        // already suspended (spam): cancelling the deletion leaves it suspended
        paAs($this->admin)->postJson("/v1/admin/workspaces/{$ws}/suspend", ['reason' => 'spam complaints'])->assertOk();
        $id = paAs($this->admin)->postJson("/v1/admin/workspaces/{$ws}/deletion", ['reason' => 'abuse', 'confirm_name' => 'Laila Store'])->json('data.id');
        paAs($this->owner)->postJson("/v1/admin/deletions/{$id}/approve")->assertOk();
        paAs($this->owner)->postJson("/v1/admin/deletions/{$id}/cancel", ['reason' => 'appeal accepted'])->assertOk();
        sellerCall($this->seller)->getJson('/v1/inbox/conversations')->assertStatus(423);
    });

    it('keeps the request and audit permissions to staff who hold them', function (): void {
        $support = paSignIn(paUser(PlatformRole::Support));
        paAs($support)->getJson('/v1/admin/deletions')->assertForbidden();
        paAs($support)->postJson("/v1/admin/workspaces/{$this->seller['workspace']}/deletion", ['reason' => 'x x x', 'confirm_name' => 'Laila Store'])->assertForbidden();
        paAs($this->admin)->postJson('/v1/admin/workspaces/'.Str::uuid7().'/deletion', ['reason' => 'x x x', 'confirm_name' => 'x'])->assertNotFound();
        paAs($this->admin)->postJson('/v1/admin/deletions/'.Str::uuid7().'/cancel', ['reason' => 'x x x'])->assertNotFound();

        $this->travel(11)->minutes();
        paAs($this->admin)->postJson("/v1/admin/workspaces/{$this->seller['workspace']}/deletion", ['reason' => 'x x x', 'confirm_name' => 'Laila Store'])
            ->assertUnauthorized()->assertJsonPath('code', 'step-up-required');
    });

    it('cascades from workspaces on every table that holds workspace data (so the delete removes it all)', function (): void {
        $missing = DB::connection('owner')->select(<<<'SQL'
            select c.table_name from information_schema.columns c join pg_class k on k.relname = c.table_name and not k.relispartition
            where c.table_schema = 'public' and c.column_name = 'workspace_id' and k.relkind in ('r', 'p')
              and c.table_name not in ('platform_audit_events', 'platform_workspace_deletions', 'support_tickets')
              and not exists (
                select 1 from pg_constraint f join pg_class r on r.oid = f.confrelid
                where f.contype = 'f' and f.conrelid = k.oid and r.relname = 'workspaces' and f.confdeltype = 'c')
            SQL);
        expect(array_map(fn ($r) => $r->table_name, $missing))->toBe([]);
    });
});

/*
 * The run deletes on the owner connection, which can't see this test's transaction: its fixtures are committed through
 * that connection, and the test's own transaction is rolled back before cleaning up (it holds the request's row lock).
 */
describe('running a due deletion (#427)', function (): void {
    beforeEach(function (): void {
        $o = DB::connection('owner');
        $this->ids = ['user' => (string) Str::uuid7(), 'org' => (string) Str::uuid7(), 'ws' => (string) Str::uuid7(), 'later' => (string) Str::uuid7(), 'number' => (string) Str::uuid7()];
        $o->table('users')->insert(['id' => $this->ids['user'], 'name' => 'Gone', 'email' => $this->ids['user'].'@probe.test', 'password' => 'x', 'created_at' => now(), 'updated_at' => now()]);
        $o->table('workspaces_organizations')->insert(['id' => $this->ids['org'], 'name' => 'Gone', 'created_at' => now(), 'updated_at' => now()]);
        foreach (['ws', 'later'] as $k) {
            $o->table('workspaces')->insert(['id' => $this->ids[$k], 'organization_id' => $this->ids['org'], 'name' => "Gone {$k}", 'slug' => "gone-{$this->ids[$k]}", 'suspended_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        }
        $o->table('workspaces_members')->insert(['id' => (string) Str::uuid7(), 'workspace_id' => $this->ids['ws'], 'user_id' => $this->ids['user'], 'role' => 'owner', 'created_at' => now(), 'updated_at' => now()]);
        $o->table('whatsapp_numbers')->insert(['id' => $this->ids['number'], 'workspace_id' => $this->ids['ws'], 'provider' => 'fake', 'external_id' => 'gone-'.$this->ids['number'], 'credentials' => encrypt([]), 'created_at' => now(), 'updated_at' => now()]);
        foreach (['ws' => now()->subMinute(), 'later' => now()->addHours(3)] as $k => $runAfter) {
            $o->table('platform_workspace_deletions')->insert([
                'id' => $this->ids["d_{$k}"] = (string) Str::uuid7(), 'workspace_id' => $this->ids[$k], 'workspace_name' => "Gone {$k}", 'status' => 'scheduled',
                'reason' => 'seller asked', 'requested_by' => $this->ids['user'], 'requested_by_email' => 'a@trik.test', 'requested_at' => now()->subDay(),
                'approved_by' => $this->ids['user'], 'approved_by_email' => 'o@trik.test', 'approved_at' => now()->subDay(), 'run_after' => $runAfter,
                'was_suspended' => false, 'notify' => json_encode([$this->ids['user'].'@probe.test']),
            ]);
        }
    });

    afterEach(function (): void {
        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
        $o = DB::connection('owner');
        $o->table('platform_workspace_deletions')->whereIn('id', [$this->ids['d_ws'], $this->ids['d_later']])->delete();
        $o->table('workspaces')->whereIn('id', [$this->ids['ws'], $this->ids['later']])->delete();
        $o->table('workspaces_organizations')->where('id', $this->ids['org'])->delete();
        $o->table('users')->where('id', $this->ids['user'])->delete();
    });

    it('stops the numbers before the delete, which locks the workspace: no delivery waits for it, or holds up other workspaces\'', function (): void {
        $at = [];
        DB::listen(function ($query) use (&$at): void {
            foreach (['stopped' => 'update "whatsapp_numbers"', 'deleted' => 'delete from "workspaces"'] as $what => $sql) {
                if (str_starts_with($query->sql, $sql)) {
                    $at[] = $what.($query->connection->transactionLevel() === 0 ? '' : ' inside a transaction');
                }
            }
        });
        Artisan::call('platform:run-deletions');
        $deleted = array_search('deleted', $at, true);
        expect($deleted)->toBeGreaterThan(0)->and(array_unique(array_slice($at, 0, $deleted)))->toBe(['stopped']);
    });

    it('deletes the workspace and its data, keeps the record and the user, tells the seller, and leaves ones not due', function (): void {
        expect(Artisan::call('platform:run-deletions'))->toBe(0);
        $o = DB::connection('owner');
        expect($o->table('workspaces')->where('id', $this->ids['ws'])->exists())->toBeFalse()
            ->and($o->table('whatsapp_numbers')->where('id', $this->ids['number'])->exists())->toBeFalse()
            ->and($o->table('workspaces_members')->where('workspace_id', $this->ids['ws'])->exists())->toBeFalse()
            ->and($o->table('users')->where('id', $this->ids['user'])->exists())->toBeTrue()
            ->and($o->table('workspaces')->where('id', $this->ids['later'])->exists())->toBeTrue();
        expect(Catalog::table('platform_workspace_deletions')->where('id', $this->ids['d_ws'])->value('status'))->toBe('done')
            ->and(Catalog::table('platform_workspace_deletions')->where('id', $this->ids['d_later'])->value('status'))->toBe('scheduled');
        $audit = Catalog::table('platform_audit_events')->where('action', 'workspace.deleted')->where('workspace_id', $this->ids['ws'])->first();
        expect($audit?->actor)->toBe('system');
        Notification::assertSentOnDemand(WorkspaceDeletionNotice::class, fn (WorkspaceDeletionNotice $n, array $c, object $to) => ! $n->staff && $n->kind === 'deleted' && $to->routes['mail'] === $this->ids['user'].'@probe.test');

        expect(Artisan::call('platform:run-deletions'))->toBe(0); // nothing left to do
        expect(Catalog::table('platform_audit_events')->where('action', 'workspace.deleted')->count())->toBe(1);
    });
});
