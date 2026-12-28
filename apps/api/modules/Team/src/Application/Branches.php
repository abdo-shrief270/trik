<?php

declare(strict_types=1);

namespace Modules\Team\Application;

use App\Support\Features\Features;
use App\Support\Http\Problem;
use App\Support\Routing\BranchRouter;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Modules\Addresses\Application\Places;
use Modules\Inbox\Application\ConversationRouting;
use Modules\Orders\Application\OrderBranches;
use Modules\Team\Infrastructure\Models\Branch;
use Modules\Team\Infrastructure\Models\Team;
use Modules\Team\Infrastructure\Models\TeamSettings;
use Modules\Workspaces\Application\AuditLog;

/**
 * Branches (#291): where a seller serves from. Each covers governorates or regions (`C`, `SA-01`) and districts
 * (`C.nasr-city`), at most one branch per place; one branch may be the fallback for places nobody covers. An order is
 * routed to the branch of its address (a district match wins over a region match) when it is recorded or its address
 * changes; a new or reopened conversation without a team goes to the team of its customer's latest routed order's
 * branch, then the team's assignment rule applies (#58, #544). Behind the `branches` feature.
 */
final class Branches implements BranchRouter
{
    public const int MAX_BRANCHES = 100;

    public const string FEATURE = 'branches';

    public function __construct(
        private readonly TenantContext $tenant,
        private readonly Places $places,
        private readonly AuditLog $audit,
        private readonly ConversationRouting $conversations,
        private readonly OrderBranches $orders,
    ) {}

    /** @return list<array<string, mixed>> */
    public function all(): array
    {
        return array_values(Branch::query()->orderBy('name')->orderBy('id')->get()->map(fn (Branch $b): array => $this->present($b))->all());
    }

    /** @return array<string, string> id => name */
    public function names(): array
    {
        /** @var array<string, string> */
        return Branch::query()->pluck('name', 'id')->all();
    }

    /**
     * @param  array{name?: string, team_id?: string|null, regions?: list<string>, districts?: list<string>, fallback?: bool}  $data
     * @return array<string, mixed>
     */
    public function save(?string $branchId, array $data, string $actorId): array
    {
        $this->check($data);

        try {
            $branch = DB::transaction(function () use ($branchId, $data): Branch {
                // one change at a time per workspace: two branches can't claim the same place at once
                DB::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', ['team-branches:'.$this->tenant->require()]);
                // counted under the lock: two creations at once can't both pass the limit
                if ($branchId === null && Branch::query()->count() >= self::MAX_BRANCHES) {
                    throw Problem::unprocessable('too-many-branches', 'A workspace can have up to '.self::MAX_BRANCHES.' branches.');
                }
                $branch = $branchId === null ? new Branch : Branch::query()->lockForUpdate()->findOrFail($branchId);
                $regions = $data['regions'] ?? ($branchId === null ? [] : Branch::list($branch->regions));
                $districts = $data['districts'] ?? ($branchId === null ? [] : Branch::list($branch->districts));
                $this->noOverlap($branch->id, $regions, $districts);
                $branch->fill(array_intersect_key($data, array_flip(['name', 'team_id', 'fallback'])));
                $branch->regions = Branch::literal($regions);
                $branch->districts = Branch::literal($districts);
                if (($data['fallback'] ?? false) === true) {
                    Branch::query()->where('fallback', true)->when($branch->exists, fn ($q) => $q->whereKeyNot($branch->id))->update(['fallback' => false, 'updated_at' => now()]);
                }
                $branch->save();
                TeamSettings::routingChanged($this->tenant->require());

                return $branch;
            });
        } catch (UniqueConstraintViolationException) {
            throw Problem::invalid(['name' => ['Another branch has this name.']]);
        }

        $this->audit->workspace($this->tenant->require(), $branchId === null ? 'branch.created' : 'branch.updated', $actorId, data: [
            'branch_id' => $branch->id, 'name' => $branch->name, 'changed' => array_keys($data),
        ]);

        return $this->present($branch->refresh());
    }

    public function delete(string $branchId, string $actorId): void
    {
        $branch = Branch::query()->findOrFail($branchId);
        $branch->delete(); // its orders keep no branch (on delete set null)
        TeamSettings::routingChanged($this->tenant->require());
        $this->audit->workspace($this->tenant->require(), 'branch.deleted', $actorId, data: ['branch_id' => $branch->id, 'name' => $branch->name]);
    }

    public function forAddress(?string $region, ?string $district): ?string
    {
        $workspaceId = $this->tenant->id();
        if ($workspaceId === null || ! Features::enabled(self::FEATURE, $workspaceId)) {
            return null;
        }
        $region ??= $district !== null ? $this->places->regionOf($district) : null;

        // a district match first, then the region, then the fallback: one small query (a workspace has few branches)
        $row = DB::selectOne(<<<'SQL'
            select id from team_branches
            where (? :: varchar is not null and ? :: varchar = any(districts))
               or (? :: varchar is not null and ? :: varchar = any(regions))
               or fallback
            order by case when ? :: varchar = any(districts) then 0 when ? :: varchar = any(regions) then 1 else 2 end, id
            limit 1
            SQL, [$district, $district, $region, $region, $district, $region]);

        return $row === null ? null : (string) $row->id;
    }

    /**
     * A new or reopened conversation that nobody routed yet goes to its branch's team: the branch of the customer's
     * latest routed order. Returns the team, or null when nothing applies (feature off, no branch, the branch has no
     * team, or the conversation already has a team or an agent).
     */
    public function routeConversation(string $conversationId, string $contactId): ?string
    {
        if (! Features::enabled(self::FEATURE, $this->tenant->require())) {
            return null;
        }
        $branchId = $this->orders->latestBranchOf($contactId);
        $teamId = $branchId === null ? null : Branch::query()->whereKey($branchId)->value('team_id');
        if (! is_string($teamId)) {
            return null;
        }

        return $this->conversations->routeToTeam($conversationId, $teamId, 'branch') ? $teamId : null;
    }

    /** @param array{name?: string, team_id?: string|null, regions?: list<string>, districts?: list<string>, fallback?: bool} $data */
    private function check(array $data): void
    {
        $errors = [];
        foreach ($data['regions'] ?? [] as $i => $code) {
            if (! $this->places->isRegion($code)) {
                $errors["regions.{$i}"] = ['Unknown governorate or region code.'];
            }
        }
        foreach ($data['districts'] ?? [] as $i => $code) {
            if (! $this->places->isDistrict($code)) {
                $errors["districts.{$i}"] = ['Unknown district code.'];
            }
        }
        if (isset($data['team_id']) && ! Team::query()->whereKey($data['team_id'])->exists()) {
            $errors['team_id'] = ['No such team in this workspace.'];
        }
        if ($errors !== []) {
            throw Problem::invalid($errors);
        }
    }

    /**
     * @param  list<string>  $regions
     * @param  list<string>  $districts
     */
    private function noOverlap(?string $branchId, array $regions, array $districts): void
    {
        $taken = [];
        foreach (Branch::query()->when($branchId !== null, fn ($q) => $q->whereKeyNot($branchId))->get() as $other) {
            foreach (array_intersect($regions, Branch::list($other->regions)) as $code) {
                $taken[] = "{$code} ({$other->name})";
            }
            foreach (array_intersect($districts, Branch::list($other->districts)) as $code) {
                $taken[] = "{$code} ({$other->name})";
            }
        }
        if ($taken !== []) {
            throw Problem::unprocessable('branch-overlap', 'Another branch already serves: '.implode(', ', $taken).'.');
        }
    }

    /** @return array<string, mixed> */
    private function present(Branch $b): array
    {
        return [
            'id' => $b->id,
            'name' => $b->name,
            'team_id' => $b->team_id,
            'regions' => Branch::list($b->regions),
            'districts' => Branch::list($b->districts),
            'fallback' => $b->fallback,
            'created_at' => $b->created_at?->toIso8601String(),
            'updated_at' => $b->updated_at?->toIso8601String(),
        ];
    }
}
