# services/dispatcher

Sends the campaign batches Laravel has planned, within each number's rate, at most once, and writes each outcome back.

Design and rules: [ADR 0017](../../docs/architecture/adr/0017-go-services-first-step.md). Being built: today it only answers its health checks.
