<?php

declare(strict_types=1);

namespace Modules\Ai\Application;

use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\Log;
use Modules\Ai\Application\Contracts\LlmProvider;
use Modules\Ai\Application\Exceptions\AiBudgetReached;
use Modules\Ai\Application\Exceptions\AiUnavailable;
use Modules\Ai\Domain\Llm\ChatRequest;
use Modules\Ai\Domain\Llm\ChatResponse;
use Modules\Ai\Domain\Llm\Embeddings;
use Modules\Ai\Domain\Llm\Transcription;
use Modules\Ai\Domain\Pricing;
use Modules\Ai\Infrastructure\Llm\FakeLlmProvider;
use Modules\Workspaces\Application\SandboxWorkspaces;

/**
 * The one way features reach a model, inside the active workspace: the call's worst case is held against the budget first
 * (hard stop, also under concurrency: AiMeter::reserve()), System Lab
 * workspaces always get the fake model (ADR 0014: a lab never calls an outside service), and every call is metered.
 * Logs carry the feature, tokens and cost, never the text.
 */
final class AiClient
{
    public function __construct(
        private readonly TenantContext $tenant,
        private readonly SandboxWorkspaces $sandbox,
        private readonly AiMeter $meter,
    ) {}

    /** Whether a real model answers on this server: the provider is chosen and its key is there. */
    public static function ready(): bool
    {
        return config('ai.provider') === 'anthropic' && (string) config('ai.anthropic.api_key') !== '';
    }

    public function provider(): LlmProvider
    {
        return $this->sandbox->is($this->tenant->require()) ? app(FakeLlmProvider::class) : app(LlmProvider::class);
    }

    /**
     * @return array{0: ChatResponse, 1: int} the answer and its cost (micros)
     *
     * @throws AiBudgetReached
     * @throws AiUnavailable
     */
    public function chat(string $feature, ChatRequest $request): array
    {
        $hold = $this->meter->reserve(self::worstCase($request));
        $started = microtime(true);
        try {
            $response = $this->provider()->chat($request);
        } catch (\Throwable $e) {
            $this->meter->release($hold);

            throw $e;
        }
        $cost = $this->meter->record($feature, $response->inputTokens, $response->outputTokens, holdId: $hold);
        Log::info('ai.call', ['feature' => $feature, 'model' => $response->model, 'input_tokens' => $response->inputTokens,
            'output_tokens' => $response->outputTokens, 'cost_micros' => $cost, 'ms' => (int) ((microtime(true) - $started) * 1000)]);

        return [$response, $cost];
    }

    /**
     * @return array{0: Transcription, 1: int}
     *
     * @throws AiBudgetReached
     * @throws AiUnavailable
     */
    public function transcribe(string $path, string $mimeType, ?string $languageHint = null): array
    {
        // a voice note's length isn't known before: hold ten minutes of audio (WhatsApp voice notes are far shorter)
        $hold = $this->meter->reserve(Pricing::audio(600, (int) config('ai.prices.audio_per_minute')));
        try {
            $t = $this->provider()->transcribe($path, $mimeType, $languageHint);
        } catch (\Throwable $e) {
            $this->meter->release($hold);

            throw $e;
        }
        $cost = $this->meter->record('transcribe', 0, 0, $t->seconds, $hold);
        Log::info('ai.call', ['feature' => 'transcribe', 'model' => $t->model, 'seconds' => $t->seconds, 'cost_micros' => $cost]);

        return [$t, $cost];
    }

    /**
     * The most a request can cost (micros): its text at two characters a token (Arabic is denser than English) plus the
     * whole output allowance. Held against the budget while the call runs.
     */
    public static function worstCase(ChatRequest $request): int
    {
        $chars = mb_strlen($request->system) + mb_strlen((string) json_encode(array_map(fn ($t) => [$t->name, $t->description, $t->schema], $request->tools)));
        foreach ($request->messages as $m) {
            $chars += mb_strlen((string) json_encode($m->blocks, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
        }

        return Pricing::tokens(intdiv($chars + 1, 2), $request->maxTokens, (int) config('ai.prices.input_per_million'), (int) config('ai.prices.output_per_million'));
    }

    /**
     * Embeddings (local today: free, not metered).
     *
     * @param  list<string>  $texts
     */
    public function embed(array $texts): Embeddings
    {
        return $this->provider()->embed($texts);
    }
}
