<?php

declare(strict_types=1);

namespace Modules\Ai\Domain\Llm;

/** A tool the model asked to run. The input is untrusted: the tool validates it. */
final readonly class ToolCall
{
    /** @param array<string, mixed> $input */
    public function __construct(public string $id, public string $name, public array $input) {}
}
