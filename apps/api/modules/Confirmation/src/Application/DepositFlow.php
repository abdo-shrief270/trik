<?php

declare(strict_types=1);

namespace Modules\Confirmation\Application;

use App\Http\Middleware\EnsureFeatureEnabled;
use App\Support\Tenancy\TenantContext;
use Modules\Confirmation\Infrastructure\Models\ConfirmationSettings;
use Modules\Orders\Application\OrderSnapshot;
use Modules\Payments\Application\DepositGateways;
use Modules\Payments\Application\Deposits;
use Modules\Payments\Domain\DepositAmount;

/**
 * When an order needs a deposit and how much (#191, #192), from the seller's settings: the risk action `deposit` asks
 * for one when the customer confirms (on WhatsApp or on a call); an agent can ask for one on any pending COD order.
 * The deposit itself (link, proof, expiry) is the Payments module's.
 */
final class DepositFlow
{
    public function __construct(private readonly Deposits $deposits, private readonly DepositGateways $gateways, private readonly TenantContext $tenant) {}

    public function enabled(): bool
    {
        return EnsureFeatureEnabled::enabled('deposits', $this->tenant->require());
    }

    /** The risk action asked for a deposit and none was asked yet. */
    public function needed(OrderSnapshot $order): bool
    {
        return $order->riskAction === 'deposit' && $order->depositStatus === null && $order->isCod() && $order->codAmount > 0
            && $this->enabled() && EnsureFeatureEnabled::enabled('risk_actions', $this->tenant->require());
    }

    /**
     * Asks for the deposit (link when the seller takes links and a gateway can make one, else a manual transfer).
     *
     * @param  'whatsapp'|'call'|'agent'  $channel
     * @param  array{method?: 'link'|'manual', mode?: 'fixed'|'percent', value?: int}  $override  an agent's choice
     * @return array{0: array<string, mixed>, 1: 'sent'|'skipped'}
     */
    public function request(OrderSnapshot $order, string $channel, ?string $actorId, array $override = []): array
    {
        $settings = ConfirmationSettings::current();
        $config = $settings->section('deposits');
        $method = $override['method'] ?? $this->method($config);
        /** @var 'fixed'|'percent' $mode */
        $mode = $override['mode'] ?? (string) $config['mode'];
        $amount = DepositAmount::of($mode, (int) ($override['value'] ?? $config['value']), $order->codAmount);
        $instructions = is_string($config['instructions']) ? $config['instructions'] : null;

        return $this->deposits->request($order, $amount, $method, $instructions, (int) $config['expiry_hours'], $actorId, $channel, $settings->customerLanguage());
    }

    /**
     * What the seller's settings would ask of an order that collects this much, for the order form (#112).
     *
     * @return array{amount: int, method: 'link'|'manual', instructions: bool} `instructions`: a transfer's details are set, or none are needed
     */
    public function suggest(int $codAmount): array
    {
        $config = ConfirmationSettings::current()->section('deposits');
        /** @var 'fixed'|'percent' $mode */
        $mode = (string) $config['mode'];
        $method = $this->method($config);

        return [
            'amount' => $codAmount > 0 ? DepositAmount::of($mode, (int) $config['value'], $codAmount) : 0,
            'method' => $method,
            'instructions' => $method === 'link' || trim((string) (is_string($config['instructions']) ? $config['instructions'] : '')) !== '',
        ];
    }

    /**
     * @param  array<string, mixed>  $config
     * @return 'link'|'manual'
     */
    private function method(array $config): string
    {
        return in_array('link', (array) $config['methods'], true) && $this->gateways->forLinks($this->tenant->require()) !== null ? 'link' : 'manual';
    }
}
