# Database backups

PostgreSQL is backed up by **pgBackRest**, inside the `postgres` container (`infra/production/postgres`), into two
repositories:

| | Where | Protects against | Keeps |
|---|---|---|---|
| **repo1** | the `pg_backup` volume on the server | a bad migration, a deleted table, a bad release | 2 weekly full backups and their WAL |
| **repo2** | an S3-compatible bucket off the server (Cloudflare R2, since 2026-12-26) | losing the server or its disk | 4 weekly full backups and their WAL |

- **Continuous WAL archiving:** every change is shipped within about a minute (`archive_timeout=60`), so a restore
  loses at most the last minute. Measured: a commit was archived 61 s later and was in the restore.
- **Schedule** (cron, UTC, `/etc/cron.d/trik-backup`): full on Sunday 02:30, differential on other days at 02:30,
  a check every 5 minutes.
- **Encryption:** every file in both repositories is encrypted (AES-256) with `backup_cipher_pass` from the vault.
  **Keep a copy of that passphrase outside the server** (a password manager): without it, no backup can be read.
- **Trik HQ → Operations** shows what `check` (every 5 minutes) and `drill` (monthly cron, 1st at 04:15) last
  wrote to `status/backups.json` and `status/drill.json`: per repository, its state, last full and differential
  backup, and its last drill with the time it took; and WAL archiving. A check older than 15 minutes shows as stale
  (#426).
- **Restore drill:** `./backup.sh drill` restores each repository in turn into its own throwaway container and opens
  it. That container sees only the repository being drilled, so the backup and every WAL segment it replays come
  from that repository: a repo2 drill proves the bucket alone is enough. Cron runs it on the 1st of every month,
  which covers #352's quarterly drill three times over (HQ marks a drill as due after 35 days). On the test stack
  one repository took between 6 and 90 s. Also run it after every change to the image. A failed drill pings `/fail`.

**Not backed up:** Redis (queues and sessions) and Redpanda, where the Go services run. What Redpanda holds is in PostgreSQL within a second; after a restore start with
an empty one ([`go-services.md`](go-services.md#what-is-kept-in-redpanda-and-privacy)).

## Recovery objectives

#352's targets are RPO ≤ 5 minutes and RTO ≤ 1 hour.

| What happened | Restore from | Data lost (RPO) | Back up in (RTO) |
|---|---|---|---|
| A bad migration, a deleted table, a bad release | repo1, to a point in time | whatever came after the chosen moment (by design) | minutes: the restore takes about as long as a drill, plus checking |
| The database volume is lost or corrupt, the server is fine | repo1, to the latest change | about the last minute (`archive_timeout=60`, async push) | minutes |
| The server is lost | repo2 (the bucket) | about the last 1–2 minutes, which never left the server | about an hour: a new server with Ansible, a restore from the bucket, a deploy. Practise it before you need it |
| The server and the bucket are both lost or wiped | nothing | everything | — |

Getting the "server is lost" RTO down to minutes needs a streaming replica on a second server: #503.

Everything is on the server in `/srv/trik/infra/production`, run as `deploy`:

```bash
./backup.sh info            # what each repository holds, oldest and newest
./backup.sh check           # archiving lag, and each repository reachable and fresh (what cron runs)
./backup.sh diff            # a differential backup now (full: a full one)
./backup.sh drill           # restore each repository in turn into a throwaway container; prints counts and times
./backup.sh drill 2         # only repo2
journalctl -t trik-backup   # what cron's runs printed
```

## Add the off-server copy (Cloudflare R2)

**Done on 2026-12-26** (bucket `trik-backups`, a token of its own; `drill 2` passed in 78 s). The steps stay for a new server or bucket.

Abdo does steps 1–4: they need the Cloudflare account, the vault and a release.

1. Cloudflare → **R2** → *Create bucket* `trik-backups` (location hint: Eastern Europe). Leave it private, with no
   public access or custom domain.
2. R2 → *Manage API tokens* → *Create API token*: **Object Read & Write**, *apply to specific buckets only*:
   `trik-backups`. No TTL (rotate it instead, below). Under *Client IP Address Filtering*, allow only the server's
   public IPv4 and IPv6 addresses: a leaked key then can't be used from anywhere else (if the server's address
   changes, backups to repo2 fail and `check` alerts). Note the access key ID, the secret, and the S3 endpoint
   `https://<account-id>.r2.cloudflarestorage.com`.
3. In the vault (`ansible-vault edit vault.yml`): `backup_s3_bucket: trik-backups`,
   `backup_s3_endpoint: <account-id>.r2.cloudflarestorage.com` (no `https://`), `backup_s3_region: auto`,
   `backup_s3_key`, `backup_s3_key_secret`. All five, or Ansible refuses to run: a half-filled set would quietly
   keep backups on the server only. `backup_cipher_pass` must already be set (below).
4. **The release first.** Publish the release that contains PR #505 (per-repository drill status) and let it
   deploy before you run Ansible with this `backup.sh`; this holds for any Ansible run after that merge, with or
   without a bucket. A release ships only the API: `backup.sh` reaches the server through Ansible (`tasks/app.yml`
   copies it). The new `backup.sh` writes `status/drill.json` as `{"drills": […]}`; the new API reads that and the
   old flat shape, the old API only the flat one. Run in the other order, HQ shows **"repository 1 FAILED to
   restore"** after the next drill (step 6, or the monthly cron).
5. `ansible-playbook -i inventory.ini site.yml --ask-vault-pass --tags app,backups`. This writes `.env`, rebuilds
   the postgres image (`trik-pgbackrest` changed) and restarts PostgreSQL once (a few seconds, so the API answers
   503 briefly), creates the stanza in the bucket (repo1's already exists and is skipped), and makes the bucket's
   first full backup.
6. `./backup.sh check` (it must list repo2 as `offsite` and pass), then `./backup.sh drill 2`. HQ → Operations
   shows repo2 at the next check.

**The first stanza-create.** pgBackRest does not create the bucket; it must exist and the `/trik` path in it must be
empty. Until `init` has created the stanza there, every WAL push fails, for repo1 too: pgBackRest reports a
failure when any repository fails, and PostgreSQL keeps the WAL and retries. Ansible runs `init` right after the
restart, so this lasts seconds. If `init` fails (a wrong key, endpoint or bucket name), archiving stays down and
`check` alerts within 5 minutes. Fix the settings, or empty `backup_s3_bucket`, and run Ansible again before the
4 GiB WAL queue fills (see below).

Any S3-compatible storage works the same way (AWS S3 in an EU region, Backblaze B2, Wasabi…). CI tests repo2
against Garage, an S3-compatible server behind a self-signed TLS terminator
(`infra/production/test-backups.sh s3`). Only that test turns TLS verification off.

### The token can delete backups

pgBackRest has to list, read and delete in the bucket: `info`, `check` and restores read it, and retention deletes
expired backups and their WAL. R2 has only two object permissions, *Read* and *Read & Write*, so a write-only token
is not possible: a token that can write can also delete. Someone who takes over the server can therefore wipe the
off-server copy too. What limits that today:

- the token reaches only `trik-backups`, nothing else in the account, and only from the server's addresses;
- the vault stays off the server (Ansible runs from Abdo's machine).

The server itself has to hold the token and the passphrase (in `.env` and the postgres container's environment) to
back up and restore. Whoever takes it over can therefore also read the off-server copy, not only delete it: the
encryption protects the backups from Cloudflare and from a leaked token, not from a compromised server.

Not done (an open question for Abdo): a second copy the server cannot touch. That could be an R2 *bucket lock*
rule on the WAL prefix shorter than the retention period, or a periodic copy made from somewhere else with its own
credentials.

### Lifecycle and retention

pgBackRest manages retention: repo2 keeps 4 full backups (about four weeks) and the differentials and WAL they need,
and `expire` deletes the rest after each backup. **Add no R2 lifecycle rule that deletes objects by age.** It would
delete WAL or files that a retained backup still needs, and the backup would only fail when you restore it. Keep R2's
default rule that aborts incomplete multipart uploads after 7 days.

### The passphrase

`backup_cipher_pass` (32+ characters, Ansible refuses less) encrypts both repositories with AES-256. Cloudflare
only ever sees ciphertext. Without the passphrase, repo2 is useless after losing the server, so keep a copy in a
password manager, away from the server and the vault file. It can't be changed in place: a new passphrase needs a
new, empty repository path and a new full backup.

### Rotating the token

Do this once a year, and at once if the token may have leaked.

1. R2 → *Manage API tokens* → create a new token with the same scope (Object Read & Write, `trik-backups` only).
2. Put the new key and secret in the vault (`backup_s3_key`, `backup_s3_key_secret`).
3. `ansible-playbook … --tags app,backups`: this restarts PostgreSQL with the new token (a few seconds).
4. `./backup.sh check`, then `./backup.sh drill 2`. Both must pass.
5. Delete the old token in Cloudflare. Until then, both tokens work.

### Cost

R2 pricing at the time of writing (check Cloudflare's page): storage $0.015 per GB-month, Class A requests (writes,
lists) $4.50 per million, Class B requests (reads) $0.36 per million, no egress fees. The free tier each month covers
10 GB-month, 1 million Class A and 10 million Class B requests.

- **Requests** (R2 counts lists and writes as Class A, reads and `HEAD` as Class B), a month:
  - WAL: at most one segment a minute (`archive_timeout=60`): about 44,000 uploads (A), and about as many existence
    checks (B).
  - Backups: about 1,300 files per full backup, fewer per differential, plus `expire`'s lists: about 10,000–15,000 (A).
  - `check` every 5 minutes runs `info --repo=2`: 8,640 runs. Each one reads `backup.info` and `archive.info` (B) and
    lists the WAL directories to find the oldest and newest segment (A). At up to 5 of each, that is up to about
    45,000 A and 45,000 B.
  - The monthly drill reads one full backup, its differential and its WAL: about 10,000 (B).
  - Total: up to about 105,000 Class A (a tenth of the free million) and about 100,000 Class B (1 % of the free
    10 million). Still free, with plenty of room. Checking every minute instead would still fit.
- **Storage:** zstd-compressed. Four full backups, the differentials and four weeks of WAL come to about 2–3 times
  the compressed database. It stays free until that passes 10 GB, roughly a 10–15 GB database. After that it is about
  $0.015 per GB: a 50 GB bucket costs about $0.60 a month.

## Get told when something is wrong

`backup_alert_url` in the vault: a dead man's switch, e.g. a free [healthchecks.io](https://healthchecks.io) check
with *period 5 minutes, grace 15 minutes*. Every good check pings it, a bad one pings `/fail`, so it emails you both
when a backup or archiving fails and when the checks stop (the server is down). A check fails when:

- the oldest WAL segment waiting to be archived is more than 5 minutes old, or the last attempt failed;
- a repository can't be reached or read, e.g. `repo2: unreachable or unreadable (HostConnectError)`. Only the error
  class is shown, never the endpoint;
- a repository has no backup yet, or its last backup is more than 26 hours old.

Each problem names its repository, in syslog, in the `/fail` ping and in HQ → Operations. A failed restore drill
also pings `/fail` (`restore drill failed: repo2`). The next good check pings again and clears it.

If archiving stays down, PostgreSQL keeps WAL up to 4 GiB (`archive-push-queue-max`) and then drops it rather than
filling the disk. The backups then have a gap until the next full backup, so fix it and run `./backup.sh full`.

## Restore

**First, stop and think.** Is it a whole-database problem? A single bad row is better fixed from a drill restore
(restore, copy the rows out, put them back) than by rolling the whole database back.

### Point in time (e.g. before a bad migration or a deleted table)

```bash
cd /srv/trik/infra/production
docker compose stop api worker scheduler edge       # nothing writes while you restore
docker compose stop postgres
docker compose run --rm --no-deps -u postgres --entrypoint trik-pgbackrest postgres \
  restore --delta --type=time --target="2026-12-01 09:59:00+00" --target-action=promote
docker compose up -d postgres && docker compose up -d
curl -s https://api.trik.chat/readyz
./backup.sh full                                     # a new timeline deserves a fresh full backup
```

Use `--repo=2` when the server's own repository is gone. Use no `--type` to replay to the latest change.

### New server (the old one is lost)

1. Set the new server up with Ansible from the same vault. Its `pg_backup` volume is empty and repo2 holds the
   backups. Stop before the first deploy.
2. Restore from repo2 into the empty `pg_data` volume:
   `docker compose run --rm --no-deps -u postgres --entrypoint trik-pgbackrest postgres restore --repo=2`
3. `docker compose up -d postgres`, then `./backup.sh init` and `./backup.sh full`, then deploy the last release
   (Actions → Deploy → Run workflow).

## Upgrading PostgreSQL or pgBackRest

`infra/production/postgres/Dockerfile` pins the pgBackRest release and its checksum. pgBackRest is built from source
because Alpine's stable package (2.58) rejects PostgreSQL 19.0. A major PostgreSQL upgrade needs a dump and restore
or `pg_upgrade`, plus `stanza-upgrade`: plan it, and run a drill afterwards.

Not done yet: a streaming replica on a second server (#503, split out of #352), for minutes instead of an hour of
RTO.
