<?php

declare(strict_types=1);

namespace App\Support\Events;

/**
 * Something outside systems may want to hear about (developer webhooks #285, Zapier/Make/n8n hooks #208), published
 * through EventPublisher after the change commits, inside the workspace: `campaign.started`, `contact.created`,
 * `automation.run_failed`… Modules that already announce a change with their own event (orders, conversations,
 * messages) don't publish this too: the Developer module maps those. `data` is what the webhook carries under `data`:
 * ids and the resource as the public API presents it, never secrets.
 */
final readonly class IntegrationEvent
{
    /** @param array<string, mixed> $data */
    public function __construct(public string $workspaceId, public string $type, public array $data) {}
}
