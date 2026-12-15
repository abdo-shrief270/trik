# Per-account limit overrides (#424, last bullet)

Architecture note, December 2026 (trik-architect). Implemented in PR #502.

## Context

Three limits exist or are needed, each fixed for every account:

- workspaces per organization: config `trik.max_workspaces_per_organization` (env `MAX_WORKSPACES_PER_ORGANIZATION`,
  default 10), checked in `Workspaces\CreateWorkspace::handle` inside the catalog transaction (403 `workspace-limit`);
- open invitations per workspace: the constant `Invitations::MAX_OPEN = 100` (403 `invitation-limit`);
- broadcast messages per day: no cap at all. Campaigns is empty; `WhatsApp\Application\SendBroadcast` is the only place
  broadcast sends are inserted.

Staff need to raise a limit for a good customer and lower it for an abusive one, without a deploy. The precedent is
feature flags (#422): `workspace_features` + `App\Support\Features\Features` (catalog, no row-level security,
`Cache::remember` 300 s, forgotten in the transaction and in `afterCommit`), written from HQ by
`Platform\Application\WorkspaceFeatures`, audited as `flags.changed`.

## Decision

### Storage

`platform_limit_overrides` (Platform migration; catalog, listed in `config/shards.php` `catalog_tables`; no row-level
security; not mirrored on shards):

| column | type |
|---|---|
| `id` | uuid primary key |
| `workspace_id` | uuid null, references `workspaces` on delete cascade |
| `organization_id` | uuid null, references `workspaces_organizations` on delete cascade |
| `key` | varchar(60) |
| `value` | integer, `check (value >= 0)` |
| `reason` | varchar(500) not null |
| `updated_by` | uuid, references `users` on delete set null |
| `updated_at` | timestamptz |

`check (num_nonnulls(workspace_id, organization_id) = 1)`; partial unique indexes on `(workspace_id, key)` and
`(organization_id, key)`.

### Contract (`app/Support/Limits`)

- `enum Limit: string`: `MaxWorkspacesPerOrganization = 'max_workspaces_per_organization'` (organization),
  `MaxOpenInvitations = 'max_open_invitations'` (workspace), `BroadcastDailyCap = 'broadcast_daily_cap'` (workspace);
  `scope()`, `default()`, `ceiling()` (from config), `static forScope()`.
- `enum LimitScope: string { Workspace = 'workspace', Organization = 'organization' }`.
- `interface AccountLimits { public function value(Limit $limit, string $subjectId): int; }`

Implemented by `Platform\Application\PlatformAccountLimits` (bound, not a singleton: Octane). HQ reads and writes through
`Platform\Application\LimitOverrides` (`list()`, `set()`, with `PlatformAudit` and `StaffContext`). Other modules see
only the contract.

**Cache:** `limits:{scope}:{id}:{gen}` → `array<key, int>` (the overrides only; defaults come from config at read time),
300 s. `limits:gen:{scope}:{id}` is a generation counter (24 h, restarted at a random value when missing) that the write
increments in its transaction and again in `Catalog::afterCommit`; readers read it before the catalog. Plain
forget-on-change (the flags' pattern) lets a reader that loaded the catalog before the commit put the old value back
after the forget, for up to 300 s (security review of #502); with the generation it can only refill an entry nobody reads.
If the after-commit bump itself fails (a Redis blip), a read that overlapped the commit can still serve the old value for
up to 300 s (the cache TTL); the in-transaction bump already moved the generation for every later reader. **Redis down:** catch, `report()`, read the
catalog directly; never fall back to the config default (an account lowered for abuse must not get its limit back while
the cache is out). A write with Redis down fails and rolls back. **Catalog down:** 5xx.
Since #514 the mechanism lives in `App\Support\Cache\Generational`, shared with the workspace suspension, features and
maintenance mode (see [2026-12-cache-generations.md](2026-12-cache-generations.md)).

### Config

`trik.max_workspaces_per_organization` is replaced by `trik.limits`:

| key | default (env) | ceiling (env) |
|---|---|---|
| `max_workspaces_per_organization` | 10 (`MAX_WORKSPACES_PER_ORGANIZATION`) | 50 (`LIMIT_CEILING_WORKSPACES_PER_ORGANIZATION`) |
| `max_open_invitations` | 100 (`MAX_OPEN_INVITATIONS`) | 500 (`LIMIT_CEILING_OPEN_INVITATIONS`) |
| `broadcast_daily_cap` | 50,000 (`BROADCAST_DAILY_CAP`; where billing is on, the plan's daily broadcast limit instead) | 100,000 (`LIMIT_CEILING_BROADCAST_DAILY_CAP`) |

`Invitations::MAX_OPEN` is deleted. Absolute range 0..1,000,000; 0 turns the thing off.

### Permissions

Lowering is always allowed with `platform.accounts.manage`. A value above the ceiling (and above the current value) needs
the new `platform.limits.above_ceiling`, which only the owner has (through `platform.*`); otherwise 403
`limit-above-ceiling`.

### Enforcement

- `CreateWorkspace`: `value(MaxWorkspacesPerOrganization, $organizationId)` inside its catalog transaction, **before**
  the organization row lock (`lockForUpdate`); the count of existing workspaces is taken after the lock. So the limit is
  read once, possibly just before a concurrent change to it, and the lock only serialises the count and the insert.
- `Invitations::invite`: `value(MaxOpenInvitations, $workspaceId)` before `Catalog::transaction`; the message uses the
  effective number. Inside the transaction, `pg_advisory_xact_lock(hashtextextended('invitations:' || workspace, 0))`
  serialises the open-invitation count and the insert, so two invitations sent at once can't both pass the limit.
- `SendBroadcast`: the cap is read before the shard transaction; inside it,
  `pg_advisory_xact_lock(hashtextextended('broadcast-cap:' || workspace, 0))`, then today's (UTC)
  `whatsapp_broadcast_sends` for the workspace are counted. If count + unique recipients > cap, the **whole** broadcast
  is refused (403 `broadcast-daily-cap`). A WhatsApp migration adds `whatsapp_broadcast_sends_workspace_day_idx
  (workspace_id, created_at)` on the partitioned parent (as the table's other indexes: Postgres builds it on each
  partition and on future ones).
- Lowering below current usage removes nothing; only new things are refused.

### API (Admin tag, `adminBearer`)

| Route | operationId | Permission | Route name |
|---|---|---|---|
| `GET /admin/workspaces/{workspace}/limits` | `adminWorkspaceLimits` | `platform.workspaces.view` | `platform.workspaces.limits.index` |
| `PUT /admin/workspaces/{workspace}/limits/{key}` | `adminWorkspaceLimit` | `platform.accounts.manage` + `platform.step-up` | `platform.workspaces.limits.update` |
| `GET /admin/organizations/{organization}/limits` | `adminOrganizationLimits` | `platform.workspaces.view` | `platform.organizations.limits.index` |
| `PUT /admin/organizations/{organization}/limits/{key}` | `adminOrganizationLimit` | `platform.accounts.manage` + `platform.step-up` | `platform.organizations.limits.update` |

`{key}` matches `^[a-z_]{1,60}$`. No DELETE: `PUT {value: null}` clears. Request `{value: integer|null (0..1000000),
reason: string 3..500}`, both required. Response `{data: AdminLimit[]}`, the scope's keys. `AdminLimit {key, scope,
value (effective), default, ceiling, source: override|default, overridden_by: {id, email}|null, reason, updated_at}`.

Problems: 401 `step-up-required`; 403 forbidden; 403 `limit-above-ceiling`; 404 for non-staff and unknown subjects;
404 `unknown-limit-key` (unknown key, or a key of the other scope); 422 validation.

Audit: `limit.changed`, target `[scope, id]`, data `{key, before, after, override_before, override, ceiling,
above_ceiling}`, in the same transaction. No email to the seller.

## Consequences

- One more cached read on three write paths (workspace creation, invitations, broadcasts); a Redis miss costs one
  indexed catalog query.
- Broadcasts from one workspace are serialized while their rows are inserted (the advisory lock is per workspace and
  per transaction). Different workspaces never wait for each other.
- The count is per UTC day, not the seller's day (Cairo). Usage numbers are not shown in HQ in v1.
- Adding a limit later: a case in `Limit`, its config under `trik.limits`, the enforcement call, and the `AdminLimit.key`
  enum in the contract.
