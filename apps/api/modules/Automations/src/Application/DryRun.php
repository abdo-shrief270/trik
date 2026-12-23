<?php

declare(strict_types=1);

namespace Modules\Automations\Application;

use App\Support\Http\Problem;
use App\Support\Tenancy\TenantContext;
use Modules\Automations\Domain\Condition;
use Modules\Automations\Domain\Definition;
use Modules\Automations\Domain\StepType;
use Modules\MessageCosts\Application\LocalEstimate;

/**
 * Test mode (#251): runs a definition against one customer, as of now, and says what each step would do. Nothing is
 * sent, written or called: messages are planned (window, consent, quiet hours, budget, the template's approval and
 * variables, the estimated cost) and the other steps described. A wait is assumed over (what follows is evaluated as
 * of now, so a window open now may be closed by then).
 */
final class DryRun
{
    public function __construct(private readonly Messaging $messaging, private readonly TenantContext $tenant) {}

    /**
     * @param  array<string, mixed>  $raw  a definition
     * @param  array<string, mixed>  $context  order_id, cart_id, keyword
     * @return array{entered: bool, conditions: list<array{condition: array<string, mixed>, holds: bool}>, steps: list<array<string, mixed>>, cost_micros: int, cost_egp: array<string, mixed>}
     */
    public function run(array $raw, string $contactId, array $context): array
    {
        $errors = Definition::problems($raw);
        if ($errors !== []) {
            $prefixed = [];
            foreach ($errors as $path => $messages) {
                $prefixed['definition.'.$path] = $messages;
            }
            throw Problem::unprocessable('definition-invalid', 'Fix the automation before testing it.', ['errors' => $prefixed]);
        }
        $definition = Definition::of($raw);
        $facts = new RunFacts($contactId, $context);
        if (! AutomationPresenter::revealsNames()) {
            $facts->maskingNames(); // a marketer without contacts.contacts.view never reads names through a test run
        }
        if ($facts->contact() === null) {
            throw Problem::notFound('contact-not-found', 'No such customer in this workspace.');
        }

        $conditions = [];
        $entered = ! ($facts->contact()['blocked'] ?? false);
        $known = $facts->forConditions(Condition::fieldsOf($definition->conditions()));
        foreach ($definition->conditions() as $c) {
            $holds = Condition::holds($c, $known);
            $conditions[] = ['condition' => $c, 'holds' => $holds];
            $entered = $entered && $holds;
        }

        $steps = [];
        $cost = 0;
        $stepId = $entered ? $definition->firstStepId() : null;
        $seen = [];
        while ($stepId !== null && ! isset($seen[$stepId]) && count($steps) < Definition::MAX_STEPS) {
            $seen[$stepId] = true;
            $step = (array) $definition->step($stepId);
            [$entry, $next] = $this->describe($step, $definition, $facts);
            $cost += (int) ($entry['cost_micros'] ?? 0);
            $steps[] = ['step_id' => $stepId, 'type' => $step['type'], ...$entry];
            $stepId = $next;
        }

        return ['entered' => $entered, 'blocked' => (bool) ($facts->contact()['blocked'] ?? false), 'conditions' => $conditions, 'steps' => $steps,
            'cost_micros' => $cost, 'cost_egp' => LocalEstimate::egp($cost)];
    }

    /**
     * @param  array<string, mixed>  $step
     * @return array{0: array<string, mixed>, 1: string|null} what it would do, and the next step
     */
    private function describe(array $step, Definition $definition, RunFacts $facts): array
    {
        $id = (string) $step['id'];
        $type = StepType::from((string) $step['type']);
        $next = $definition->nextAfter($id);

        switch ($type) {
            case StepType::SendText:
            case StepType::SendTemplate:
                $plan = $type === StepType::SendText
                    ? $this->messaging->planText($step, $definition->purpose(), $facts)
                    : $this->messaging->planTemplate($step, $facts, $this->tenant->require());
                if ($plan instanceof StepOutcome) {
                    $entry = ['would' => $plan->status === 'deferred' ? 'wait' : $plan->status, 'code' => $plan->code, 'detail' => $plan->outcome]
                        + ($plan->deferUntil === null ? [] : ['until' => $plan->deferUntil->toIso8601String()]);

                    return [$entry, $plan->status === 'failed' ? null : $next];
                }

                return [['would' => 'send', 'detail' => $plan['outcome'], 'cost_micros' => $plan['cost']], $next];
            case StepType::Wait:
                return [['would' => 'wait', 'detail' => ['minutes' => $step['minutes']]], $next];
            case StepType::Branch:
                /** @var array{field: string, op: string, value?: mixed} $condition */
                $condition = $step['condition'];
                $holds = Condition::holds($condition, $facts->forConditions(Condition::fieldsOf([$condition])));
                $to = $holds ? ($step['then'] ?? null) : ($step['else'] ?? null);

                return [['would' => 'branch', 'detail' => ['result' => $holds, 'next' => $to]], is_string($to) ? $to : null];
            case StepType::Tag:
                return [['would' => ($step['action'] ?? 'add') === 'remove' ? 'untag' : 'tag', 'detail' => ['tag_id' => $step['tag_id']]], $next];
            case StepType::Assign:
                return [['would' => 'assign', 'detail' => array_filter(['user_id' => $step['user_id'] ?? null, 'team_id' => $step['team_id'] ?? null])], $next];
            case StepType::Handoff:
                return [['would' => 'handoff', 'detail' => array_filter(['user_id' => $step['user_id'] ?? null, 'team_id' => $step['team_id'] ?? null])], null];
            case StepType::SetField:
                return [['would' => 'set_field', 'detail' => ['key' => $step['key'], 'value' => is_string($step['value'] ?? null) ? $this->messaging->fill($step['value'], $facts) : null]], $next];
            case StepType::CreateNote:
                return [['would' => 'note', 'detail' => ['text' => $this->messaging->fill((string) $step['text'], $facts)]], $next];
            case StepType::Webhook:
                return [['would' => 'webhook', 'detail' => ['host' => parse_url((string) $step['url'], PHP_URL_HOST)]], $next];
            case StepType::Stop:
                return [['would' => 'stop', 'detail' => []], null];
        }
    }
}
