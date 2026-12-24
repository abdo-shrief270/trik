<?php

declare(strict_types=1);

namespace Modules\Confirmation\Application;

use App\Http\Middleware\EnsureFeatureEnabled;
use App\Support\Tenancy\TenantContext;
use Modules\Confirmation\Domain\RiskActionRule;
use Modules\Confirmation\Infrastructure\Models\ConfirmationSettings;
use Modules\Orders\Application\ManageOrder;
use Modules\Orders\Application\OrderSnapshot;
use Modules\Risk\Application\ScoreOrder;

/**
 * Risk actions (#190): the seller's thresholds on the refusal risk score (#115) turn into an action when the order's
 * confirmation starts, and again when the customer confirms (a score that rose meanwhile): ask for a deposit, send it
 * to the call queue, or hold it. Only inside the confirmation engine's scope (a COD order it handles, in a workspace
 * where `risk_actions` and `risk` are on); an action is never weakened. Each one is on the order's timeline
 * (`risk_action`: the score and the threshold it met).
 */
final class RiskActions
{
    public function __construct(private readonly ManageOrder $manage, private readonly TenantContext $tenant) {}

    /**
     * Applies the action the order's score calls for, if stronger than the one it has. With `$scoreNow`, an order not
     * scored yet (the score's job may not have run) is scored first; with `$again`, it is scored again (its address has
     * just changed, and the score's job hasn't run).
     *
     * @return 'deposit'|'call'|'hold'|null the action newly applied
     */
    public function apply(OrderSnapshot $order, bool $scoreNow, bool $again = false): ?string
    {
        $ws = $this->tenant->require();
        if (! $order->isCod() || ! EnsureFeatureEnabled::enabled('risk_actions', $ws) || ! EnsureFeatureEnabled::enabled('risk', $ws)) {
            return null;
        }
        $settings = ConfirmationSettings::current();
        [$deposit, $call, $hold] = [$settings->riskThreshold('deposit'), $settings->riskThreshold('call'), $settings->riskThreshold('hold')];
        if ($deposit === null && $call === null && $hold === null) {
            return null;
        }
        $score = $order->riskScore;
        if ($again || ($score === null && $scoreNow)) {
            $score = app(ScoreOrder::class)->handle($order->id)->score ?? $score;
        }
        $decision = RiskActionRule::decide($score, $deposit, $call, $hold);
        if ($decision === null || ! RiskActionRule::stronger($decision[0], $order->riskAction)) {
            return null;
        }
        [$action, $threshold] = $decision;
        $this->manage->setRiskAction($order->id, $action, (int) $score, $threshold);
        if ($action === 'hold') {
            $this->manage->hold($order->id, 'risk_hold');
        }

        return $action;
    }
}
