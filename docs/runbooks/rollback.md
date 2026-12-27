# Rolling back

What to undo depends on what broke. Go top to bottom and stop at the first step that fixes it: each later one is
slower and touches more. Write what you did in the incident notes ([`incident-template.md`](incident-template.md)).

| What broke | Undo with | Time |
|---|---|---|
| A new feature misbehaves for some sellers | its feature flag (Trik HQ, the workspace's features, or `FEATURE_*` via Ansible) | seconds |
| The release itself (errors, a bad screen, a slow endpoint) | the previous release (below) | ~3 minutes |
| A server setting (`app.env`, compose, Caddy) | the previous value in `infra/ansible` (git revert), then Ansible `--tags app` | ~5 minutes |
| Data (a bad migration, a deleted table) | a point-in-time restore ([`backups.md`](backups.md#restore)) | up to 1 hour |

## 1. Turn the feature off

New behaviour ships behind a flag that is `none` in production (CLAUDE.md, "Feature flags"). In **Trik HQ** ([`feature-rollout.md`](feature-rollout.md)):

- one shop: the workspace › **Features** › **Override** off;
- everyone: **Features** › the feature › **Emergency off** (it beats plans, picks and overrides).

Both take effect within seconds on every server (the flags are cached through `Generational`). If HQ can't be reached, set
the `FEATURE_<NAME>` value in the Ansible template and run Ansible (`--tags app`): it decides only for a feature HQ has no rule for.
Nothing is deleted: turning it on again resumes.

## 2. Deploy the previous release

**Going below v1.8.0?** Run the flags guard first ([`v1.8.0.md`](../releases/v1.8.0.md#5-rolling-back)): an older release would turn on what a
rule or an emergency off keeps off.

**Actions → Deploy → Run workflow → release:** type the release to go back to (e.g. `v1.7.0`). It must be a published,
full release whose images were built. On the server it runs `infra/production/deploy.sh <tag>`, which pulls the images,
runs `trik:migrate` (nothing new for an older release), switches every service and waits for `/healthz` and `/readyz`;
if those fail it goes back to the last release that passed (`.live_tag`).

By hand, as `deploy` on the server (see [`deploy.md`](deploy.md#choosing-the-production-release-and-rolling-back)):

```bash
cd /srv/trik/infra/production
cat .live_tag .previous_tag          # what runs now, and before
./deploy.sh "$(cat .previous_tag)"
```

**Going below v1.11.0 with the Go services on?** The deploy refuses while a workspace has "Fast campaign sender": turn it off in HQ first. Receiving goes back to
Laravel by itself ([`go-services.md`](go-services.md#releases-and-going-back-to-an-older-one)).

**Going below v1.14.0?** Older releases don't read the queue `long`: imports and exports that were asked for and not finished wait there for ever, and the page
says "being prepared". Once the older release runs, let one worker of its own work them off (it ends by itself after two hours; `docker compose ps -a`
shows it), also when a deploy failed and the server went back by itself:

```bash
cd /srv/trik/infra/production
docker compose run -d --rm worker php -d memory_limit=384M artisan queue:work redis --queue=long --tries=3 --max-time=7200 --memory=256
```

**Migrations are not undone.** Every migration is additive and safe while the previous release serves (the rule for
every PR), so the older release simply ignores new tables and columns. Each release's notes (`docs/releases/vX.Y.Z.md`,
"Rolling back") list what stops working and whether any `down` is worth running; run one only when the notes say so,
newest first, and **before** switching back, while the newer release's image is still set. The older image doesn't have the newer
files: after the switch the command says "Migration not found" and does nothing. The newer release is still serving at that moment and
may fail without what the `down` removes, so switch back right after it:

```bash
# the release notes give the exact command; migrations run through the `migrate` service (the owner role). E.g. the
# newest migration only:
docker compose run --rm migrate php artisan migrate:rollback --database=owner --step=1 --force
# with more than one shard, the same on each shard's owner connection too (--database=shard_<N>_owner)
```

After a rollback: check HQ → Health (queues draining, no failed-jobs alert), `/v1/status`, and the error tracker or the
logs (`docker compose logs --since 10m api worker`) for the errors that started it.

## 3. Undo a server setting

Server configuration reaches the server only through `infra/ansible` (never by hand over SSH). Revert the change in git
(a PR, like any other), then on your machine in `infra/ansible`:

```bash
ansible-playbook -i inventory.ini site.yml --ask-vault-pass -e ansible_user=deploy --tags app
```

This rewrites `/srv/trik/infra/production/app.env` and the compose files. It restarts nothing: then, on the server, recreate the
containers whose settings changed:

```bash
cd /srv/trik/infra/production && docker compose up -d
```

Ansible refuses `--tags app` while the old single Redis runs ([`deploy.md`](deploy.md), "Redis roles").

## 4. Restore data

Only for lost or corrupted data: a point-in-time restore replaces the database with its state at a moment, and loses
every write after it. Put the app in maintenance mode first and follow [`backups.md`](backups.md#restore). 🔒 Abdo.
