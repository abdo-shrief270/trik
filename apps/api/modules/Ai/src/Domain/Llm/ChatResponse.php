<?php

declare(strict_types=1);

namespace Modules\Ai\Domain\Llm;

/** What the model answered: text, the tools it wants to run, why it stopped, and what it cost in tokens. */
final readonly class ChatResponse
{
    /** @param list<ToolCall> $toolCalls */
    public function __construct(
        public string $text,
        public array $toolCalls,
        /** end_turn, tool_use, max_tokens, refusal, or another reason the provider gives */
        public string $stopReason,
        public int $inputTokens,
        public int $outputTokens,
        public string $model,
        /**
         * The provider's own content blocks of this turn, as it sent them (thinking blocks with their signatures, text,
         * tool calls), to send back unchanged with the tool results: some models refuse a tool loop whose earlier turn
         * lost its thinking. Empty for providers that don't need it.
         *
         * @var list<mixed>
         */
        public array $replay = [],
    ) {}

    public function wantsTools(): bool
    {
        return $this->toolCalls !== [];
    }

    /** The assistant turn to send back with the tool results. */
    public function asMessage(): ChatMessage
    {
        if ($this->replay !== []) {
            return new ChatMessage('assistant', array_map(fn (mixed $b): array => ['type' => 'provider', 'block' => $b], $this->replay));
        }
        $blocks = [];
        if (trim($this->text) !== '') {
            $blocks[] = ['type' => 'text', 'text' => $this->text];
        }
        foreach ($this->toolCalls as $call) {
            $blocks[] = ['type' => 'tool_use', 'id' => $call->id, 'name' => $call->name, 'input' => $call->input];
        }

        return new ChatMessage('assistant', $blocks);
    }
}
