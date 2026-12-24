<?php

declare(strict_types=1);

namespace Modules\Confirmation\Application;

use App\Support\Tenancy\TenantContext;
use InvalidArgumentException;
use Modules\Confirmation\Infrastructure\Models\ConfirmationRun;
use Modules\Confirmation\Infrastructure\Models\ConfirmationSettings;
use Modules\Workspaces\Application\SandboxWorkspaces;

/**
 * System Lab (ADR 0014), sandbox workspaces only:
 *  - a lab workspace starts like a pilot seller's, with confirmation on over its lab number and the lab provider's
 *    approved Arabic template, so a lab store order runs the real confirmation engine;
 *  - journeys read a run's state, and can make its next action due now (the "no answer" journey would otherwise
 *    wait hours for reminders). The engine itself runs unchanged.
 */
final class LabSetup
{
    public const string TEMPLATE = 'order_confirmation_ar';

    public function __construct(
        private readonly TenantContext $tenant,
        private readonly SandboxWorkspaces $sandbox,
        private readonly ConfirmationEngine $engine,
    ) {}

    public function enable(string $numberId): void
    {
        $this->requireSandbox();
        $settings = ConfirmationSettings::current();
        $settings->fill(['enabled' => true, 'number_id' => $numberId, 'template_name' => self::TEMPLATE, 'template_language' => 'ar']);
        $settings->workspace_id = $this->tenant->require();
        $settings->save();
    }

    /** @return array{id: string, status: string, outcome: string|null, messages_sent: int, reminders_sent: int}|null */
    public function run(string $orderId): ?array
    {
        $run = ConfirmationRun::query()->where('order_id', $orderId)->latest('created_at')->first();

        return $run === null ? null : [
            'id' => $run->id,
            'status' => $run->status->value,
            'outcome' => $run->outcome,
            'messages_sent' => $run->messages_sent,
            'reminders_sent' => $run->reminders_sent,
        ];
    }

    /**
     * Makes the order's open run due now and advances it (a reminder, or the escalation), as `confirmation:tick` would
     * when the time comes. Returns the run's state after.
     *
     * @return array{id: string, status: string, outcome: string|null, messages_sent: int, reminders_sent: int}|null
     */
    public function fastForward(string $orderId): ?array
    {
        $this->requireSandbox();
        $run = ConfirmationRun::query()->where('order_id', $orderId)->latest('created_at')->first();
        if ($run === null) {
            return null;
        }
        if ($run->status->isOpen()) {
            $run->forceFill(['next_action_at' => now()->subSecond()])->save();
            $this->engine->advance($run->id, waitForSending: false);
        }

        return $this->run($orderId);
    }

    private function requireSandbox(): void
    {
        if (! $this->sandbox->is($this->tenant->require())) {
            throw new InvalidArgumentException('Only in a System Lab (sandbox) workspace.');
        }
    }
}
