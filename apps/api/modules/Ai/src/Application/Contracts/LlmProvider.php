<?php

declare(strict_types=1);

namespace Modules\Ai\Application\Contracts;

use Modules\Ai\Application\Exceptions\AiUnavailable;
use Modules\Ai\Domain\Llm\ChatRequest;
use Modules\Ai\Domain\Llm\ChatResponse;
use Modules\Ai\Domain\Llm\Embeddings;
use Modules\Ai\Domain\Llm\Transcription;

/**
 * A language model behind Trik's AI features. Adapters: Fake (deterministic, tests and the System Lab), Anthropic (the
 * Messages API with tool use) and Disabled. Never called directly by features: AiClient checks the budget, picks the
 * provider (Lab workspaces always get the fake one) and meters every call.
 */
interface LlmProvider
{
    public function name(): string;

    /** @throws AiUnavailable */
    public function chat(ChatRequest $request): ChatResponse;

    /**
     * @param  list<string>  $texts
     *
     * @throws AiUnavailable
     */
    public function embed(array $texts): Embeddings;

    /** @throws AiUnavailable */
    public function transcribe(string $path, string $mimeType, ?string $languageHint = null): Transcription;
}
