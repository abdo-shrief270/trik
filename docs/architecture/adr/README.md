# Architecture decision records

| # | Decision | Status |
|---|---|---|
| [0001](0001-record-architecture-decisions.md) | Record architecture decisions | Accepted |
| [0002](0002-modular-monolith-with-go-hot-paths.md) | Modular monolith in Laravel, Go on the hot paths | Accepted |
| [0003](0003-meta-bills-sellers-directly.md) | Meta bills sellers directly | Accepted |
| [0004](0004-host-in-eu-region.md) | Host in an EU region | Accepted |
| [0005](0005-deposits-into-seller-gateway.md) | Deposits go into the seller's own gateway account | Accepted |
| [0006](0006-event-log-and-outbox.md) | Redpanda event log with a transactional outbox | Accepted |
| [0007](0007-metered-processed-orders.md) | Plans include a bundle of processed orders | Accepted |
| [0008](0008-shared-risk-network-opt-in.md) | Shared risk network: opt-in, outcomes only, after legal clearance | Accepted |
| [0009](0009-mvp-on-a-bsp.md) | Run the MVP on a WhatsApp BSP until Trik is a Tech Provider | Proposed |
| [0010](0010-scale-path-30k-messages-per-second.md) | Scale path to a 30,000 messages/second peak | Accepted |
| [0011](0011-hostinger-first-aws-later.md) | Host on Hostinger first, move to AWS when a trigger is met | Accepted |
| [0012](0012-organizations.md) | Organizations above workspaces | Accepted |
| [0013](0013-platform-administration.md) | Platform administration: viewing, control, support, impersonation, maintenance | Accepted |
| [0014](0014-system-lab-and-status-page.md) | System Lab (synthetic webhooks, end-to-end checks, load) and the public status page | Accepted |
| [0015](0015-read-replicas-and-sharding.md) | Zero-lag read replicas and sharding by workspace | Proposed |
| [0016](0016-shopify-app-store-billing.md) | Charge App Store shops through Shopify App Pricing | Proposed |
| [0017](0017-go-services-first-step.md) | The Go services at a peak of 15,000 events a second | Accepted; switched off, the peak is not proven yet |

New ADR: copy `template.md`, take the next number, open a pull request.
