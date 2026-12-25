# Dispatcher rate limited (WhatsApp throttling)

The provider (360dialog or Meta) throttles a number or the business account: sends slow down or fail with HTTP 429 or
Meta's codes 4, 80007, 130429 or 131056.

## What Trik does by itself

`SendRate` (WhatsApp module, #330) applies to broadcasts and single sends alike:

- each number sends at most its messages per second: 80 by default (`WHATSAPP_DEFAULT_MPS`), or 1,000 once Meta raised
  it to high throughput (read by the hourly `whatsapp:health`);
- on a throttle the **whole number pauses** for the provider's `Retry-After` (else 2, 5, 15, 30, 60 seconds by attempt),
  shared by every worker through the cache, and the message is retried then (`SendOutgoingMessage`), as often as it takes
  for up to two hours (a customer who got too many, 131056: eight tries); a permanent error fails the message at once;
- campaigns keep their daily limit per plan, and continue the next day.
- a number whose campaigns the Go dispatcher sends ([dispatcher.md](dispatcher.md)) keeps its clock and its pause in the table `whatsapp_number_pace`,
  shared by the dispatcher and the workers, at 95% of the rate above.

So a short throttle needs nothing from you: messages go out a little later.

## When to step in

- **Pair rate limit (131056):** one customer got too many messages from the number in a short time; Trik waits and
  retries. Repeated for many customers: an automation or campaign is looping. Find it from the workspace's sends (HQ →
  the workspace) and pause it (pause the campaign, turn the automation off, or suspend the workspace).
- **Account or number limit (80007, 130429) for more than an hour, or the messaging tier too low:** the seller is
  sending more than Meta allows. HQ → the number's health: quality rating, messaging tier, throughput. Low quality
  (many blocks or reports) lowers the tier: tell the seller (help desk) to stop marketing sends until it recovers.
- **Many numbers throttled at once:** a provider incident (360dialog or Meta status) or Trik itself looping. Check the
  queue (`queue-backlog.md`) and the failed jobs for one job type retrying in a loop; roll back if a release caused it.

## How you notice

HQ → Health → Queues (sends waiting), the numbers' health alerts (`whatsapp_number_alerts`, shown to the seller), failed
jobs of `SendOutgoingMessage` with provider error codes, and sellers reporting slow delivery.

## Confirm it's fixed

Sends from the number go out at their normal rate (the queue drains), no new throttle errors in the logs for 15
minutes, and the number's quality rating is not falling.
