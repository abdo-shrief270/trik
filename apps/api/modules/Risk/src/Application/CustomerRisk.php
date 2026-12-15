<?php

declare(strict_types=1);

namespace Modules\Risk\Application;

use App\Support\Features\Features;
use App\Support\Tenancy\TenantContext;
use Modules\Orders\Application\CustomerValue;
use Modules\Risk\Domain\CustomerRiskRule;
use Modules\Risk\Infrastructure\Models\RiskSettings;

/**
 * Derived risk flags on a customer (#79), for the contact profile and the inbox:
 *  - `refusals`: the customer's refusal history (always: it is the seller's own data, no score needed);
 *  - `high_risk_order`: an open order scores at or above the seller's threshold (where the `risk` feature is on).
 * No query for `refusals`; one (the settings) per call for `high_risk_order`, only when some customer has a scored open order.
 */
final class CustomerRisk
{
    public function __construct(private readonly TenantContext $tenant) {}

    /** The score from which an open order flags its customer (`high_risk_order`); null where the risk feature is off. */
    public function threshold(): ?int
    {
        return Features::enabled('risk', $this->tenant->require()) ? RiskSettings::current()->threshold : null;
    }

    /**
     * @param  array<string, CustomerValue>  $values  contact id => value
     * @return array<string, list<array{code: string, source: string, reason: null, data: array<string, mixed>, at: null, by: null}>>
     */
    public function flags(array $values): array
    {
        $threshold = null;
        $out = [];
        foreach ($values as $contactId => $v) {
            $flags = [];
            $refusals = CustomerRiskRule::refusals(
                $v->refused,
                $v->finished(),
                (int) config('contacts.flags.refusals', 2),
                (float) config('contacts.flags.refusal_rate', 0.5),
                (int) config('contacts.flags.min_finished', 2),
            );
            if ($refusals !== null) {
                $flags[] = ['code' => 'refusals', 'source' => 'risk', 'reason' => null, 'data' => $refusals, 'at' => null, 'by' => null];
            }
            if ($v->riskiestOpenScore !== null && $v->riskiestOpenOrderId !== null) {
                $threshold ??= $this->threshold() ?? false;
                if ($threshold !== false && $v->riskiestOpenScore >= $threshold) {
                    $flags[] = ['code' => 'high_risk_order', 'source' => 'risk', 'reason' => null, 'data' => [
                        'order_id' => $v->riskiestOpenOrderId, 'score' => $v->riskiestOpenScore, 'threshold' => $threshold,
                    ], 'at' => null, 'by' => null];
                }
            }
            if ($flags !== []) {
                $out[$contactId] = $flags;
            }
        }

        return $out;
    }
}
