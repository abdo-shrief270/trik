# services/message-writer

Reads deliveries from Redpanda, finds each one's workspace and number, and stores them in `whatsapp_webhook_events` in batches. Laravel applies them.

Design and rules: [ADR 0017](../../docs/architecture/adr/0017-go-services-first-step.md). Being built: today it only answers its health checks.
