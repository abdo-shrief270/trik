<?php

declare(strict_types=1);

namespace Modules\Ai\Infrastructure\Llm;

use Modules\Ai\Application\Contracts\LlmProvider;
use Modules\Ai\Application\Exceptions\AiUnavailable;
use Modules\Ai\Domain\LanguageRead;
use Modules\Ai\Domain\Llm\ChatRequest;
use Modules\Ai\Domain\Llm\ChatResponse;
use Modules\Ai\Domain\Llm\ToolCall;
use Modules\Ai\Domain\Llm\Transcription;

/**
 * A deterministic model with no network (tests, local work and System Lab workspaces).
 *
 *  - chat: the next scripted response (queue()), else an answer copied from the request: the last tool result, else
 *    the first knowledge piece (`<piece …>…</piece>`), else the `<text>…</text>` being edited, else "OK". So the agent's
 *    fake replies are always grounded, and assistant edits return the text they were given.
 *  - embed: the local hashing embedding.
 *  - transcribe: a file containing `TRANSCRIPT:` reads as what follows it; anything else as "voice note <hash>".
 *
 * Tokens are counted as characters / 4, so budgets and costs behave as with a real model.
 */
final class FakeLlmProvider implements LlmProvider
{
    use LocalEmbeddings;

    /** @var list<ChatResponse|AiUnavailable> */
    private array $script = [];

    /** @var list<ChatRequest> */
    public array $requests = [];

    public function name(): string
    {
        return 'fake';
    }

    /** Scripts the next answers (tests): a response, or an AiUnavailable to throw. */
    public function queue(ChatResponse|AiUnavailable ...$responses): self
    {
        array_push($this->script, ...$responses);

        return $this;
    }

    /**
     * A scripted tool call.
     *
     * @param  array<string, mixed>  $input
     */
    public static function toolUse(string $name, array $input, string $text = ''): ChatResponse
    {
        return new ChatResponse($text, [new ToolCall('toolu_'.substr(md5($name.json_encode($input)), 0, 12), $name, $input)], 'tool_use', 100, 20, 'fake');
    }

    public static function reply(string $text): ChatResponse
    {
        return new ChatResponse($text, [], 'end_turn', 100, (int) ceil(mb_strlen($text) / 4), 'fake');
    }

    public function chat(ChatRequest $request): ChatResponse
    {
        $this->requests = array_slice([...$this->requests, $request], -20);
        $input = (int) ceil((mb_strlen($request->system) + array_sum(array_map(fn ($m): int => mb_strlen((string) json_encode($m->blocks)), $request->messages))) / 4);
        if ($this->script !== []) {
            $next = array_shift($this->script);
            if ($next instanceof AiUnavailable) {
                throw $next;
            }

            return new ChatResponse($next->text, $next->toolCalls, $next->stopReason, max($input, $next->inputTokens), $next->outputTokens, 'fake');
        }

        $last = $request->messages === [] ? null : $request->messages[array_key_last($request->messages)];
        $text = null;
        foreach ($last === null ? [] : $last->blocks as $block) {
            if (($block['type'] ?? null) === 'tool_result' && is_string($block['content'] ?? null)) {
                $text = mb_substr($block['content'], 0, 300);
            }
        }
        $all = implode("\n", array_map(fn ($m): string => $m->text(), $request->messages));
        if ($text === null && preg_match('#<piece[^>]*>(.*?)</piece>#su', $all, $m) === 1) {
            $text = trim($m[1]);
        }
        if ($text === null && preg_match('#<text>(.*?)</text>#su', $all, $m) === 1) {
            $text = trim($m[1]);
        }
        $text ??= 'OK';

        return new ChatResponse($text, [], 'end_turn', $input, (int) ceil(mb_strlen($text) / 4), 'fake');
    }

    public function transcribe(string $path, string $mimeType, ?string $languageHint = null): Transcription
    {
        $bytes = (string) @file_get_contents($path);
        $at = strpos($bytes, 'TRANSCRIPT:');
        $text = $at !== false ? trim(substr($bytes, $at + 11)) : 'voice note '.substr(sha1($bytes), 0, 8);

        return new Transcription($text, $languageHint ?? LanguageRead::of($text)->language, max(1, intdiv(strlen($bytes), 4000)), 'fake');
    }
}
