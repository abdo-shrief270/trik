# Cached security state uses generations (#514)

Architecture note, December 2026 (trik-backend, track G). Implemented in the PR that closes #514.

## Context

Four pieces of state are read on hot paths and cached in Redis, and each one is a security control:

| State | Class | Read on | TTL | Writers |
|---|---|---|---|---|
| a workspace is suspended | `App\Support\Workspaces\WorkspaceStatus` | every workspace request (`ResolveWorkspace`), every send (`ProviderRegistry`) | 60 s | `WorkspaceSuspensions`, `DeleteWorkspace` |
| a workspace's features | `App\Support\Features\Features` | every `feature:` route | 300 s | `WorkspaceFeatures`, `SandboxWorkspaces`, `DeleteWorkspace` |
| maintenance mode | `App\Support\Maintenance\Maintenance` | every app write | 10 s | `Announcements::setMaintenance` |
| per-account limits | `Platform\Application\PlatformAccountLimits` | workspace creation, invitations, broadcasts | 300 s | `LimitOverrides` |

The first three used `Cache::remember` and `Cache::forget` on change. That leaves a race: a reader loads the database
just before the change commits, the writer forgets the key, then the reader puts the old value back. A suspended
workspace kept working (and sending) for up to a minute, a feature turned off stayed on for up to five. The security
review of #502 found it for limits and fixed it there with a generation counter (see
[2026-12-limit-overrides.md](2026-12-limit-overrides.md)).

## Decision

One helper, `App\Support\Cache\Generational`, used by all four:

- `remember($name, $id, $ttl, $load)`: reads the generation `{name}:gen:{id}` **first**, then the entry
  `{name}:{id}:{gen}`; on a miss, loads and caches under that generation. A read that loaded before a change committed
  can only refill an entry under a generation nobody reads any more.
- `invalidate($name, $id)`: bumps the generation in the write's transaction (Redis down: it throws, the change rolls
  back), again after commit (a read between the two), and again after a rollback (a read inside the transaction may
  have cached a value that never happened). The second and third bumps are reported, not thrown.
- The generation key lives 24 h and restarts at a random value (1..2^52) when missing, so entries from an earlier run of
  generations are never read back.
- Redis down on read: `report()`, then load directly and cache nothing. So a suspended workspace stays suspended,
  a lowered limit stays lowered and a feature that was turned off stays off while the cache is out. Maintenance still
  fails open, but only when the catalog cannot be read either.
- Keys (counters and entries) stay on the **default** cache store, not the durable one (#513): one counter and one entry
  per workspace per kind would fill the non-evicting queue instance, and a full queue instance stops the queues. The
  production cache Redis evicts (`allkeys-lru`), which is safe here: an evicted or flushed counter restarts at a random
  generation, so entries left under an earlier one are never read, and if it is evicted between `add` and `increment`
  the bump re-sets it to a fresh random generation with its TTL. With the cache Redis down the bump throws (an HQ
  change fails with a 5xx and changes nothing) and reads fall back to the database: no silent staleness.
- The after-commit and after-rollback bumps attach to the last pending transaction **on the catalog connection**
  (not the manager's last one on any connection), and run at once when no catalog transaction is open.
- The old `forget()` methods remain as aliases of `invalidate()`.

An architecture test (`tests/Architecture/GenerationalCacheTest.php`) keeps direct `Cache::` calls out of these classes
and rejects `Cache::forget('<their prefix>:…')` anywhere.

## Cost

One extra Redis `GET` per check (the generation), on top of the entry's `GET`: two sequential round trips instead of
one (the entry's key depends on the generation). Measured on the dev server's Redis (Docker, loaded host), 2,000 hits
each: about 0.2 ms for `Cache::remember`, 0.4 ms for `Generational::remember`. A workspace request reads up to three
of these (suspension, maintenance on writes, features on `feature:` routes), so at most about 0.6 ms more per request.
If that ever matters, the generation can move into the entry (`[gen, value]` under one key, read with the generation
in one `MGET`, a mismatch counted as a miss).

## What is not cached

Staff access is checked against the database on every admin request (`RequirePlatform`: `StaffDirectory::roleOf`, the
two-step flag, the profile). Revoking a staff member or their role takes effect on their next request; only the idle and
step-up session markers live in Redis, and their absence signs the staff member out.

## Adding cached security state

Use `Generational::remember` and call `invalidate()` inside the write's transaction. Never `Cache::remember` plus
`Cache::forget` for something that grants or removes access.
