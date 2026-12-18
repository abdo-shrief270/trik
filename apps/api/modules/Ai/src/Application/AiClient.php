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
use Modules\Ai\Infrastructure\Llm\FakeLlmProvider;
use Modules\Workspaces\Application\SandboxWorkspaces;

/**
 * The one way features reach a model, inside the active workspace: the budget is checked first (hard stop), System Lab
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
        $this->meter->assertWithinBudget();
        $started = microtime(true);
        $response = $this->provider()->chat($request);
        $cost = $this->meter->record($feature, $response->inputTokens, $response->outputTokens);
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
        $this->meter->assertWithinBudget();
        $t = $this->provider()->transcribe($path, $mimeType, $languageHint);
        $cost = $this->meter->record('transcribe', 0, 0, $t->seconds);
        Log::info('ai.call', ['feature' => 'transcribe', 'model' => $t->model, 'seconds' => $t->seconds, 'cost_micros' => $cost]);

        return [$t, $cost];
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
