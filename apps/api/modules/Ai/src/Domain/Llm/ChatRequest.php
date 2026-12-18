<?php

declare(strict_types=1);

namespace Modules\Ai\Domain\Llm;

/** What is asked of the model: the operator's instructions, the conversation so far, the tools it may call. */
final readonly class ChatRequest
{
    /**
     * @param  list<ChatMessage>  $messages
     * @param  list<ToolDefinition>  $tools
     */
    public function __construct(
        public string $system,
        public array $messages,
        public array $tools = [],
        public int $maxTokens = 1024,
        /** 'low' for chat and short edits, 'medium' for summaries and agent turns */
        public string $effort = 'low',
    ) {}
}
