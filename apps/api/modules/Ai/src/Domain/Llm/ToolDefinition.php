<?php

declare(strict_types=1);

namespace Modules\Ai\Domain\Llm;

/** A tool the model may call: a name, what it does, and a JSON Schema for its input (additionalProperties false). */
final readonly class ToolDefinition
{
    /** @param array<string, mixed> $schema */
    public function __construct(public string $name, public string $description, public array $schema) {}
}
