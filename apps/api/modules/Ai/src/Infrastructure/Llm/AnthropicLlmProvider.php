<?php

declare(strict_types=1);

namespace Modules\Ai\Infrastructure\Llm;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Modules\Ai\Application\Contracts\LlmProvider;
use Modules\Ai\Application\Exceptions\AiUnavailable;
use Modules\Ai\Domain\Llm\ChatMessage;
use Modules\Ai\Domain\Llm\ChatRequest;
use Modules\Ai\Domain\Llm\ChatResponse;
use Modules\Ai\Domain\Llm\ToolCall;
use Modules\Ai\Domain\Llm\ToolDefinition;
use Modules\Ai\Domain\Llm\Transcription;

/**
 * Claude through the Anthropic Messages API (`POST /v1/messages`, API version 2026-10-21) with client tools.
 * UNTESTED AGAINST THE LIVE API: covered by HTTP fakes only (AnthropicProviderTest).
 *
 *  - model `AI_ANTHROPIC_MODEL` (default claude-sonnet-5-5); `output_config.effort` from the request (low for chat and
 *    short edits); no sampling parameters (the API refuses them); adaptive thinking is the model's default.
 *  - tools are sent with `strict: true` (their schemas have `additionalProperties: false`); tool_choice stays `auto`
 *    (Sonnet 5.5 refuses forced tool use). Tool inputs are still validated by each tool.
 *  - a refusal (`stop_reason: refusal`) is re-run server side on a fallback model when `fallbacks` is on
 *    (`server-side-fallback-2026-07-01`, `fallbacks: "default"`); a refusal that stands is AiUnavailable `refused`.
 *  - errors never log the request or the answer (they hold customer text): only the status and the error type.
 *  - within one agent turn the model's earlier turns go back exactly as received (thinking blocks and their signatures
 *    included: stripping them can make the API refuse the request).
 *  - embeddings: local (Anthropic has no embeddings API). Transcription: unsupported (AiUnavailable `unsupported`).
 */
final class AnthropicLlmProvider implements LlmProvider
{
    use LocalEmbeddings;

    public function name(): string
    {
        return 'anthropic';
    }

    public function chat(ChatRequest $request): ChatResponse
    {
        $key = config('ai.anthropic.api_key');
        if (! is_string($key) || $key === '') {
            throw new AiUnavailable('not-configured');
        }
        $model = (string) config('ai.anthropic.model', 'claude-sonnet-5-5');
        $body = [
            'model' => $model,
            'max_tokens' => $request->maxTokens,
            'system' => $request->system,
            'messages' => array_map(self::message(...), $request->messages),
            'output_config' => ['effort' => $request->effort],
        ];
        if ($request->tools !== []) {
            $body['tools'] = array_map(fn (ToolDefinition $t): array => [
                'name' => $t->name, 'description' => $t->description, 'input_schema' => $t->schema, 'strict' => true,
            ], $request->tools);
        }
        $headers = ['x-api-key' => $key, 'anthropic-version' => (string) config('ai.anthropic.version', '2026-10-21')];
        if ((bool) config('ai.anthropic.fallbacks', true)) {
            $headers['anthropic-beta'] = 'server-side-fallback-2026-07-01';
            $body['fallbacks'] = 'default';
        }

        try {
            $response = Http::withHeaders($headers)->acceptJson()->asJson()
                ->timeout((int) config('ai.anthropic.timeout', 60))
                ->post(rtrim((string) config('ai.anthropic.base_url'), '/').'/v1/messages', $body);
        } catch (ConnectionException) {
            throw new AiUnavailable('provider-error');
        }

        if (! $response->successful()) {
            $type = $response->json('error.type');
            Log::warning('ai.provider_error', ['provider' => 'anthropic', 'status' => $response->status(), 'type' => is_string($type) ? $type : null]);
            throw new AiUnavailable($response->status() === 429 || $response->status() === 529 ? 'rate-limited' : 'provider-error');
        }

        $stop = (string) $response->json('stop_reason', '');
        if ($stop === 'refusal') {
            Log::info('ai.provider_refused', ['provider' => 'anthropic', 'category' => $response->json('stop_details.category')]);
            throw new AiUnavailable('refused');
        }

        $text = [];
        $calls = [];
        foreach ((array) $response->json('content', []) as $block) {
            if (! is_array($block)) {
                continue;
            }
            if (($block['type'] ?? null) === 'text' && is_string($block['text'] ?? null)) {
                $text[] = $block['text'];
            } elseif (($block['type'] ?? null) === 'tool_use' && is_string($block['id'] ?? null) && is_string($block['name'] ?? null)) {
                $calls[] = new ToolCall($block['id'], $block['name'], is_array($block['input'] ?? null) ? $block['input'] : []);
            }
            // thinking blocks: not read here, but sent back unchanged within the tool loop ($replay)
        }
        if ($stop === 'max_tokens') {
            $calls = []; // a tool call cut off mid-way is never run (callers treat the turn as unfinished)
        }
        $usage = (array) $response->json('usage', []);
        $input = (int) ($usage['input_tokens'] ?? 0) + (int) ($usage['cache_creation_input_tokens'] ?? 0) + (int) ($usage['cache_read_input_tokens'] ?? 0);

        // the turn exactly as sent (objects stay objects: an empty tool input must go back as {}), for the tool loop
        $raw = json_decode($response->body(), false);
        $replay = $calls !== [] && is_object($raw) && isset($raw->content) && is_array($raw->content) ? array_values($raw->content) : [];

        return new ChatResponse(trim(implode("\n", $text)), $calls, $stop, $input, (int) ($usage['output_tokens'] ?? 0), (string) $response->json('model', $model), $replay);
    }

    public function transcribe(string $path, string $mimeType, ?string $languageHint = null): Transcription
    {
        throw new AiUnavailable('unsupported', 'This model does not transcribe audio.');
    }

    /** @return array{role: string, content: list<mixed>} */
    private static function message(ChatMessage $m): array
    {
        $content = [];
        foreach ($m->blocks as $b) {
            $content[] = match ($b['type'] ?? null) {
                'provider' => $b['block'],
                'tool_use' => ['type' => 'tool_use', 'id' => $b['id'], 'name' => $b['name'], 'input' => (object) ($b['input'] ?? [])],
                'tool_result' => ['type' => 'tool_result', 'tool_use_id' => $b['tool_use_id'], 'content' => (string) $b['content'], 'is_error' => (bool) ($b['is_error'] ?? false)],
                default => ['type' => 'text', 'text' => (string) ($b['text'] ?? '')],
            };
        }

        return ['role' => $m->role, 'content' => $content];
    }
}
