<?php

declare(strict_types=1);

namespace Modules\Ai\Domain\Llm;

/** A voice note as text. */
final readonly class Transcription
{
    public function __construct(public string $text, public ?string $language, public int $seconds, public string $model) {}
}
