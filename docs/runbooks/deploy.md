# Production: first setup, releases, rollback

One server (Hostinger KVM 4, EU) runs everything for the pilot (ADR 0011): PostgreSQL 19, Redis 8, the API
under Octane (FrankenPHP), queue workers, the scheduler, Centrifugo, and the edge (Caddy + the landing site).
Cloudflare sits in front; the server accepts HTTPS **only from Cloudflare** and is never addressed directly.

| What | Where |
|---|---|
| Server setup (users, SSH, firewall, Docker, files, secrets) | `infra/ansible` (re-runnable) |
| Services | `infra/production/compose.yml` → `/srv/trik/infra/production` on the server |
| Releases | `.github/workflows/deploy.yml` → `deploy.sh <tag>` on the server |
| Edge (TLS, routing, headers, landing) | `infra/edge/` (built into the `trik-edge` image) |

## First setup (once): the launch checklist

Three addresses, all behind Cloudflare: `trik.chat` (landing), `app.trik.chat` (the web app), `api.trik.chat` (API and
real time). A fourth, `embed.trik.chat`, only once Trik's pages inside Shopify are wanted (`docs/integrations/shopify-pages.md`). The server's IP is never published: Cloudflare is in front before the first DNS record exists.

0. **Code on `main`.** Merge the open PRs in the order listed in `CLAUDE.md` ("Where things stand"); the last one is the
   launch PR. Releases deploy from `main`.
1. **Domain (Hostinger → Domains → trik.chat):**
   - turn **privacy protection (WHOIS privacy)** on;
   - remove Hostinger's default DNS records for the domain (parking page, mail), if any.
2. **Cloudflare** (a free account; add `trik.chat`, then set the two Cloudflare nameservers in Hostinger → Domains →
   DNS / Nameservers → *Change nameservers*; it takes minutes to a few hours):
   - SSL/TLS: **Full (strict)**, Always Use HTTPS, minimum TLS 1.2.
   - SSL/TLS → Origin Server → **Create certificate** for `trik.chat, *.trik.chat` (15 years). Keep the certificate and
     key for the vault.
   - Don't add `A` records yet (step 8).
3. **Server (Hostinger → VPS → KVM 4):**
   - OS: **Ubuntu 24.04** (a fresh install wipes the disk), with your SSH public key added for root;
   - note the IP; in the VPS **firewall** allow only TCP 22 and 443 (Ansible locks 443 to Cloudflare's ranges);
   - take a **snapshot** after step 6 (until pgBackRest backups exist).
4. **Email, sending only** (verification and password resets; no mailbox needed):
   - a free account at a transactional provider (Resend: 3,000 emails a month free; or Brevo);
   - add the domain `trik.chat` there and copy its **DNS records** (SPF `TXT`, DKIM `TXT`/`CNAME`, and a DMARC `TXT`
     such as `v=DMARC1; p=quarantine`) into Cloudflare, **DNS only** (grey cloud) for these;
   - once verified, the SMTP host, user and password go into the vault (`mail_smtp_*`).
   Without it, `MAIL_MAILER=log`: nobody can verify their email, so keep sign-up to people you set up by hand.
5. **GitHub**:
   - A token for the server to pull images (`ghcr_token`): a classic token with only `read:packages` (fine-grained
     tokens don't cover the container registry).
   - An SSH key pair for CI: `ssh-keygen -t ed25519 -f trik-ci -C trik-ci`. The private key goes in the
     repository secret `DEPLOY_SSH_KEY`, the public key in `ci_deploy_key` (vars.yml).
   - Environment **production** (Settings → Environments; the workflow creates it otherwise). No reviewers needed:
     a version only goes live when you publish its release (see Releases).
6. **Ansible** (from any machine with Ansible ≥ 2.17 and the `community.general` and `ansible.posix` collections):
   ```bash
   cd infra/ansible
   cp inventory.example.ini inventory.ini        # the server's IP
   cp vault.example.yml vault.yml                # fill in, then: ansible-vault encrypt vault.yml
   # vars.yml: deploy_ssh_keys (your public key), ci_deploy_key
   ansible-playbook -i inventory.ini site.yml --ask-vault-pass          # first run, as root
   ```
   From then on root SSH is off: `-e ansible_user=deploy`.
7. **Deploy secrets in GitHub**: `DEPLOY_HOST` (the IP), `DEPLOY_KNOWN_HOSTS`
   (`ssh-keyscan -t ed25519 <ip>`), and the variables `WHATSAPP_NUMBER` and `DEPLOY_ENABLED=true`.
   Then publish the first release, **v1.0.0** (see Releases). Its deploy creates the database, its three roles and all
   tables.
8. **DNS** in Cloudflare, all **proxied** (orange cloud): `A trik.chat → <ip>`, `CNAME www → trik.chat`,
   `A app → <ip>`, `A api → <ip>`. Check `https://trik.chat`, `https://app.trik.chat` and
   `https://api.trik.chat/readyz`.
9. **Pilot switches:** `feature_commerce` and `feature_risk` in `vars.yml` are `none`; set them to the pilot workspace
   ids (comma-separated) or `all`, and the Shopify app's `shopify_client_id` / `shopify_client_secret` in the vault
   (Commerce README). Re-run Ansible (it rewrites `app.env`; don't edit it by hand), then on the server
   `docker compose up -d api worker scheduler`.

## Releases

**A version goes live when you publish a GitHub release.** Merging to `main` doesn't deploy anything.

1. **Releases → Draft a new release → Choose a tag** → type the next version, e.g. `v1.2.0` → *Create new tag on
   publish*, **target `main`**.
2. **Generate release notes** (GitHub lists the merged PRs since the last release), adjust if you like.
3. **Publish release.** The Deploy workflow builds `trik-api` and `trik-edge` tagged `v1.2.0` and puts them live.

Versions: `vMAJOR.MINOR.PATCH`: patch for fixes, minor for features, major for breaking changes. The workflow refuses a
tag in another shape, or one that points at a commit that isn't on `main` (only reviewed code ships).

**Pre-releases** (`v1.3.0-rc1`, tick *Set as a pre-release*) build the images but never go live: test them first, then
publish the final release.

On the server, `deploy.sh <tag>`:

1. pull the images;
2. `trik:migrate` as the owner role, on the catalog and every shard (ADR 0015; a failure stops here, the running release is untouched);
3. switch all services;
4. wait for the API's health check, then `/readyz` (database, **running as `trik_app`**, cache);
5. on failure, go back to the last release that passed (`.live_tag`).

**Before v1.5.0:** clear the old `failed_jobs` rows first, or expect a 10 to 30 minute migrate step (two
concurrent index builds). See [`failed-jobs-alert.md`](failed-jobs-alert.md#release-prerequisite-v150).

**Before v1.6.0:** read [`docs/releases/v1.6.0.md`](../releases/v1.6.0.md). The release builds trigram search indexes
concurrently (below) and is followed by the Redis roles cutover (see "Redis roles").

### Concurrent index builds (v1.6.0: inbox search, #542)

Three migrations build GIN trigram indexes with `create index concurrently`, so webhooks keep writing meanwhile:
`add_whatsapp_message_search` (one index per monthly partition of `whatsapp_messages`, attached to the parent
`whatsapp_messages_search_idx`), `add_contacts_name_search` (`contacts_contacts_name_search_idx`) and, before them,
`create_search_normalize_function` (the `pg_trgm` and `btree_gin` extensions). They run outside a transaction, on every
shard. Expect about a minute per million messages. The extensions are trusted ones: the owner role can create them;
if `trik:migrate` fails on `create extension`, create them once as the superuser on that database and run it again.

**Verify** on each shard database (and the catalog), after the deploy:

```sql
-- must return no rows: an INVALID index is an unfinished build
select c.relname from pg_index i join pg_class c on c.oid = i.indexrelid where not i.indisvalid;

-- must return one valid row each
select c.relname, i.indisvalid from pg_index i join pg_class c on c.oid = i.indexrelid
 where c.relname in ('whatsapp_messages_search_idx', 'contacts_contacts_name_search_idx');

-- partitions without their search index (must return no rows)
select p.relname from pg_inherits h join pg_class p on p.oid = h.inhrelid
 where h.inhparent = 'whatsapp_messages'::regclass
   and not exists (select 1 from pg_index i join pg_class c on c.oid = i.indexrelid
                    where i.indrelid = p.oid and c.relname like '%\_search\_idx');
```

**If the migrate step was interrupted** (a timeout, a restart, Ctrl+C): the deploy stops before switching, so the
running release is untouched. An interrupted build leaves an INVALID index. Just deploy the release again
(**Actions → Deploy → Run workflow**, or on the server `./deploy.sh vX.Y.Z`): the migration drops each INVALID
index and builds it again, and skips the ones already valid. Not `docker compose run --rm migrate`: after a failed
deploy `.env` names the old image again, which doesn't have the new migrations, so it ends well and does nothing. Do not drop indexes by hand unless it keeps failing; then
`drop index concurrently if exists <name>` for the INVALID one and run it again. While an INVALID index exists, searches
still work (the planner ignores it) but are slower.

**Migrations must keep the previous release working** (add columns and tables first; remove them in a
later release), because a rollback does not undo them.

## Choosing the production release (and rolling back)

**Actions → Deploy → Run workflow → release:** type any published release, e.g. `v1.1.0`. It must be a full release
(not a draft or pre-release) whose images were built when it was published. To roll back, choose the previous one.

By hand on the server:

```bash
ssh deploy@<ip>
cd /srv/trik/infra/production
cat .live_tag .previous_tag               # what runs now, and before
./deploy.sh "$(cat .previous_tag)"        # or any earlier release, e.g. v1.1.0
```

## Risky operations: maintenance mode and announcements

Before anything risky (a big migration, a restore, a database upgrade), tell sellers and stop their writes from Trik HQ,
not the shell (#434):

1. **Trik HQ → Announcements → New announcement**, kind *Planned maintenance*, a day ahead, in Arabic and English.
2. When it starts, **turn on maintenance mode** (it takes effect within 10 seconds). Sellers can still sign in and look,
   but every change answers "under maintenance" with your message. Trik HQ and webhooks keep working, so incoming
   WhatsApp messages are still stored.
3. For a full freeze (a restore), also stop the workers and the scheduler:
   `docker compose stop worker lab-worker scheduler`. Start them again afterwards.
4. Turn maintenance mode off, and end the announcement.

For an outage, publish an *Incident* announcement: sellers can't dismiss it. End it when the incident is over.

**The public status page** (`status.trikhq.cloud`, `services/status-worker`) runs on Cloudflare, not on this server. It
probes Trik every minute and shows what `/v1/status` says. Publish incidents and planned maintenance for it in
**Trik HQ → Status page**: they show there within a minute, in Arabic and English. Setting it up is in
`services/status-worker/README.md`.

## Redis roles: the queue instance and the cache instance (#361)

Two Redis containers (`infra/production/compose.yml`), each with its own password:

| | `redis-queue` (app: `REDIS_*`) | `redis-cache` (app: `REDIS_CACHE_*`) |
|---|---|---|
| Holds | queues, sessions, locks, rate limits, idempotency responses | the plain cache store only |
| Persisted | AOF, fsync every second (a crash loses ≤ 1 s; a clean stop nothing), on the old `redis_data` volume | no (a restart starts empty) |
| When full | `noeviction`: writes fail (dispatching a job fails), nothing is dropped | `allkeys-lru`: evicts, keeps working |
| Memory | `maxmemory` 768 MB, container limit 1 GB | 384 MB, limit 512 MB |

Idempotency entries on the queue instance are budgeted per account (#516, `trik.idempotency.budget`): by default 4 MiB per
user and 16 MiB per workspace per hour (`IDEMPOTENCY_BUDGET_USER_BYTES`, `IDEMPOTENCY_BUDGET_WORKSPACE_BYTES`,
`IDEMPOTENCY_BUDGET_WINDOW`; 0 = off). Over budget the response is returned normally with `Idempotency-Stored: false`, is
not stored (a retry with that key runs again) and one warning per scope and window is logged ("Idempotency budget exhausted").
Routes that require the key (WhatsApp and inbox sends, orders, bulk confirmation, invitations…) answer 429
`idempotency-budget-exceeded` (with `Retry-After`) instead, before the write runs, so a retry never sends twice.

**A deploy during a scheduled command.** `docker compose up` sends SIGTERM to `schedule:work` and SIGKILL after 10 seconds. It starts no new minute and
waits for the running one, but it doesn't pass the signal on, and a minute's commands run one after the other for some seconds: when they
aren't done after 10 s, the command that was running is cut in the middle, and the rest of that minute is skipped. All of them read what is due from the
database, so the next minute does it. What was cut leaves its `withoutOverlapping` mark standing: until v1.12.0 for 24 hours, in which that command
didn't run at all (campaigns, confirmations, payments…); now for the minutes in `App\Support\Scheduling\Overlap` (5 for the every-minute ones). A mark that is standing already keeps its day, and
the deploy that brings this may leave one itself (the scheduler it stops is the old one). So **once, right after that deploy** (v1.13.0), as `deploy` in `/srv/trik/infra/production`:
`docker compose exec -T scheduler php artisan schedule:clear-cache` (it names each mark it takes away; a command that is just running may get a second run
beside it, which does no harm). A `stop_grace_period` of a minute for `scheduler` would let the minute end; it needs `--tags app`, and isn't set yet.

**A job whose worker was killed** (out of memory, SIGKILL, the server's restart) comes back when the time it may run is over, and
5 seconds: after 65 seconds for nearly all (a "confirm", a reply), after half an hour for an export, an hour for a backfill
(`App\Support\Queue\RecoveringRedisQueue`). By then its worker would have stopped it. If that worker still lives all the same
(frozen, or stuck in one call), it keeps the job: each worker holds a lock in its PostgreSQL session, and the job is handed on only when
that is gone. Nothing to set.

**Queue `retry_after` (`REDIS_QUEUE_RETRY_AFTER`, default 3,660 s)** is what is left for a job that no `queue:work` with a time limit
took, and for the workers of v1.12.0 and before: they hand a job to another
worker after this many seconds, whether or not the first one is still running it. It must stay above the longest job
`$timeout` (today 3,600 s for the Shopify backfill import, 1,800 s for the data and contact exports, 900 s for imports and
rescoring): below it, a long job is started a second time beside itself (the exports twice, a backfill twice, a media
download stored twice). The old default (90 s) did exactly that for every job over a minute and a half. A
release gives `worker` and `lab-worker` two minutes to finish the job in hand (`stop_grace_period` in `compose.yml`;
Docker's default is 10 s), so a deploy can wait up to that long; a job longer than that (an export, a backfill) is cut
and starts again when its time is over. Set it with the Ansible var `redis_queue_retry_after` (rendered into `app.env`);
`QueueRetryAfterTest` fails CI when a job's timeout reaches the default, the example or the Ansible default. Raising a
job's timeout above it means raising this first (or giving that job its own queue connection).

Users (`templates/redis-users.conf.j2`, rendered by Ansible into `redis/<role>-users.conf`, hashes only; no password on a
command line or in `docker inspect`): `default` is the app (no admin commands: CONFIG, DEBUG, ACL, SHUTDOWN, BGSAVE,
CLIENT LIST…, none of the other dangerous ones the app never sends: FLUSHALL, KEYS, SWAPDB, MIGRATE, RESTORE, SORT; FLUSHDB
only on the cache instance), `health` may only PING (the healthcheck), `admin`
is yours:

```bash
docker compose exec redis-queue redis-cli --user admin --askpass INFO memory    # asks for redis_admin_password
docker compose exec redis-cache redis-cli --user admin --askpass INFO stats
```

- **A password changes** (vault, then Ansible `--tags app`) only when the instance restarts:
  `docker compose stop -t 120 worker lab-worker scheduler && docker compose restart redis-queue && docker compose up -d`.
  The cache instance can restart any time (it comes back empty). `php artisan cache:clear` works once the cache is
  split; before that (cache on the queue instance) it is refused, because FLUSHDB there could empty the queues.
- **Locally:** `make up` runs both roles without passwords (queue 6379, cache 6380); `make redis-drill` runs production's
  pair with its users and checks it (CI runs it too, and the API suite and probes run against that pair).

### Memory budget (check before the cutover)

The pair's limits add up to 1.5 GB, less than the single Redis's 2 GB, but the server is shared with another product.
Before the cutover, on the server: `free -h` and `docker stats --no-stream` (every container, the other product's
included), and the single Redis's real use:
`docker exec trik-redis-1 sh -c 'REDISCLI_AUTH="$REDIS_PASSWORD" redis-cli --no-auth-warning INFO memory' | grep -E '^used_memory(_peak)?_human'`.
If the peak is above ~600 MB, raise `redis_queue_maxmemory` / `redis_queue_memory` (vars, defaults in `templates/env.j2`)
first. Keep each container's limit ~25% above its `maxmemory`: the AOF rewrite forks, and the copied pages count.

### The cutover (🔒 Abdo; ~10 minutes at a quiet hour, no logouts)

> **Do steps 2 to 6 in one sitting, and run no `docker compose up` or `docker compose run` in between** (not for a
> migration, not for a one-off `artisan`, not "just to look"). The new `compose.yml` starts `redis-queue` as a
> dependency of every app service, on the same `redis_data` volume the old `trik-redis-1` is still using: two Redis
> servers on one volume corrupt the AOF. `deploy.sh` refuses while the old container exists, and Ansible refuses to
> install the new `compose.yml` while it runs (unless `-e redis_cutover=true`, step 2). Deploys and Deploy-workflow
> rollbacks go through `deploy.sh`, so they refuse too; a hand-typed `docker compose` (or a cron calling it) does not check.
> Until step 6 is done, use `docker exec`/`docker compose exec`/`logs` only.

Sessions stay on the queue instance, which keeps the old volume and the old password, so the move signs nobody out. (The same
Ansible run applies `session_encrypt`: `true`, the default, signs every web user out once at step 6. Set it to `false` in
`vars.yml` first to do that another day.) Only
the cache moves, and it moves in a separate, reversible step.

0. **Release N is live**: the app that reads `REDIS_CACHE_*` and falls back to `REDIS_*` (the backend half of #361).
   Check the memory budget above. Announce planned maintenance in Trik HQ.
1. **Vault and vars:** add `redis_cache_password` and `redis_admin_password` (each `openssl rand -base64 36 | tr -d '/+=' | cut -c1-40`;
   all three Redis passwords different, 20+ characters); keep `redis_password`; `redis_cache_split: false` in `vars.yml`.
2. **Ansible** (`--tags app -e redis_cutover=true`): without the flag the run stops at "Refuse the new compose.yml while the
   old single Redis runs" (that is the guard; the flag says you are doing the cutover now). Writes the new `compose.yml`, `deploy.sh`, `.env`, `app.env` (`REDIS_HOST=redis-queue`,
   the cache still on the queue instance, database 1, as today) and `redis/*-users.conf`. Nothing restarts. From now
   until step 6, `deploy.sh` refuses to ship (it stops while the old `redis` container exists), and the box above applies.
   Don't fill in the `backup_s3_*` values in the same run: they change PostgreSQL's settings, so step 6 would restart the
   database too (about 14 seconds in rehearsal). Do that another day.
3. **Stop the consumers** (on the server, in `/srv/trik/infra/production`):
   `docker compose stop -t 120 worker lab-worker scheduler` (each worker finishes the job in hand).
4. **Count, save, stop the single Redis** (the old container is `trik-redis-1`; the new compose file no longer knows it):
   ```bash
   r() { docker exec trik-redis-1 sh -c 'REDISCLI_AUTH="$REDIS_PASSWORD" redis-cli --no-auth-warning "$@"' r "$@"; }
   r INFO keyspace; r LLEN trik-database-queues:default; r ZCARD trik-database-queues:default:delayed
   r BGSAVE; sleep 5; r INFO persistence | grep -E 'rdb_bgsave_in_progress|rdb_last_bgsave_status|aof_last_write_status'
   docker stop -t 60 trik-redis-1      # a clean stop fsyncs the AOF
   ```
5. **Start the pair:** `docker compose up -d --wait redis-queue redis-cache`. redis-queue loads the same volume; it also
   answers to `redis`, so the running API reconnects by itself (it answered with errors while Redis was down: 1 to 5 seconds in rehearsal). Check:
   `docker compose exec redis-queue redis-cli --user admin --askpass INFO keyspace` and `LLEN trik-database-queues:default`:
   the same counts as step 4, or more (the API keeps queuing webhooks). `INFO persistence`: `aof_enabled:1`.
6. **Recreate the app:** `docker compose up -d --remove-orphans` (api, workers, scheduler with the new `app.env`; removes the
   old container, the volume stays). The app answers 502 while the API is replaced: about 6 to 9 seconds in rehearsal. Then `/readyz`, Trik HQ → Health (both instances), the queue draining. Deploys work again.
7. **Split the cache** (now, or after a day of watching): `redis_cache_split: true` in `vars.yml`, Ansible `--tags app`,
   `docker compose up -d`. The API is replaced again, so the same gap as in step 6 (about 8 seconds in
   rehearsal), and the cache starts cold. A day later, database 1 of the queue instance
   (the old cache) can go: check it holds only cache keys
   (`redis-cli --user admin --askpass -n 1 --scan | grep -v -- '-cache-' | wc -l` prints 0), then `-n 1 FLUSHDB` as admin.

**If step 5 goes wrong** (redis-queue doesn't become healthy, or the counts are lower), or you stop after step 4, go back to the single Redis before step 6.
The same commands work if step 5 never started.
Plain `docker start` on purpose: `docker compose up` or `start` would bring redis-queue back on the same volume.

```bash
docker compose stop -t 60 redis-queue redis-cache     # first: never two servers on the volume
docker start trik-redis-1
docker start trik-worker-1 trik-worker-2 trik-lab-worker-1 trik-scheduler-1     # the names in `docker ps -a`
```

The app then runs as before step 3, but the new files are on the disk: the box above still applies until the cutover is done.

**Rolling back.** After step 7: `redis_cache_split: false`, flush database 1 of the queue instance first if it still holds
the old cache (stale values otherwise), Ansible `--tags app`, `docker compose up -d`. After step 6, back to the single
Redis (about 26 seconds of errors in rehearsal), in this order, so that Redis serves while Ansible runs:

1. Stop the consumers: `docker compose stop -t 120 worker lab-worker scheduler`.
2. Run Ansible from the commit before #361 (`git checkout 64dbb2cc`, `--tags app`, with production's own `vars.yml` and vault). It only writes files. From here to step 4, no other `docker compose up`
   or `run`: it would start the old `redis` beside redis-queue on the same volume.
3. `docker stop -t 60 trik-redis-queue-1`. Plain `docker`: the old compose file doesn't know that service.
4. `docker compose up -d --remove-orphans`: the old `redis` starts on the same volume (same Redis version and format).
5. Go back to `main` (`git checkout main`).

It also takes away what came with the new files until the next cutover: the shared private disk (files written on it can't be
opened meanwhile; the volume stays, nothing is deleted), the tombstone key, the workers' two minutes and memory.

Rolling back the app (Actions → Deploy) to a release from before #361 while the cache is split is safe: that release
reads `REDIS_CACHE_DB` (1) on `REDIS_HOST`, so its cache lands in database 1 of the queue instance, as before #361, never
in database 0 with the queues, sessions and locks. Flush that database first if the old cache is still there.

### Release notes for the release that ships #361 (release N)

- **What changes at release N:** the rate limiters, the sign-in (2FA) challenges, the Shopify/EasyOrders install states,
  the idempotency responses and the HQ idle/step-up marks move from database 1 to database 2 (the "durable" state, so a
  cache flush or eviction never touches it). The cache itself stays in database 1 (`REDIS_CACHE_DB=1`, before and after the
  split).
- **What users see (accepted):** rate-limit counters restart at zero (a limit is at worst not applied for one window);
  sign-in challenges, install flows and idempotent retries in flight at the moment of the release start over; **HQ staff
  are signed out once** (idle and step-up marks are gone: sign in again). Nothing is lost beyond that. Sellers' sessions
  (database 0) are untouched.
- **Optional mitigation**, right after release N is live and before the cutover (the single Redis still serves both
  databases). It copies the short-lived keys (TTL up to 1 hour: counters, challenges, install states, HQ marks) from
  database 1 to database 2, with their TTL, never overwriting what the new release already wrote. SCAN only, never KEYS.
  It also copies some short-lived plain cache entries, which expire there within the hour. Run it before the cutover
  (the old container is gone after step 6).

  ```bash
  r() { docker exec -i trik-redis-1 sh -c 'REDISCLI_AUTH="$REDIS_PASSWORD" redis-cli --no-auth-warning "$@"' r "$@"; }
  d=$(mktemp -d) && cd "$d"
  # raw key = Redis prefix (REDIS_PREFIX, default trik-database-) + cache prefix (CACHE_PREFIX, default trik-cache-) + key
  r -n 1 --scan --pattern 'trik-database-trik-cache-*' > keys   # SCAN, cache keys only
  wc -l < keys                                            # 0 means the pattern matched nothing: check the prefixes
  sed 's/^/TTL /' keys | r -n 1 > ttls                    # one TTL per key, same order
  paste -d' ' keys ttls | awk '$2 > 0 && $2 <= 3600 { print "COPY", $1, $1, "DB 2" }' | r -n 1 | sort | uniq -c   # 1 = copied, 0 = already there
  cd - >/dev/null && rm -r "$d"
  ```

### Alerts (Trik HQ → Health shows each instance)

Health lists both instances (queue first): memory used/peak/max, policy, AOF, last AOF write, evicted keys, and for the
queue instance the pending jobs and the oldest one. The queue instance turns `degraded` without AOF, after a failed AOF
write, with another policy than noeviction, with evicted keys or at 90% of maxmemory, and `down` when unreadable. The
cache instance is `down` when unreadable too (every workspace request still reads the suspension state from it, until
#514 adds a database fallback), and `degraded` at 95% (evicting is its job). The 80% below is an earlier warning than
Health's 90%.

| Signal (`INFO`) | Alert when | What to do |
|---|---|---|
| queue `used_memory` / `maxmemory` | > 80% | A backlog (workers down or slow, failed jobs piling up) or real growth: find it in Health's queues; raise `redis_queue_maxmemory` and the container limit. At 100% every job dispatch fails. |
| queue `aof_last_write_status`, `aof_last_bgrewrite_status` | not `ok` | The disk is full or failing: Redis refuses writes until the AOF can be written. `df -h`, then `docker compose logs redis-queue`. |
| queue `evicted_keys` | > 0 | Never expected (noeviction): the instance runs with the wrong settings. |
| cache `evicted_keys` rising with a falling hit rate | sustained | Not urgent: raise `redis_cache_maxmemory` if the budget allows. |
| a Redis container restarting | `docker inspect -f '{{.State.OOMKilled}}'` true | The container limit is too close to `maxmemory`: widen the gap. |

No alert channel watches these yet (only the backups have one): look at Trik HQ → Health during the first week after
the cutover.

## Backups

PostgreSQL is archived continuously and backed up every night, encrypted, on the server and (once its bucket is
set) off it: **[backups.md](backups.md)** (restore, drill, alerts).

## Everyday commands (on the server, in /srv/trik/infra/production)

```bash
docker compose ps                         # what runs, health
docker compose logs -f api worker         # logs (also: scheduler, edge, centrifugo, postgres)
docker compose exec api php artisan tinker
docker compose exec postgres psql -U postgres trik
```

## Security model, briefly

- The edge is the only published port (443), and only Cloudflare's ranges reach it, for the host and for
  Docker's own forwarding (`DOCKER-USER`). SSH is keys-only, no root, `deploy` only, fail2ban.
- The CI key is locked to `ci-deploy`: it can run `deploy <tag>` and nothing else.
- The API and workers log in as `trik_api` and work as `trik_app` (row-level security). Only `migrate` and
  `scheduler` get the owner password. The superuser is for administration only.
- The edge replaces `X-Forwarded-For` with the visitor's IP from Cloudflare, so per-IP limits can't be
  dodged with a forged header; the API trusts only the edge (`TRUSTED_PROXIES`, the same address as the edge's `EDGE_ADDRESS`).
- Secrets live in the Ansible vault and on the server (`.env`, `app.env`, `certs/`, all `0600`), never in Git.

## Before public sign-up

- **Bots:** the check on sign-up and password reset is off until its keys are set: [`bot-check.md`](bot-check.md).
- **Email:** set up in step 4 (otherwise `MAIL_MAILER=log`: verification and password resets don't go out).
- **Backups:** pgBackRest to S3 (ADR 0011) is not set up yet. Until it is, take a Hostinger snapshot
  before each release that has migrations.
- **Monitoring:** uptime checks from outside (KVM 1) are not set up yet.

## Tested

The full stack was deployed with `deploy.sh` from a registry (first deploy, an upgrade, and a broken release
that rolled back by itself); checked through the edge: landing pages, 404, cache headers, `www` redirect,
health and readiness, sign-up, queue worker, scheduler as owner, forged `X-Forwarded-For` (per-IP limit still
applies), 5 MB body (413), WebSocket (101), unknown host refused. Ansible: syntax check and `ansible-lint`
(production profile). Not yet run against a real server.
