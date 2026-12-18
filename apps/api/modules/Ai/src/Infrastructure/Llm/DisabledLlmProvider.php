<?php

declare(strict_types=1);

namespace Modules\Ai\Infrastructure\Llm;

use Modules\Ai\Application\Contracts\LlmProvider;
use Modules\Ai\Application\Exceptions\AiUnavailable;
use Modules\Ai\Domain\Llm\ChatRequest;
use Modules\Ai\Domain\Llm\ChatResponse;
use Modules\Ai\Domain\Llm\Transcription;

/** No model configured (`AI_PROVIDER=none`, production's default): chat and transcription are unavailable; knowledge still indexes locally. */
final class DisabledLlmProvider implements LlmProvider
{
    use LocalEmbeddings;

    public function name(): string
    {
        return 'none';
    }

    public function chat(ChatRequest $request): ChatResponse
    {
        throw new AiUnavailable('not-configured');
    }

    public function transcribe(string $path, string $mimeType, ?string $languageHint = null): Transcription
    {
        throw new AiUnavailable('not-configured');
    }
}
