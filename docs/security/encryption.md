# Encryption review (#23)

What Trik encrypts, in transit and at rest, as of 2026-12-17 (after #362, the APP_KEY work, and this review's gaps
filled in WP13). Workspace isolation, the other half of #23, is row-level security on every tenant table plus the
shard split (CLAUDE.md "Tenancy"; `RowLevelSecurityTest`, `ShardHomesTest`, the two-shard CI job). Update this file when
a new secret or a new store of personal data appears.

## In transit

| Path | Protection |
|---|---|
| Browser / provider → Cloudflare | TLS (Cloudflare's certificate); HSTS from the app (`SecurityHeaders`) |
| Cloudflare → the server | TLS with a Cloudflare origin certificate (Full strict); the firewall only lets Cloudflare reach 443 |
| Edge (Caddy) → API, workers → PostgreSQL, Redis, Centrifugo | plain, on the private Docker network of one host (`DB_SSLMODE=disable`). **When the database moves to its own servers (Patroni, ADR 0015 step 4), switch to `sslmode=verify-full`** |
| The app → WhatsApp providers, stores, couriers, Resend, Cloudflare Turnstile, the error tracker | HTTPS; user-supplied URLs (store webhooks, custom stores) https-only and refused when they resolve to private addresses |
| Off-server backups → Cloudflare R2 | TLS (verification never turned off; CI checks) and the backups are encrypted before they leave (below) |

## At rest

### Encrypted by the app with APP_KEY (AES-256-CBC + HMAC, Laravel's `encrypted` casts)

The registry is `App\Support\Encryption\EncryptedColumns` (`EncryptedColumnsTest` fails if a model's encrypted cast
isn't listed); `trik:keys:reencrypt` rewrites them after a rotation ([`app-key-rotation.md`](../runbooks/app-key-rotation.md)).

| Table | Columns | What |
|---|---|---|
| `users` | `two_factor_secret`, `two_factor_recovery_codes` | two-step sign-in |
| `platform_lab_environments` | `secrets` | System Lab signing secrets |
| `whatsapp_numbers` | `credentials` | BSP / Meta tokens per number |
| `commerce_stores` | `access_token`, `webhook_secret` | store tokens (Shopify, EasyOrders, WooCommerce keys, Sheets refresh token) and webhook secrets |
| `commerce_webhook_endpoints` | `secret` | outbound webhook signing secrets |
| `compliance_requests` | `subject`, `export` | privacy requests and their exports |
| `billing_payment_methods` | `token` | gateway card tokens |

### Hashed (never stored readable)

Passwords (bcrypt), Sanctum tokens and password reset tokens (Laravel), custom store API keys (`commerce_api_keys.key_hash`),
deposit link tokens (`payments_deposits.link_token_hash`), WhatsApp onboarding state (`whatsapp_onboardings.state_hash`),
support access grants (`token_hash`), team invitations.

### Encrypted by the platform

| What | How |
|---|---|
| Database backups and WAL archive (both pgBackRest repositories) | AES-256 with `backup_cipher_pass` (vault; Ansible refuses fewer than 32 characters) ([`backups.md`](../runbooks/backups.md)) |
| Sessions (Redis, the queue instance) | **Filled here:** `SESSION_ENCRYPT=true` (the Ansible default from WP13: applies at the next Ansible run). Turning it on signs web users out once |
| Secrets in configuration | the Ansible vault (`ansible-vault`, encrypted in the repository's shape `vault.example.yml`); on the server only in the files Ansible writes (`/srv/trik/infra/production/app.env`, `.env`) |

### Kept masked out of logs and error reports (filled here, #31)

Logs mask emails, phone numbers and secret-looking keys on every line; the error tracker gets no request bodies,
headers, cookies, query strings or IPs, and masked exception messages ([`observability.md`](../runbooks/observability.md)).

## Not encrypted, and why (decisions to revisit)

| What | Holds | Why accepted today | When to change |
|---|---|---|---|
| PostgreSQL data files (the VPS disk) | everything, incl. messages and customer details | Hostinger VPS disks have no per-volume encryption option we control; RLS + roles + backups encrypted. Full-disk (LUKS) needs a reinstall and a key at boot | moving to AWS (ADR 0011): EBS encryption by default |
| Redis append-only files | queued jobs (phones, message text), cache | same disk; short-lived | with the disk |
| Uploaded files on the app's disk (deposit proofs, contact exports) | images, CSVs with phones | exports expire after 72 hours; proofs are needed for disputes | object storage with server-side encryption (S3/R2) when files move off the server |
| `channels_tracked_links.secret` | an HMAC key for one campaign's short links | forging a click needs database access already; rotates with each campaign | if it ever signs anything else |
| Message bodies (`whatsapp_messages.body`) | customer conversations | searched and shown constantly; column encryption would cost every inbox read and break search | per-workspace envelope encryption is a product decision (ADR needed) |

## Checks that keep this true

`EncryptedColumnsTest` (every encrypted cast registered and rewritable), the `UnreadableSecret` fail-closed rule
(CLAUDE.md), gitleaks over the whole history in CI, the Ansible render check in the infra workflow (sessions encrypted by
default), and `tests/Feature/Observability` (masking in logs and error reports).
