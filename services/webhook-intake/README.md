# services/webhook-intake

Takes Meta's deliveries at Trik's own address, checks the signature, appends them to Redpanda and answers 200 once they are on disk. No database.

Design and rules: [ADR 0017](../../docs/architecture/adr/0017-go-services-first-step.md). Being built: today it only answers its health checks.
