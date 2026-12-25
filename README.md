# Trik

**The third tick.** WhatsApp-first order operations for sellers in Egypt and the Middle East.
Every chat becomes a confirmed, delivered and profitable order.

- Website: [trik.chat](https://trik.chat) · seller app: app.trik.chat · guides: [trik.chat/help](https://trik.chat/help)
- Live since 2026-11-28. What each version contains: [`CHANGELOG.md`](CHANGELOG.md) and [`docs/releases`](docs/releases)

---

## Repository map

| Path | What lives there | Stack |
|---|---|---|
| `apps/api` | Core platform: a modular monolith with one module per business area | Laravel 13, PHP 8.5, Octane (FrankenPHP) |
| `apps/web` | Seller web app: inbox, confirmations, orders, analytics, settings | Nuxt 4.7, Vue 3.5, TypeScript 5.9 |
| `apps/admin` | Trik HQ, the staff's app (trikhq.cloud) | Nuxt 4, on the seller app's design system |
| `apps/landing` | The website and the Help Center (trik.chat) | Static Nuxt 4 |
| `apps/mobile` | Owner and agent mobile apps: a folder skeleton so far | Flutter 3.50 |
| `services/status-worker` | The public status page | Cloudflare Worker |
| `services/webhook-intake`, `message-writer`, `dispatcher` | Hot paths ([ADR 0017](docs/architecture/adr/0017-go-services-first-step.md)): shipped with each release from v1.11.0, switched off. The API does this work until the load test has passed | Go |
| `packages/contracts` | API (OpenAPI) and event (JSON Schema) contracts shared by every app | YAML, JSON Schema |
| `packages/design-tokens` | Trik colours, type and spacing as tokens for web and mobile | JSON, CSS |
| `infra` | The production server (Ansible, compose, edge), local stacks; Kubernetes and Terraform for later | Ansible, Docker, Caddy |
| `docs` | Product spec, architecture, ADRs, legal, brand book, runbooks | Markdown, PDF |
| `design` | Logo files, screen designs and exports | SVG, PNG |
| `scripts` | Developer tooling: bootstrap, module generator | Bash, PowerShell |

## Platform at a glance

What runs today is one server (ADR 0011): the edge (Caddy: website, seller app, HQ), the API with its queue workers and
scheduler, PostgreSQL 19, Redis 8 and Centrifugo, behind Cloudflare. The picture below is where it goes when volume asks
for it (ADR 0010); Redpanda, ClickHouse, PgBouncer and the Go services are not in production.

```
Meta / Stores / Couriers ──► webhook-intake (Go) ──► Redpanda (event log)
                                                        │
                    ┌───────────────────────────────────┼───────────────────────────┐
                    ▼                                   ▼                           ▼
             message-writer (Go)                 apps/api (Laravel)          ClickHouse (analytics)
                    │                         modules · outbox · jobs
                    ▼                                   │
             PostgreSQL 19 ◄── PgBouncer ──────────────┘──► Redis (cache · queues · locks)
                                                        │
                    Centrifugo (real-time) ◄────────────┘──► dispatcher (Go) ──► Meta Cloud API
                                                        │
                                    apps/web (Nuxt) · apps/mobile (Flutter)
```

Full detail: [`docs/architecture`](docs/architecture). Decisions: [`docs/architecture/adr`](docs/architecture/adr).

## Getting started

New here? [`docs/getting-started/developers.md`](docs/getting-started/developers.md) takes you from a clean machine to a running Trik with demo data (`make demo`); [`docs/getting-started/tour.md`](docs/getting-started/tour.md) is a 15-minute product tour for demos.

### Prerequisites

| Tool | Version |
|---|---|
| Docker Desktop (with Compose v2) | latest |
| PHP + Composer | PHP 8.5, Composer 2 |
| Node.js + pnpm | Node 26 LTS, pnpm 12 |
| Go | 1.27 |
| Flutter | 3.50 (stable) |
| Make | GNU Make (Windows: use `scripts/bootstrap.ps1` or WSL) |

Check everything with `./scripts/bootstrap.sh` (macOS, Linux, WSL) or `scripts\bootstrap.ps1` (Windows PowerShell).

### Run the local stack

```bash
cp .env.example .env          # local-only passwords and ports
make up                       # PostgreSQL 19, PgBouncer, Redis x3, Redpanda, ClickHouse, Meilisearch, Centrifugo, Mailpit, MinIO
make ps                       # check every service is healthy
```

Local service URLs (default ports):

| Service | URL |
|---|---|
| Redpanda Console | http://localhost:8085 |
| Mailpit (test inbox) | http://localhost:8025 |
| MinIO console | http://localhost:9001 |
| Meilisearch | http://localhost:7700 |
| Centrifugo admin | http://localhost:8000 |
| ClickHouse HTTP | http://localhost:8123 |

### Run the apps

Each app folder has its own README with the exact commands. Only the mobile app still has to be created
(`make scaffold-mobile`).

## Working agreements

- **Branches:** trunk-based. Short-lived branches from `main`, named `feat/…`, `fix/…`, `chore/…`, `docs/…`.
- **Commits:** [Conventional Commits](https://www.conventionalcommits.org) (`feat(orders): add confirmation ladder`).
- **Pull requests:** one change per PR, CI green, one approval, squash merge.
- **Decisions:** anything hard to reverse gets an ADR in `docs/architecture/adr`.
- **Contracts first:** change `packages/contracts` before changing an API or event.
- **Secrets:** never in the repo. `.env` files are ignored; production secrets live in the secret manager.

See [CONTRIBUTING.md](CONTRIBUTING.md) and [SECURITY.md](SECURITY.md).

## Product phases

| Phase | Features | Goal |
|---|---|---|
| Launch | 105 | Enough to charge for: inbox, confirmation engine, risk score, store connectors |
| Growth | 107 | Hard to leave: deposits, courier scorecard, true profit, AI agent, flows |
| Scale | 30 | Bigger accounts and new markets: voice confirmation, partners, regional hosting |

The full list is in [`docs/product`](docs/product).

---

© 2026 Trik. All rights reserved. Proprietary and confidential.
