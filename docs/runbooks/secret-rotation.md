# Rotating secrets

Every production secret lives in the Ansible vault (`infra/ansible/vault.yml`, encrypted; the shape is
`vault.example.yml`) and reaches the server only through Ansible: change the vault, then on your machine in
`infra/ansible`:

```bash
ansible-vault edit vault.yml
ansible-playbook -i inventory.ini site.yml --ask-vault-pass -e ansible_user=deploy --tags app
```

Rotate at once when a secret may have leaked (in git, a log, a screenshot, a chat; a committed secret is rotated, never
allow-listed), when someone with access leaves, and on the schedule below. Then check it's no longer accepted where
you can.

| Secret | Vault key(s) | How | Users notice |
|---|---|---|---|
| `APP_KEY` (encrypts provider credentials, 2FA secrets, store tokens; signs links and cookies) | `app_key`, `app_previous_keys` | **Its own runbook:** [`app-key-rotation.md`](app-key-rotation.md) (two steps, `trik:keys:reencrypt`) | nothing, if followed |
| Meta app secret, webhook verify token | `meta_app_secret`, `meta_webhook_verify_token` | Rotate in the Meta app dashboard, update the vault, Ansible. Webhooks signed with the old secret fail until then: do both within minutes | a short gap in inbound messages (Meta retries) |
| 360dialog API keys | none: per number, stored encrypted (`whatsapp_numbers.credentials`) | The seller (or staff) reconnects the number, which stores the new key | none |
| Shopify app client secret | `shopify_client_secret`, `shopify_previous_client_secret` | Put the old one in `shopify_previous_client_secret`, the new one in `shopify_client_secret`, Ansible; rotate in Shopify's dashboard; empty the previous one a day later | none |
| Store tokens and webhook secrets (Shopify, WooCommerce, EasyOrders, custom API keys) | none: per store, encrypted or hashed | The seller reconnects the store, or rotates its API key in Settings › Stores (24 hours of overlap) | none |
| Database passwords (`trik_owner`, `trik_api`) | `db_owner_password`, `db_api_password` | `alter role … password` as the superuser, update the vault, Ansible restarts the services | a few seconds of errors during the restart |
| Redis passwords (queue, cache, operators) | `redis_password`, `redis_cache_password`, `redis_admin_password` | Update the vault, Ansible (`--tags app`) rewrites the Redis settings and `app.env` and restarts what changed | a few seconds; sessions survive on the queue instance |
| Redpanda's users, the Go services' database users | `go_redpanda_*`, `go_db_*` | [`go-services.md`](go-services.md#changing-a-password) | none |
| Centrifugo API key, token HMAC secret | `centrifugo_api_key`, `centrifugo_token_hmac_secret` | Update the vault, Ansible. Browsers reconnect with new tokens | live updates pause for seconds |
| Backup cipher passphrase | `backup_cipher_pass` | **Not rotatable in place**: every backup in the repository is encrypted with it. A new passphrase needs a new pgBackRest repository and a fresh full backup ([`backups.md`](backups.md)) | none |
| Off-server backup token (Cloudflare R2) | `backup_s3_key`, `backup_s3_key_secret` | [`backups.md`](backups.md#rotating-the-token) | none |
| Cloudflare origin certificates | `origin_cert_pem`, `origin_cert_key`, `origin_hq_cert_pem`, `origin_hq_cert_key` | Issue new ones in Cloudflare, vault, Ansible (`--tags app`) | none |
| Error tracker DSN, OTel collector headers (#31) | `sentry_dsn`, `otel_exporter_otlp_headers` | New key in the service, vault, Ansible; revoke the old one there | none |
| Turnstile secret key (#364) | `turnstile_secret_key` | Rotate in Cloudflare → Turnstile → the widget, vault, Ansible. Forms keep working: the site key doesn't change ([`bot-check.md`](bot-check.md)) | none |
| Alert URLs (healthchecks.io) | `platform_alert_url`, `backup_alert_url` | New check URL, vault, Ansible; delete the old check | none |
| Staff accounts | none (HQ) | Access reviews and removing staff: [`admin.md`](admin.md); two-step sign-in: [`two-factor-reset.md`](two-factor-reset.md) | that person signs in again |

**Schedule:** after every staff departure; the Meta, Shopify, Centrifugo and database secrets once a year; APP_KEY per
its runbook. Record each rotation (date, secret, who) in the operations notes, never the value.
