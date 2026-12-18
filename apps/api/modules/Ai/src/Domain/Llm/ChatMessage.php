<?php

declare(strict_types=1);

namespace Modules\Ai\Domain\Llm;

/**
 * One turn of a model conversation, provider-neutral. `blocks` are:
 *  - ['type' => 'text', 'text' => string]
 *  - ['type' => 'tool_use', 'id' => string, 'name' => string, 'input' => array<string, mixed>] (assistant)
 *  - ['type' => 'tool_result', 'tool_use_id' => string, 'content' => string, 'is_error' => bool] (user)
 *  - ['type' => 'provider', 'block' => mixed] (assistant): a provider's own block, sent back to it unchanged
 */
final readonly class ChatMessage
{
    /** @param list<array<string, mixed>> $blocks */
    public function __construct(public string $role, public array $blocks) {}

    public static function user(string $text): self
    {
        return new self('user', [['type' => 'text', 'text' => $text]]);
    }

    public static function assistant(string $text): self
    {
        return new self('assistant', [['type' => 'text', 'text' => $text]]);
    }

    /** The plain text of the message (its text blocks joined). */
    public function text(): string
    {
        $parts = [];
        foreach ($this->blocks as $block) {
            if (($block['type'] ?? null) === 'text' && is_string($block['text'] ?? null)) {
                $parts[] = $block['text'];
            }
        }

        return implode("\n", $parts);
    }
}
