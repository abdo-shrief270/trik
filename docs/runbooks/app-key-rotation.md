# Runbook: APP_KEY management and rotation (#362)

`APP_KEY` is Laravel's encryption key. Losing it loses every secret Trik keeps for sellers. Leaking it exposes them.
This runbook says how to keep it, how to change it, and what to do if it may have leaked.

## What the key protects

- **Encrypted columns** (each listed in the registry of `php artisan trik:keys:reencrypt`):
  - `whatsapp_numbers.credentials`: the provider API keys and webhook secrets of every number;
  - `commerce_stores.access_token` and `commerce_stores.webhook_secret`: Shopify and EasyOrders access;
  - `users.two_factor_secret` and `users.two_factor_recovery_codes`: two-step sign-in;
  - `compliance_requests.subject` and `.export`: privacy requests;
  - `platform_lab_environments.secrets`: System Lab sandboxes.
- **Keyed hashes** (not encrypted, so `trik:keys:reencrypt` can't rewrite them): the "do not message" tombstones of
  erased customers (`contacts_optout_tombstones.phone_hash`, an HMAC from a secret derived from the key; owner decision
  2026-12-18). A lookup tries the current key and every key in `APP_PREVIOUS_KEYS`, and a match under an old key is
  copied under the new one. A tombstone not met again before its key leaves `APP_PREVIOUS_KEYS` no longer matches: the
  number would be messageable again if re-imported. So keep retired keys in `app_previous_keys` (they are kept for the
  backups anyway) unless the key leaked; after a leak, accept that loss or ask the seller to re-record those opt-outs.
- **Cookies**: the session and XSRF cookies are encrypted with it.
- **Signed links**: email verification links (valid 60 minutes).
- **Backups**: a database backup holds these columns encrypted with the key of its day.

## Rules

- **One key per environment.** Production, staging, each developer machine and CI have their own key. Never copy
  production's key anywhere else. A key seen outside its environment counts as leaked.
- The key lives in the Ansible vault (`app_key`, `infra/ansible/vault.yml`) and in its escrow (below). Nowhere else:
  not in chat, tickets, PRs, commits or shell history.
- `app.env` on the server is written by Ansible. Don't edit it by hand. Ansible never prints it (`diff: false`).
- Never remove a key from both `app_key` and `app_previous_keys` while a row or a backup may still need it.

## How Laravel rotates

- `APP_KEY` encrypts. `APP_PREVIOUS_KEYS` (comma-separated, newest first) only decrypts and checks signatures.
- So after the switch, old rows, old cookies and old signed links still work. New writes use the new key.
- `trik:keys:reencrypt` rewrites every encrypted column with the new key. After it, the database needs only the new key.
- The vault keeps the old keys as a list, `app_previous_keys`. Ansible joins it into `APP_PREVIOUS_KEYS`. An empty list
  gives an empty value.

## Key escrow

Each key (current, and retired ones still needed by a backup) is kept in two places, by two people:

| | Who | Where |
|---|---|---|
| Copy 1 | `<PERSON 1>` | `<password manager, item "Trik production APP_KEY">` |
| Copy 2 | `<PERSON 2>` | `<second place, e.g. a sealed offline copy in a safe>` |

- Each entry has: the key, its environment, the date it became current, the date it was retired.
- A new key goes into both copies **before** it goes into the vault.
- A retired key stays in escrow until the oldest backup that may need it has expired. Backups keep up to 4 weekly
  full backups (`docs/runbooks/backups.md`), so keep it **at least 5 weeks** after re-encryption finished. Then
  delete it from both copies and note the date.
- Check both copies once a quarter (that they open, and that the fingerprint matches, see "Fingerprint").

### Fingerprint

To compare keys without showing them, use the first 12 characters of their SHA-256:

```bash
# on the server, in /srv/trik/infra/production
docker compose exec api php -r 'echo substr(hash("sha256", getenv("APP_KEY")), 0, 12), PHP_EOL;'
# on your machine, for a key from escrow (read without echo, so it stays out of shell history)
read -rs KEY && printf '%s' "$KEY" | sha256sum | cut -c1-12; unset KEY
```

## Before a rotation

1. **The code is live.** The release running in production has `trik:keys:reencrypt` (release with #362).
2. **Pin the lab secret.** `shopify_lab_secret` must be set in the vault. Empty, it is derived from `APP_KEY` and
   changes with it (the one derived from a previous key is still accepted, but only while that key is listed). Lab
   numbers' webhook secrets are random and stored with the number: the re-encryption covers them. Generate it with
   `openssl rand -base64 36 | tr -d '/+=' | cut -c1-40`. Apply (Ansible, `--tags app`, then recreate the services, see
   steps 4 and 5 below) and run one System Lab check in Trik HQ. It must pass.
3. **Backup.** On the server: `./backup.sh full`. Check Trik HQ → Operations: a full backup from the last hour, in both
   repositories.
4. **Escrow.** Both copies hold the current key, and its fingerprint matches the server's.
5. **Drill.** A drill (below) passed on staging or locally in the last 90 days, with the release you run.
6. **Pick a quiet hour.** Announce it if you like (Trik HQ → announcements). No downtime is expected.

## The rotation

Commands with `ansible-playbook` run on your machine, in `infra/ansible`. The others run on the server as `deploy`, in
`/srv/trik/infra/production`.

1. **Generate the new key**, on your machine, in `apps/api`:
   ```bash
   php artisan key:generate --show      # prints a key, changes nothing
   ```
2. **Escrow it.** Put the new key in both escrow copies, marked "not yet current".
3. **Edit the vault** (`ansible-vault edit vault.yml`):
   ```yaml
   app_key: "base64:…the new key…"
   app_previous_keys:
     - "base64:…the old key…"
   ```
4. **Write `app.env`:**
   ```bash
   ansible-playbook -i inventory.ini site.yml --ask-vault-pass -e ansible_user=deploy --tags app
   ```
5. **Restart every app container**, so each one has both keys:
   ```bash
   docker compose up -d --force-recreate api worker lab-worker scheduler
   ```
   (Or Actions → Deploy → Run workflow with the live release.) Until a container restarts, it only knows the old key.
   That is safe for a few seconds, but don't go on before all are recreated.
6. **Check every container:**
   ```bash
   for c in $(docker compose ps -q api worker lab-worker scheduler); do     # every replica, workers included
     printf '%s ' "$(docker inspect -f '{{.Name}}' "$c")"
     docker exec "$c" php -r 'echo substr(hash("sha256", getenv("APP_KEY")), 0, 12), " previous=", count(array_filter(explode(",", (string) getenv("APP_PREVIOUS_KEYS")))), PHP_EOL;'
   done
   curl -fsS https://api.trik.chat/readyz
   ```
   Each container must show the new key's fingerprint and `previous=1`. Sign in to the web app and open the inbox.
7. **Re-encrypt, dry run first** (it uses the owner role, like migrations):
   ```bash
   docker compose run --rm -T migrate php artisan trik:keys:reencrypt --dry-run
   ```
   It prints one line per database (owner connection: `owner` is the catalog and shard 1, `shard_<id>_owner` the
   others) and table: values, already current, would re-encrypt, unreadable. Write the numbers down. It must report
   **0 unreadable**; if not, stop (see "Undecryptable rows").
8. **Re-encrypt for real, the catalog then one shard at a time:**
   ```bash
   docker compose run --rm -T migrate php artisan trik:keys:reencrypt --shard=catalog
   docker compose run --rm -T migrate php artisan trik:keys:reencrypt --shard=<id>     # each shard id (1, 2, …)
   ```
   It works in batches (`--batch`) and can be stopped and run again: it skips rows already on the new key.
   Each run must exit with code 0. If it stops with `Allowed memory size … exhausted` (privacy-request exports can be
   large), run it again with a smaller batch, e.g. `--batch=20`: finished batches stay done.
9. **Verify.** Run the dry run again. It must report **0 rows to rewrite** and 0 undecryptable. A second real run must
   change 0 rows. Compare with the numbers from step 7.
10. **Escrow.** Mark the new key "current since <date>" and the old one "retired <date>, needed by backups until
    <date + 5 weeks>". Take a fresh full backup (`./backup.sh full`): it is the first one that needs only the new key.
11. **Wait 14 days.** Old cookies and signed links still carry the old key. 14 days is well past the session lifetime
    and the 60-minute verification links.
12. **Remove the old key** from the vault: `app_previous_keys: []`. First, with the old key still listed, run the dry
    run (step 7) once more: it must report **0 to re-encrypt** and 0 undecryptable. Anything still on the old key (a
    container or one-off run that was started before step 5 and kept writing with it) is lost the moment the key goes:
    run step 8 again until it reports 0. Then run step 4 and step 5 again.
13. **Check:** step 6 shows `previous=0` everywhere. The dry run (step 7) still reports 0 rows and 0 undecryptable.
    Sign in to the web app.
14. **After 5 more weeks** (when no backup needs it), delete the old key from both escrow copies.

## Rollback

Swap the keys; never drop one. Whatever was encrypted in between needs the key you are leaving.

- **Before step 8 (nothing re-encrypted yet):** `app_key` = the old key, `app_previous_keys` = [the new key]. Steps 4–6.
  Whatever the app wrote in between is on the new key. Before you remove the new key from the list, run
  `trik:keys:reencrypt` (step 8) to bring those values back to the old key, then the dry run: it must report
  **0 to re-encrypt** and 0 undecryptable (a value still on the new key shows as "would re-encrypt", not as
  undecryptable, and is lost when the new key goes).
- **After step 8:** the same swap, then run `trik:keys:reencrypt` again. It rewrites the rows back to the old key.
  Verify as in step 9.
- **After step 12 (the old key already removed):** put it back as a previous key from escrow. Steps 4–6.
- **Restoring a backup from before the rotation:** the restored rows use the old key. Add it back to
  `app_previous_keys` (from escrow) before the app starts on the restored database, then re-encrypt.

### Undecryptable rows

The command exits with code 1 and lists them, one per line: `<connection> <table>.<column> <id>` (the connection
names the database: `owner` for the catalog and shard 1, `shard_<id>_owner` for the others). It never prints a value. Don't remove any key. Find which key the row needs: try
each retired key from escrow, as a previous key, in a local or staging copy. If no key opens it, the secret is lost:
the seller reconnects that number or store, or sets up two-step sign-in again.

## Emergency rotation (the key may have leaked)

Treat it as an incident (`incident-template.md`). Rotate at once, and **skip the 14-day wait**: while the leaked key is
a previous key, anyone holding it can still forge cookies and signed links.

1. Steps 1–10 of the rotation, now. Back up first if you can, but don't wait for the off-server copy.
2. Remove the leaked key right after step 9 (step 12 and 13). Everyone signs in again; unused verification links stop
   working. Keep the leaked key in escrow only for old backups.
3. Anyone with the key and a copy of the database can read the secrets in it. Rotate those at their source:
   - **WhatsApp numbers:** a new API key per number at 360dialog (or a new Meta system-user token), then reconnect the
     number (it gets a new webhook secret).
   - **Stores:** a new Shopify access token per store (the seller reinstalls the app); EasyOrders tokens and webhook
     secrets (the seller reconnects the store).
   - **Two-step sign-in:** reset it for every user who has it; they set it up again.
   - **System Lab:** a new `shopify_lab_secret`; lab environments can be deleted and created again.
   - **Privacy requests:** `compliance_requests` holds customers' personal data (the subject of a request and its
     export). A leaked key with a copy of the database is a possible personal-data breach: record it in the
     incident and get the legal review (#430) of what must be notified.
4. If `app.env` or the vault leaked (not only the key), assume every secret in it leaked. What the vault holds today:
   - Database: `postgres_superuser_password`, `db_owner_password`, `db_api_password`.
   - Redis: `redis_password`, `redis_cache_password`, `redis_admin_password`. Centrifugo: `centrifugo_api_key`, `centrifugo_token_hmac_secret`.
   - Meta: `meta_app_secret`, `meta_webhook_verify_token`.
   - Shopify app: `shopify_client_secret` (put the old one in `shopify_previous_client_secret` while it changes).
   - Email (Resend): `mail_smtp_password` (the API key).
   - Backups: `backup_s3_key` / `backup_s3_key_secret` (R2 token), `backup_alert_url` (the dead man's switch URL), and
     `backup_cipher_pass` (a new pass means a new pgBackRest repository: see `backups.md`).
   - Containers: `ghcr_token`.
   - Cloudflare origin certificates: `origin_cert_key`, `origin_hq_cert_key` (revoke and issue new ones).
   - Admin access: `platform_access_aud` is not secret, but check the Cloudflare Access policy and its logs.
   - Outside the vault: the GitHub secrets (`DEPLOY_SSH_KEY`, the `status` environment) and 360dialog/Meta logins.
5. Write down what was rotated, when, and by whom, in the incident.

## Drill

Run it on staging or locally (with two shards: `make replica-up` and the two databases `make shards-test` uses), with
the release you will run. Never with a production key.

- [ ] Start with key A. Create encrypted data on both shards: a connected number, a Shopify and an EasyOrders store,
      a user with two-step sign-in, a privacy request, a lab environment.
- [ ] Set the lab secret explicitly. A System Lab check passes.
- [ ] Rotate to key B with `APP_PREVIOUS_KEYS` = A. Restart. Sign in (with two-step), open the inbox, run a lab check.
- [ ] `trik:keys:reencrypt --dry-run`: counts match the data you created. 0 undecryptable.
- [ ] Real run with a small `--batch`; stop it half way (Ctrl-C), run it again: it finishes, nothing is done twice.
- [ ] Dry run again: 0 to rewrite. A second real run changes 0.
- [ ] Remove A. Everything above still works.
- [ ] Rollback: swap back to A with B as previous, re-encrypt, check, swap again.
- [ ] Break one row (encrypt it with a third key C): the command exits non-zero and names the row.
- [ ] Note the date, the release, the row counts and how long the real run took in the table below.

| Date | Where | Release | Rows | Real run took | By |
|---|---|---|---|---|---|
| | | | | | |
