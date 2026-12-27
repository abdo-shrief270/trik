<?php

declare(strict_types=1);

use App\Support\Realtime\Realtime;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Ai\Application\Contracts\LlmProvider;
use Modules\Ai\Application\Exceptions\AiUnavailable;
use Modules\Ai\Domain\Llm\ChatRequest;
use Modules\Ai\Domain\Llm\ChatResponse;
use Modules\Ai\Domain\Llm\Embeddings;
use Modules\Ai\Domain\Llm\Transcription;
use Modules\Ai\Infrastructure\Llm\FakeLlmProvider;
use Modules\WhatsApp\Application\ConnectNumber;
use Modules\WhatsApp\Domain\Provider;
use Modules\WhatsApp\Infrastructure\Models\WhatsAppNumber;

/*
 * The worker dies while the agent thinks: the customer isn't left alone with an answer that never comes. The job comes back after a minute
 * (RecoveringRedisQueue, tested with killed processes in its own test), finds its unfinished answer, and hands the chat to a person.
 */
beforeEach(function (): void {
    app()->instance(Realtime::class, $this->realtime = new RecordingRealtime);
    $owner = ownerWithWorkspace('AI Store');
    $this->ws = $owner['workspace'];
    $this->number = inWs($this->ws, fn (): WhatsAppNumber => app(ConnectNumber::class)->handle(Provider::Fake, 'PNID-AI', ['api_key' => 'k']));
    inboxAs($owner['headers'])->putJson('/v1/ai/settings', ['agent_enabled' => true, 'handoff_message' => ['en' => 'A teammate will reply soon.']])->assertOk();
    inboxAs($owner['headers'])->withHeader('Idempotency-Key', (string) Str::uuid())->postJson('/v1/ai/knowledge', ['kind' => 'faq', 'question' => 'How much is shipping to Cairo?', 'answer' => 'Shipping to Cairo costs 50 EGP.'])->assertCreated();
    useRedisQueue();
    $this->answer = fn (): array => inWs($this->ws, fn (): array => (array) DB::table('ai_answers')->first());
    $this->sent = fn (): array => inWs($this->ws, fn (): array => DB::table('whatsapp_messages')->where('direction', 'out')->orderBy('id')->pluck(DB::raw("body->'text'->>'body' as text"))->all());
    // the model is asked, and the worker is gone
    $this->thinks = new class(app(FakeLlmProvider::class)) implements LlmProvider
    {
        public int $asked = 0;

        public ?Closure $then = null;

        public function __construct(private readonly FakeLlmProvider $fake) {}

        public function name(): string
        {
            return 'fake';
        }

        public function chat(ChatRequest $request): ChatResponse
        {
            $this->asked++;

            return $this->then === null ? $this->fake->chat($request) : ($this->then)($this->asked);
        }

        public function transcribe(string $path, string $mimeType, ?string $languageHint = null): Transcription
        {
            return $this->fake->transcribe($path, $mimeType, $languageHint);
        }

        public function embed(array $texts): Embeddings
        {
            return $this->fake->embed($texts);
        }
    };
    app()->instance(LlmProvider::class, $this->thinks);
    $this->writes = function (string $text): void {
        deliver($this->number, customerWrites(text: $text, id: 'wamid.'.Str::random(8), pnid: 'PNID-AI'));
    };
});

it('hands the chat to a person, with what the customer asked, and never thinks or answers twice', function (): void {
    $this->thinks->then = fn () => throw new RuntimeException('the worker is gone');
    ($this->writes)('How much is shipping to Cairo?');
    queueWork();
    expect(($this->answer)()['outcome'])->toBe('pending')->and($this->thinks->asked)->toBe(1);

    $this->travel(80)->seconds();
    queueWork();
    $this->travel(20)->seconds(); // the hand-off message leaves in its own line
    queueWork();
    expect(($this->answer)())->toMatchArray(['outcome' => 'handed_off', 'reason' => 'interrupted'])
        ->and($this->thinks->asked)->toBe(1)
        ->and(($this->sent)())->toBe(['A teammate will reply soon.'])
        ->and(inWs($this->ws, fn () => DB::table('ai_conversations')->value('state')))->toBe('handed_off')
        ->and((string) inWs($this->ws, fn () => DB::table('inbox_notes')->value('body')))->toContain('stopped in the middle')->toContain('How much is shipping to Cairo?')
        ->and(collect($this->realtime->sent)->pluck('data.type'))->toContain('ai.handoff');
});

it('says what the agent had already done', function (): void {
    $this->thinks->then = fn () => throw new RuntimeException('the worker is gone');
    ($this->writes)('How much is shipping to Cairo?');
    queueWork();
    inWs($this->ws, fn () => DB::table('ai_actions')->insert(array_map(fn (array $a): array => ['id' => (string) Str::uuid7(), 'workspace_id' => $this->ws, 'answer_id' => ($this->answer)()['id'], 'actor' => 'agent', ...$a], [
        ['action' => 'order_status', 'status' => 'ok', 'result' => '{}'], ['action' => 'create_order', 'status' => 'ok', 'result' => '{"order":{"number":"C-12"}}'], ['action' => 'cancel_order', 'status' => 'refused', 'result' => '{}'],
    ])));
    $this->travel(80)->seconds();
    queueWork();
    expect((string) inWs($this->ws, fn () => DB::table('inbox_notes')->value('body')))->toContain('Before that it did: create order (C-12).');
});

it('does so, too, when the job comes back only after its last time', function (): void {
    $this->thinks->then = fn () => throw new RuntimeException('the worker is gone');
    ($this->writes)('How much is shipping to Cairo?');
    queueWork();
    $this->travel(16)->minutes();
    queueWork();
    expect(($this->answer)())->toMatchArray(['outcome' => 'handed_off', 'reason' => 'interrupted'])->and($this->thinks->asked)->toBe(1);
});

it('leaves a chat alone that a person took meanwhile', function (): void {
    $this->thinks->then = fn () => throw new RuntimeException('the worker is gone');
    ($this->writes)('How much is shipping to Cairo?');
    queueWork();
    inWs($this->ws, fn () => DB::table('ai_conversations')->update(['state' => 'paused', 'reason' => 'person_replied']));
    $this->travel(80)->seconds();
    queueWork();
    expect(($this->answer)())->toMatchArray(['outcome' => 'skipped', 'reason' => 'person_took_over'])->and(($this->sent)())->toBe([]);
});

it('leaves the chat to a person who takes it while it is handed over, and is never handed over twice', function (string $why): void {
    $interrupted = $why === 'after a kill';
    $this->thinks->then = fn () => $interrupted ? throw new RuntimeException('the worker is gone') : throw new AiUnavailable('down');
    ($this->writes)('How much is shipping to Cairo?');
    $taken = false;
    DB::listen(function (QueryExecuted $q) use (&$taken, $interrupted): void { // the last thing read before the hand-off
        if (! $taken && str_contains($q->sql, $interrupted ? 'from "ai_actions"' : 'from "whatsapp_messages"') && $this->thinks->asked > 0) {
            $taken = true;
            DB::table('ai_conversations')->update(['state' => 'paused', 'reason' => 'person_replied']);
        }
    });
    queueWork();
    $this->travel(80)->seconds();
    queueWork();
    expect($taken)->toBeTrue()->and(($this->answer)())->toMatchArray(['outcome' => 'skipped', 'reason' => 'person_took_over'])->and(($this->sent)())->toBe([])
        ->and(inWs($this->ws, fn () => DB::table('ai_conversations')->value('state')))->toBe('paused');
})->with(['after a kill', 'when the model is down']);
