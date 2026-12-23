<?php

declare(strict_types=1);

namespace Modules\Automations\Application;

use App\Support\Http\Problem;
use Carbon\CarbonImmutable;
use Modules\Automations\Domain\Condition;
use Modules\Automations\Domain\Definition;
use Modules\Automations\Domain\StepType;
use Modules\Contacts\Application\ManageContact;
use Modules\Inbox\Application\ConversationActions;

/**
 * Runs one step of a run (#248) and says what happened (StepOutcome); RunEngine records it. Messages go through
 * Messaging; webhooks are prepared here and called by RunEngine outside the transaction.
 */
final class StepRunner
{
    public function __construct(
        private readonly Messaging $messaging,
        private readonly ConversationActions $conversations,
        private readonly ManageContact $contacts,
    ) {}

    /**
     * @param  array<string, mixed>  $step
     * @param  array{publisher_id: string|null, automation_name: string, trigger: string}  $meta
     */
    public function run(array $step, Definition $definition, RunFacts $facts, string $workspaceId, array $meta): StepOutcome
    {
        $type = StepType::from((string) $step['type']);

        return match ($type) {
            StepType::SendText => $this->messaging->text($step, $definition->purpose(), $facts, $workspaceId),
            StepType::SendTemplate => $this->messaging->template($step, $facts, $workspaceId),
            StepType::Wait => new StepOutcome('waiting', outcome: ['until' => ($until = CarbonImmutable::now()->addMinutes((int) $step['minutes']))->toIso8601String()], waitUntil: $until),
            StepType::Branch => $this->branch($step, $facts),
            StepType::Tag => $this->tag($step, $facts),
            StepType::Assign => $this->assign($step, $facts),
            StepType::Handoff => $this->handoff($step, $facts, $meta),
            StepType::SetField => $this->setField($step, $facts),
            StepType::CreateNote => $this->note((string) $step['text'], $facts, $meta),
            StepType::Webhook => new StepOutcome('external'),
            StepType::Stop => new StepOutcome('done', exit: 'stop'),
        };
    }

    /**
     * Looks up a template step's approval ahead of its transaction (Messaging keeps the answer for the step).
     *
     * @param  array<string, mixed>  $step
     */
    public function prefetch(array $step, RunFacts $facts): void
    {
        if (($step['type'] ?? null) === StepType::SendTemplate->value) {
            $this->messaging->prefetchTemplate($step, $facts);
        }
    }

    /** Drops any answer looked up ahead (a new step). */
    public function forget(): void
    {
        $this->messaging->forgetPrefetched();
    }

    /** @param array<string, mixed> $step */
    private function branch(array $step, RunFacts $facts): StepOutcome
    {
        /** @var array{field: string, op: string, value?: mixed} $condition */
        $condition = $step['condition'];
        $holds = Condition::holds($condition, $facts->forConditions(Condition::fieldsOf([$condition])));
        $next = $holds ? ($step['then'] ?? null) : ($step['else'] ?? null);

        return StepOutcome::done(['result' => $holds, 'next' => is_string($next) ? $next : null], is_string($next) ? $next : null);
    }

    /** @param array<string, mixed> $step */
    private function tag(array $step, RunFacts $facts): StepOutcome
    {
        $code = $this->conversations->tag($facts->contactId, (string) $step['tag_id'], ($step['action'] ?? 'add') !== 'remove');

        return in_array($code, ['done', 'unchanged'], true) ? StepOutcome::done(['changed' => $code === 'done']) : StepOutcome::skipped($code);
    }

    /** @param array<string, mixed> $step */
    private function assign(array $step, RunFacts $facts): StepOutcome
    {
        $code = $this->conversations->assign($facts->contactId, self::id($step['user_id'] ?? null), self::id($step['team_id'] ?? null));

        return in_array($code, ['done', 'unchanged'], true) ? StepOutcome::done(['changed' => $code === 'done']) : StepOutcome::skipped($code);
    }

    /**
     * To a person (#250): assigned to the person or team named (if any), a note with what the run knows, and the run
     * ends.
     *
     * @param  array<string, mixed>  $step
     * @param  array{publisher_id: string|null, automation_name: string, trigger: string}  $meta
     */
    private function handoff(array $step, RunFacts $facts, array $meta): StepOutcome
    {
        $user = self::id($step['user_id'] ?? null);
        $team = self::id($step['team_id'] ?? null);
        $assigned = $user === null && $team === null ? 'none' : $this->conversations->assign($facts->contactId, $user, $team);
        $lines = ['Handed over by the automation "'.$meta['automation_name'].'" (trigger: '.$meta['trigger'].').'];
        $vars = $facts->variables(['order.number', 'keyword', 'cart.url']);
        foreach (['order.number' => 'Order', 'keyword' => 'Asked about', 'cart.url' => 'Cart'] as $k => $label) {
            if ($vars[$k] !== null) {
                $lines[] = $label.': '.$vars[$k];
            }
        }
        if (is_string($step['note'] ?? null)) {
            $lines[] = $this->messaging->fill($step['note'], $facts);
        }
        $note = $meta['publisher_id'] === null ? null : $this->conversations->note($facts->contactId, $meta['publisher_id'], implode("\n", $lines));

        return new StepOutcome('done', in_array($assigned, ['done', 'unchanged', 'none'], true) ? null : $assigned, ['assigned' => $assigned, 'note_id' => $note], exit: 'handoff');
    }

    /** @param array<string, mixed> $step */
    private function setField(array $step, RunFacts $facts): StepOutcome
    {
        $value = is_string($step['value'] ?? null) ? trim($this->messaging->fill($step['value'], $facts)) : null;
        try {
            $this->contacts->update($facts->contactId, ['attributes' => [(string) $step['key'] => $value === '' ? null : $value]], null);
        } catch (Problem $e) {
            return StepOutcome::failed($e->status === 422 ? 'invalid-field' : $e->problemCode, ['key' => $step['key']]);
        }

        return StepOutcome::done(['key' => $step['key']]);
    }

    /** @param array{publisher_id: string|null, automation_name: string, trigger: string} $meta */
    private function note(string $text, RunFacts $facts, array $meta): StepOutcome
    {
        if ($meta['publisher_id'] === null) {
            return StepOutcome::skipped('no-author');
        }
        $id = $this->conversations->note($facts->contactId, $meta['publisher_id'], '['.$meta['automation_name'].'] '.$this->messaging->fill($text, $facts));

        return $id === null ? StepOutcome::skipped('no-conversation') : StepOutcome::done(['note_id' => $id]);
    }

    private static function id(mixed $value): ?string
    {
        return is_string($value) ? $value : null;
    }
}
