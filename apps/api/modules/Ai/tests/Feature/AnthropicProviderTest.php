<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Modules\Ai\Application\Exceptions\AiUnavailable;
use Modules\Ai\Domain\Llm\ChatMessage;
use Modules\Ai\Domain\Llm\ChatRequest;
use Modules\Ai\Domain\Llm\ToolDefinition;
use Modules\Ai\Infrastructure\Llm\AnthropicLlmProvider;

/** The Anthropic adapter against HTTP fakes only (it is untested against the live API). */
beforeEach(function (): void {
    config(['ai.anthropic.api_key' => 'test-key-not-real', 'ai.anthropic.base_url' => 'https://api.anthropic.test', 'ai.anthropic.model' => 'claude-sonnet-5-5']);
    $this->request = new ChatRequest('You are the store.', [
        ChatMessage::user('where is my order?'),
        new ChatMessage('assistant', [['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'order_status', 'input' => []]]),
        new ChatMessage('user', [['type' => 'tool_result', 'tool_use_id' => 'toolu_1', 'content' => '{"orders":[]}', 'is_error' => false]]),
    ], [new ToolDefinition('order_status', 'Looks up orders.', ['type' => 'object', 'properties' => ['order_number' => ['type' => ['string', 'null']]], 'required' => ['order_number'], 'additionalProperties' => false])], 500, 'medium');
});

it('sends the Messages API request: model, effort, strict tools, server-side fallbacks, no sampling parameters', function (): void {
    Http::fake(['api.anthropic.test/v1/messages' => Http::response([
        'id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-sonnet-5-5', 'stop_reason' => 'tool_use',
        'content' => [
            ['type' => 'thinking', 'thinking' => '', 'signature' => 'x'],
            ['type' => 'text', 'text' => 'Let me check.'],
            ['type' => 'tool_use', 'id' => 'toolu_2', 'name' => 'order_status', 'input' => ['order_number' => '1042']],
        ],
        'usage' => ['input_tokens' => 120, 'cache_read_input_tokens' => 30, 'output_tokens' => 40],
    ])]);

    $response = (new AnthropicLlmProvider)->chat($this->request);

    expect($response->text)->toBe('Let me check.')
        ->and($response->toolCalls[0]->name)->toBe('order_status')
        ->and($response->toolCalls[0]->input)->toBe(['order_number' => '1042'])
        ->and($response->inputTokens)->toBe(150)->and($response->outputTokens)->toBe(40)
        ->and($response->stopReason)->toBe('tool_use');

    Http::assertSent(function (Request $r): bool {
        $body = $r->data();

        return $r->url() === 'https://api.anthropic.test/v1/messages'
            && $r->hasHeader('x-api-key', 'test-key-not-real')
            && $r->hasHeader('anthropic-version', '2026-10-21')
            && $r->hasHeader('anthropic-beta', 'server-side-fallback-2026-07-01')
            && $body['model'] === 'claude-sonnet-5-5' && $body['max_tokens'] === 500 && $body['fallbacks'] === 'default'
            && $body['output_config'] === ['effort' => 'medium'] && $body['system'] === 'You are the store.'
            && $body['tools'][0]['strict'] === true && $body['tools'][0]['input_schema']['additionalProperties'] === false
            && ! isset($body['temperature']) && ! isset($body['top_p']) && ! isset($body['tool_choice'])
            && $body['messages'][1]['content'][0]['type'] === 'tool_use'
            && $body['messages'][2]['content'][0] === ['type' => 'tool_result', 'tool_use_id' => 'toolu_1', 'content' => '{"orders":[]}', 'is_error' => false];
    });
});

it('turns refusals, rate limits, errors and a missing key into AiUnavailable without logging the text', function (int $status, array $body, string $reason): void {
    Http::fake(['*' => Http::response($body, $status)]);

    expect(fn () => (new AnthropicLlmProvider)->chat($this->request))
        ->toThrow(fn (AiUnavailable $e) => expect($e->reason)->toBe($reason));
})->with([
    'refusal' => [200, ['stop_reason' => 'refusal', 'stop_details' => ['type' => 'refusal', 'category' => 'cyber'], 'content' => [], 'usage' => []], 'refused'],
    'rate limited' => [429, ['type' => 'error', 'error' => ['type' => 'rate_limit_error', 'message' => 'slow down']], 'rate-limited'],
    'overloaded' => [529, ['type' => 'error', 'error' => ['type' => 'overloaded_error', 'message' => 'busy']], 'rate-limited'],
    'bad request' => [400, ['type' => 'error', 'error' => ['type' => 'invalid_request_error', 'message' => 'x']], 'provider-error'],
]);

it('needs a key, leaves fallbacks off when asked, and has no transcription', function (): void {
    config(['ai.anthropic.api_key' => '']);
    expect(fn () => (new AnthropicLlmProvider)->chat($this->request))->toThrow(fn (AiUnavailable $e) => expect($e->reason)->toBe('not-configured'));

    config(['ai.anthropic.api_key' => 'k', 'ai.anthropic.fallbacks' => false]);
    Http::fake(['*' => Http::response(['stop_reason' => 'end_turn', 'model' => 'claude-sonnet-5-5', 'content' => [['type' => 'text', 'text' => 'Hi']], 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]])]);
    expect((new AnthropicLlmProvider)->chat($this->request)->text)->toBe('Hi');
    Http::assertSent(fn (Request $r): bool => ! $r->hasHeader('anthropic-beta') && ! isset($r->data()['fallbacks']));

    expect(fn () => (new AnthropicLlmProvider)->transcribe('/dev/null', 'audio/ogg'))->toThrow(fn (AiUnavailable $e) => expect($e->reason)->toBe('unsupported'))
        ->and((new AnthropicLlmProvider)->embed(['hello'])->vectors[0])->toHaveCount(256);
});

it('sends the model\'s own turn back unchanged in the tool loop (thinking and its signature, an empty input as {}), and never runs a cut-off tool call', function (): void {
    Http::fakeSequence('api.anthropic.test/*')
        ->push(['stop_reason' => 'tool_use', 'model' => 'claude-sonnet-5-5', 'usage' => ['input_tokens' => 10, 'output_tokens' => 5], 'content' => [
            ['type' => 'thinking', 'thinking' => '', 'signature' => 'sig-1'],
            ['type' => 'tool_use', 'id' => 'toolu_9', 'name' => 'order_status', 'input' => new stdClass],
        ]])
        ->push(['stop_reason' => 'max_tokens', 'model' => 'claude-sonnet-5-5', 'usage' => ['input_tokens' => 10, 'output_tokens' => 500], 'content' => [
            ['type' => 'tool_use', 'id' => 'toolu_10', 'name' => 'order_status', 'input' => ['order_number' => '10']],
        ]]);
    $provider = new AnthropicLlmProvider;
    $first = $provider->chat($this->request);
    $next = new ChatRequest('You are the store.', [ChatMessage::user('where is my order?'), $first->asMessage(),
        new ChatMessage('user', [['type' => 'tool_result', 'tool_use_id' => 'toolu_9', 'content' => '{}', 'is_error' => false]])], [], 500, 'medium');
    $cut = $provider->chat($next);

    expect($cut->stopReason)->toBe('max_tokens')->and($cut->wantsTools())->toBeFalse();
    $sent = Http::recorded()[1][0];
    expect(json_decode($sent->body(), true)['messages'][1]['content'][0])->toBe(['type' => 'thinking', 'thinking' => '', 'signature' => 'sig-1'])
        ->and($sent->body())->toContain('"name":"order_status","input":{}');
});
