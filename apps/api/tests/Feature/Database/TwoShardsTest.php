<?php

declare(strict_types=1);

use App\Support\Sharding\ShardDirectory;
use App\Support\Sharding\Shards;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Contacts\Infrastructure\Models\Contact;
use Modules\Identity\Infrastructure\Models\User;
use Modules\Workspaces\Application\CreateOrganization;
use Modules\Workspaces\Application\CreateWorkspace;
use Modules\Workspaces\Application\DeleteWorkspace;
use Modules\Workspaces\Application\WorkspaceSuspensions;
use Modules\Workspaces\Infrastructure\Models\Workspace;

/*
 * Two real databases (ADR 0015): the test database is the catalog and shard 1, a second database on the same server is
 * shard 2. The catalog's writes stay in the test's transaction; shard 2's are committed, and removed afterwards.
 */
beforeEach(function (): void {
    $this->shard2 = useSecondShard();
    $this->ctx = app(TenantContext::class);
    $this->owner = User::factory()->create();
    $this->created = [];
    $this->workspace = function (string $name, ?string $organizationId = null): string {
        $org = $organizationId ?? app(CreateOrganization::class)->handle($name, $this->owner->id)->id;
        $id = app(CreateWorkspace::class)->handle($name, $this->owner->id, $org)->id;
        $this->created[] = $id;

        return $id;
    };
});

afterEach(function (): void {
    $this->ctx->forget();
    // shard 2 is a test-only database: its copies (and the data that cascades from them) all go
    DB::connection('shard_2_owner')->statement('truncate workspaces, workspaces_organizations cascade');
    leaveSecondShard();
});

it('renames a stale copy holding the slug (left by a rolled-back catalog write) instead of failing or deleting it', function (): void {
    config(['shards.placement' => 2]);
    $o = DB::connection('shard_2_owner');
    $orgId = (string) Str::uuid7();
    $staleId = (string) Str::uuid7();
    $o->table('workspaces_organizations')->insert(['id' => $orgId, 'name' => 'Gone', 'created_at' => now(), 'updated_at' => now()]);
    $o->table('workspaces')->insert(['id' => $staleId, 'organization_id' => $orgId, 'name' => 'Mona Store', 'slug' => 'mona-store', 'shard' => 2, 'created_at' => now(), 'updated_at' => now()]);
    $o->table('contacts_contacts')->insert(['id' => (string) Str::uuid7(), 'workspace_id' => $staleId, 'phone' => '201044444444', 'created_at' => now(), 'updated_at' => now()]);

    $ws = ($this->workspace)('Mona Store');

    expect($o->table('workspaces')->where('id', $ws)->value('slug'))->toBe('mona-store')
        ->and($o->table('workspaces')->where('id', $staleId)->value('slug'))->toBe("mona-store~stale~{$staleId}")
        ->and($o->table('contacts_contacts')->where('workspace_id', $staleId)->count())->toBe(1); // nothing deleted
});

it('places a new organization on the configured shard, and its next workspaces with it', function (): void {
    config(['shards.placement' => 2]);
    $first = ($this->workspace)('Mona Store');
    $org = Workspace::query()->findOrFail($first)->organization_id;

    config(['shards.placement' => 1]); // a later choice doesn't split the organization
    $second = ($this->workspace)('Mona Outlet', $org);

    expect(Workspace::query()->whereIn('id', [$first, $second])->pluck('shard')->unique()->all())->toBe([2])
        ->and(app(ShardDirectory::class)->of($first))->toBe(2);
});

it('copies the workspace and its organization to its shard', function (): void {
    config(['shards.placement' => 2]);
    $ws = ($this->workspace)('Mona Store');
    $catalog = Workspace::query()->findOrFail($ws);

    $copy = DB::connection('shard_2_owner')->table('workspaces')->where('id', $ws)->first();
    expect($copy)->not->toBeNull()
        ->and($copy->name)->toBe('Mona Store')
        ->and((int) $copy->shard)->toBe(2)
        ->and(DB::connection('shard_2_owner')->table('workspaces_organizations')->where('id', $catalog->organization_id)->exists())->toBeTrue();
});

it('writes and reads a shard workspace\'s data on its shard only, behind row-level security', function (): void {
    config(['shards.placement' => 2]);
    $ws = ($this->workspace)('On shard 2');
    $other = ($this->workspace)('Also on shard 2');

    $this->ctx->run($ws, function (): void {
        expect(DB::getDefaultConnection())->toBe('shard_2');
        Contact::query()->create(['phone' => '201011111111']);
    });
    $this->ctx->run($other, fn () => Contact::query()->create(['phone' => '201022222222']));

    // the rows are in shard 2's database, not the catalog's
    expect(DB::connection('shard_2_owner')->table('contacts_contacts')->whereIn('workspace_id', [$ws, $other])->count())->toBe(2)
        ->and(DB::table('contacts_contacts')->whereIn('workspace_id', [$ws, $other])->count())->toBe(0);

    // each workspace sees only its own
    expect($this->ctx->run($ws, fn () => Contact::query()->pluck('phone')->all()))->toBe(['201011111111'])
        ->and($this->ctx->run($other, fn () => Contact::query()->pluck('phone')->all()))->toBe(['201022222222']);

    // the catalog's models stay on the catalog meanwhile
    expect($this->ctx->run($ws, fn () => User::query()->whereKey($this->owner->id)->exists()))->toBeTrue();
});

it('routes back to the catalog, and clears the shard\'s session, when the workspace is left', function (): void {
    config(['shards.placement' => 2]);
    $ws = ($this->workspace)('Shard 2');
    $settings = fn (): string => (string) DB::connection('shard_2')->selectOne("select current_setting('app.workspace_ids', true) as ids")->ids;

    $this->ctx->run($ws, function () use ($settings, $ws): void {
        expect($settings())->toBe($ws);
    });

    expect(DB::getDefaultConnection())->toBe('pgsql')
        ->and($settings())->toBe(''); // a forgotten query on shard 2 sees nothing
});

it('refuses to read workspaces of two shards together', function (): void {
    config(['shards.placement' => 1]);
    $one = ($this->workspace)('On shard 1');
    config(['shards.placement' => 2]);
    $two = ($this->workspace)('On shard 2');

    expect(fn () => $this->ctx->runReadOnly([$one, $two], fn () => null))->toThrow(InvalidArgumentException::class, 'one shard');
});

it('keeps the shard\'s copy in step: suspension, then deletion with all its data', function (): void {
    config(['shards.placement' => 2]);
    $ws = ($this->workspace)('Shard 2');
    $this->ctx->run($ws, fn () => Contact::query()->create(['phone' => '201033333333']));

    app(WorkspaceSuspensions::class)->suspend($ws, 'unpaid');
    expect(DB::connection('shard_2_owner')->table('workspaces')->where('id', $ws)->value('suspended_reason'))->toBe('unpaid');

    app(DeleteWorkspace::class)->handle($ws);
    expect(DB::connection('shard_2_owner')->table('workspaces')->where('id', $ws)->exists())->toBeFalse()
        ->and(DB::connection('shard_2_owner')->table('contacts_contacts')->where('workspace_id', $ws)->exists())->toBeFalse();
});

it('migrates every database with trik:migrate', function (): void {
    expect(app(Shards::class)->ownerConnections())->toBe(['owner', 'shard_2_owner'])
        ->and(Artisan::call('trik:migrate', ['--pretend' => true]))->toBe(0); // nothing pending on either
});
