<?php

declare(strict_types=1);

use App\Support\Http\HostResolver;
use App\Support\Http\StaticHostResolver;
use App\Support\Privacy\DataSubject;
use App\Support\Sharding\Catalog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Modules\Ai\Application\AiAudit;
use Modules\Ai\Application\AiPersonalData;
use Modules\Ai\Application\Contracts\LlmProvider;
use Modules\Ai\Application\Knowledge;
use Modules\Ai\Application\KnowledgeIndexer;
use Modules\Ai\Domain\Llm\ChatRequest;
use Modules\Ai\Domain\Llm\ChatResponse;
use Modules\Ai\Domain\Llm\Embeddings;
use Modules\Ai\Domain\Llm\Transcription;
use Modules\Ai\Infrastructure\Llm\FakeLlmProvider;
use Modules\Compliance\Application\Retention;
use Modules\Workspaces\Domain\WorkspaceRole;

function addKnowledge(array $headers, array $body): TestResponse
{
    return inboxAs($headers)->withHeader('Idempotency-Key', 'k-'.Str::random(8))->postJson('/v1/ai/knowledge', $body);
}

beforeEach(function (): void {
    $this->owner = ownerWithWorkspace('Knowledge Store');
    $this->ws = $this->owner['workspace'];
    $this->headers = $this->owner['headers'];
});

it('learns a page of the seller\'s site through SafeUrl, and finds it for a question', function (): void {
    app()->instance(HostResolver::class, new StaticHostResolver(['*' => ['93.184.216.34']]));
    Http::fake(['shop.example.com/*' => Http::response('<html><head><title>x</title><script>alert(1)</script></head><body><nav>Menu</nav>'
        .'<h1>Returns policy</h1><p>You can return any item within 14 days of delivery.</p><p>Refunds go back to your wallet.</p></body></html>', 200, ['Content-Type' => 'text/html; charset=utf-8'])]);

    $source = addKnowledge($this->headers, ['kind' => 'url', 'url' => 'https://shop.example.com/pages/returns'])->assertCreated()->json('data');
    $ready = inboxAs($this->headers)->getJson('/v1/ai/knowledge')->assertOk()->json('data.0');
    expect($ready['status'])->toBe('ready')->and($ready['chunk_count'])->toBe(1)->and($ready['title'])->toBe('shop.example.com/pages/returns');

    $pieces = inboxAs($this->headers)->postJson('/v1/ai/knowledge/search', ['query' => 'can I return an item?'])->assertOk()->json('data');
    expect($pieces[0]['source_id'])->toBe($source['id'])
        ->and($pieces[0]['content'])->toContain('within 14 days')->not->toContain('alert(1)');

    // the same page again only refreshes; a changed page is indexed again
    inboxAs($this->headers)->postJson("/v1/ai/knowledge/{$source['id']}/refresh")->assertStatus(202);
    expect(inWs($this->ws, fn () => DB::table('ai_knowledge_chunks')->count()))->toBe(1);
});

it('refuses private addresses and keeps failures as codes', function (): void {
    app()->instance(HostResolver::class, new StaticHostResolver(['*' => ['10.0.0.7']]));
    addKnowledge($this->headers, ['kind' => 'url', 'url' => 'https://intranet.example.com/'])->assertUnprocessable();
    addKnowledge($this->headers, ['kind' => 'url', 'url' => 'http://shop.example.com/'])->assertUnprocessable();

    // resolved public at the check, private when fetched (rebinding): the fetch is refused
    app()->instance(HostResolver::class, new StaticHostResolver(['*' => ['93.184.216.34']]));
    Http::fake(['*' => Http::response('nope', 500)]);
    $source = addKnowledge($this->headers, ['kind' => 'url', 'url' => 'https://down.example.com/faq'])->assertCreated()->json('data.id');
    expect(inWs($this->ws, fn () => DB::table('ai_knowledge_sources')->where('id', $source)->value('error')))->toBe('fetch-failed');

    app()->instance(HostResolver::class, new StaticHostResolver(['*' => ['127.0.0.1']]));
    inWs($this->ws, fn () => app(KnowledgeIndexer::class)->index($source));
    expect(inWs($this->ws, fn () => DB::table('ai_knowledge_sources')->where('id', $source)->value('error')))->toBe('unsafe-url');

    addKnowledge($this->headers, ['kind' => 'document', 'media_id' => (string) Str::uuid()])->assertUnprocessable();
    addKnowledge($this->headers, ['kind' => 'faq', 'question' => 'q'])->assertUnprocessable();
    addKnowledge($this->headers, ['kind' => 'answer', 'question' => 'q', 'answer' => 'a'])->assertUnprocessable();
});

it('caps the knowledge per workspace', function (): void {
    config(['ai.knowledge.max_sources' => 1]);
    addKnowledge($this->headers, ['kind' => 'faq', 'question' => 'Do you ship to Alex?', 'answer' => 'Yes.'])->assertCreated();
    addKnowledge($this->headers, ['kind' => 'faq', 'question' => 'Do you ship to Aswan?', 'answer' => 'Yes.'])->assertStatus(409)->assertJsonPath('code', 'knowledge-full');
});

it('lets owners and admins manage the agent, supervisors view and review, agents neither', function (): void {
    $supervisor = teammate($this->ws, WorkspaceRole::Supervisor);
    $agent = teammate($this->ws, WorkspaceRole::Agent);
    $admin = teammate($this->ws, WorkspaceRole::Admin);

    inboxAs($supervisor['headers'])->getJson('/v1/ai/settings')->assertOk();
    inboxAs($supervisor['headers'])->getJson('/v1/ai/results')->assertOk();
    inboxAs($supervisor['headers'])->putJson('/v1/ai/settings', ['agent_enabled' => true])->assertForbidden();
    addKnowledge($supervisor['headers'], ['kind' => 'faq', 'question' => 'q?', 'answer' => 'a'])->assertForbidden();
    inboxAs($agent['headers'])->getJson('/v1/ai/answers')->assertForbidden();
    inboxAs($agent['headers'])->putJson('/v1/ai/settings', ['monthly_budget_micros' => 999999999])->assertForbidden();

    inboxAs($admin['headers'])->putJson('/v1/ai/settings', [
        'agent_enabled' => true, 'tone' => 'formal', 'allowed_actions' => ['order_status', 'confirm_order'], 'escalation_topics' => [' refund '],
        'monthly_budget_micros' => 5_000_000, 'dialect' => 'gulf',
    ])->assertOk()->assertJsonPath('data.tone', 'formal')->assertJsonPath('data.escalation_topics', ['refund']);
    expect(inWs($this->ws, fn () => Catalog::table('workspaces_audit_events')->where('action', 'ai.settings_updated')->value('actor_id')))->toBe($admin['user']->id);

    inboxAs($admin['headers'])->putJson('/v1/ai/settings', ['allowed_actions' => ['delete_everything']])->assertUnprocessable();
    inboxAs($admin['headers'])->putJson('/v1/ai/settings', ['handoff_team_id' => (string) Str::uuid()])->assertUnprocessable();
    inboxAs($admin['headers'])->putJson('/v1/ai/settings', ['tone' => 'rude'])->assertUnprocessable();

    inboxAs($supervisor['headers'])->getJson('/v1/ai/usage')->assertOk()
        ->assertJsonPath('data.budget_micros', 5_000_000)->assertJsonPath('data.spent_micros', 0)->assertJsonPath('data.budget_reached', false);
});

it('reviews answers: corrections join the knowledge and show in the results', function (): void {
    $answer = inWs($this->ws, function (): string {
        $id = (string) Str::uuid7();
        DB::table('ai_answers')->insert(['id' => $id, 'workspace_id' => $this->ws, 'conversation_id' => (string) Str::uuid(), 'contact_phone' => '201012345678',
            'inbound_message_id' => (string) Str::uuid(), 'customer_text' => 'Do you have the dress in red?', 'reply' => 'Yes, in all colours.', 'outcome' => 'replied', 'created_at' => now()]);

        return $id;
    });
    $supervisor = teammate($this->ws, WorkspaceRole::Supervisor);

    inboxAs($supervisor['headers'])->postJson("/v1/ai/answers/{$answer}/review", ['status' => 'corrected'])->assertUnprocessable();
    inboxAs($supervisor['headers'])->postJson("/v1/ai/answers/{$answer}/review", [
        'status' => 'corrected', 'rating' => -1, 'corrected_text' => 'The dress comes in red and black only.', 'add_to_knowledge' => true,
    ])->assertOk()->assertJsonPath('data.review_status', 'corrected')->assertJsonPath('data.rating', -1);

    $learned = inboxAs($supervisor['headers'])->getJson('/v1/ai/knowledge?kind=answer')->assertOk()->json('data.0');
    expect($learned['answer'])->toBe('The dress comes in red and black only.')->and($learned['status'])->toBe('ready');
    $hit = inboxAs($supervisor['headers'])->postJson('/v1/ai/knowledge/search', ['query' => 'is the dress available in red'])->json('data.0');
    expect($hit['content'])->toContain('red and black only');

    inboxAs($supervisor['headers'])->getJson('/v1/ai/answers?review_status=corrected')->assertOk()->assertJsonCount(1, 'data');
    inboxAs($supervisor['headers'])->getJson('/v1/ai/answers?cursor=bad')->assertStatus(400);
    inboxAs($supervisor['headers'])->getJson('/v1/ai/results?from=2026-01-01&to=2027-06-01')->assertUnprocessable();
    inboxAs($supervisor['headers'])->getJson('/v1/ai/results')->assertOk()->assertJsonPath('data.reviews.corrected', 1)->assertJsonPath('data.reviews.rated_down', 1);
    expect(inWs($this->ws, fn () => Catalog::table('workspaces_audit_events')->where('action', 'ai.answer_reviewed')->count()))->toBe(1);

    // a reviewer can't remove knowledge (only owners and admins)
    inboxAs($supervisor['headers'])->deleteJson("/v1/ai/knowledge/{$learned['id']}")->assertForbidden();
    inboxAs($this->headers)->deleteJson("/v1/ai/knowledge/{$learned['id']}")->assertNoContent();
    expect(inWs($this->ws, fn () => DB::table('ai_knowledge_chunks')->count()))->toBe(0);
});

it('exports and forgets what a customer told the agent (privacy requests)', function (): void {
    inWs($this->ws, function (): void {
        DB::table('ai_answers')->insert(['id' => (string) Str::uuid7(), 'workspace_id' => $this->ws, 'conversation_id' => (string) Str::uuid(), 'contact_phone' => '201012345678',
            'inbound_message_id' => (string) Str::uuid(), 'customer_text' => 'my address is 5 Nile St', 'reply' => 'Thanks', 'outcome' => 'replied', 'created_at' => now()]);
        DB::table('ai_conversations')->insert(['conversation_id' => (string) Str::uuid(), 'workspace_id' => $this->ws, 'contact_id' => (string) Str::uuid(),
            'contact_phone' => '201012345678', 'state' => 'handed_off', 'summary' => 'Wants delivery to 5 Nile St', 'changed_at' => now()]);
    });
    $subject = new DataSubject(phones: ['201012345678']);
    $export = inWs($this->ws, fn () => app(AiPersonalData::class)->export($subject));
    expect($export['answers'][0]['customer_text'])->toBe('my address is 5 Nile St')->and($export['summaries'])->toBe(['Wants delivery to 5 Nile St']);

    expect(inWs($this->ws, fn () => app(AiPersonalData::class)->redact($subject)))->toBe(2)
        ->and(inWs($this->ws, fn () => DB::table('ai_answers')->value('customer_text')))->toBeNull()
        ->and(inWs($this->ws, fn () => DB::table('ai_conversations')->value('summary')))->toBeNull();
});

it('forgets the answers learned from a customer\'s words and the agent\'s tool inputs for them', function (): void {
    [$answer, $conversation] = [(string) Str::uuid7(), (string) Str::uuid()];
    inWs($this->ws, function () use ($answer, $conversation): void {
        DB::table('ai_answers')->insert(['id' => $answer, 'workspace_id' => $this->ws, 'conversation_id' => $conversation, 'contact_phone' => '201012345678',
            'inbound_message_id' => (string) Str::uuid(), 'customer_text' => 'Can you deliver to 5 Nile St?', 'reply' => 'Yes', 'outcome' => 'replied', 'created_at' => now()]);
        DB::table('ai_conversations')->insert(['conversation_id' => $conversation, 'workspace_id' => $this->ws, 'contact_id' => (string) Str::uuid(),
            'contact_phone' => '201012345678', 'state' => 'handed_off', 'summary' => 'Wants 5 Nile St', 'changed_at' => now()]);
        app(Knowledge::class)->addApprovedAnswer('Can you deliver to 5 Nile St?', 'Yes, we deliver there.', $answer, null);
        app(AiAudit::class)->record('agent', 'handoff', 'ok', null, ['summary' => 'Customer at 5 Nile St wants a refund'], [], $answer, $conversation);
    });
    $subject = new DataSubject(phones: ['201012345678']);
    expect(inWs($this->ws, fn () => app(AiPersonalData::class)->export($subject))['learned_answers'][0]['question'])->toBe('Can you deliver to 5 Nile St?');

    inWs($this->ws, fn () => app(AiPersonalData::class)->redact($subject));
    expect(inWs($this->ws, fn () => DB::table('ai_knowledge_sources')->where('kind', 'answer')->count()))->toBe(0)
        ->and(inWs($this->ws, fn () => DB::table('ai_actions')->where('action', 'handoff')->value('input')))->not->toContain('Nile');
});

it('purges the agent\'s copies of old conversations with the workspace\'s retention', function (): void {
    inboxAs($this->headers)->putJson('/v1/compliance/retention', ['conversations_days' => 30, 'logs_days' => 7])->assertOk();
    inWs($this->ws, function (): void {
        foreach ([40, 1] as $days) {
            $at = now()->subDays($days);
            DB::table('ai_answers')->insert(['id' => (string) Str::uuid7(), 'workspace_id' => $this->ws, 'conversation_id' => (string) Str::uuid(), 'contact_phone' => '201012345678',
                'inbound_message_id' => (string) Str::uuid(), 'customer_text' => "said {$days}", 'reply' => 'ok', 'outcome' => 'replied', 'cost_micros' => 10, 'created_at' => $at]);
            DB::table('ai_conversations')->insert(['conversation_id' => (string) Str::uuid(), 'workspace_id' => $this->ws, 'contact_id' => (string) Str::uuid(),
                'contact_phone' => '201012345678', 'state' => 'handed_off', 'summary' => "summary {$days}", 'changed_at' => $at]);
            DB::table('ai_transcripts')->insert(['message_id' => (string) Str::uuid(), 'workspace_id' => $this->ws, 'media_id' => (string) Str::uuid(),
                'contact_phone' => '201012345678', 'status' => 'done', 'text' => "voice {$days}", 'created_at' => $at]);
            DB::table('ai_actions')->insert(['id' => (string) Str::uuid7(), 'workspace_id' => $this->ws, 'actor' => 'agent', 'action' => 'order_status', 'status' => 'ok', 'created_at' => $at]);
        }
    });

    $result = inWs($this->ws, fn () => app(Retention::class)->purge());
    expect([$result['ai_answers'], $result['ai_summaries'], $result['ai_transcripts'], $result['ai_actions']])->toBe([1, 1, 1, 1]);
    inWs($this->ws, function (): void {
        expect(DB::table('ai_answers')->whereNotNull('customer_text')->pluck('customer_text')->all())->toBe(['said 1'])
            ->and(DB::table('ai_answers')->count())->toBe(2) // the rows stay for the results page
            ->and(DB::table('ai_conversations')->whereNotNull('summary')->pluck('summary')->all())->toBe(['summary 1'])
            ->and(DB::table('ai_transcripts')->pluck('text')->all())->toBe(['voice 1'])
            ->and(DB::table('ai_actions')->count())->toBe(1);
    });
    expect(array_sum(inWs($this->ws, fn () => app(Retention::class)->purge())))->toBe(0);
});

it('counts the source cap under the workspace\'s knowledge lock (#585 follow-up)', function (): void {
    $queries = [];
    DB::listen(function ($q) use (&$queries): void {
        $queries[] = $q->sql;
    });
    addKnowledge($this->headers, ['kind' => 'faq', 'question' => 'Do you ship to Alex?', 'answer' => 'Yes.'])->assertCreated();

    $lock = collect($queries)->search(fn (string $sql): bool => str_contains($sql, 'pg_advisory_xact_lock'));
    expect($lock)->not->toBeFalse();
    $countAfterLock = collect($queries)->slice($lock + 1)->contains(fn (string $sql): bool => str_contains($sql, 'count(*)') && str_contains($sql, 'ai_knowledge_sources'));
    expect($countAfterLock)->toBeTrue();
});

it('never passes the chunk cap when another source is indexed while this one is embedded (#585 follow-up)', function (): void {
    config(['ai.knowledge.max_chunks' => 2]);
    $first = addKnowledge($this->headers, ['kind' => 'faq', 'question' => 'Do you ship to Alex?', 'answer' => 'Yes.'])->assertCreated()->json('data.id');

    // while the next source is embedded, another worker finishes indexing a chunk (simulated: one more row of the first)
    $racer = new class(app(FakeLlmProvider::class)) implements LlmProvider
    {
        public bool $raced = false;

        public function __construct(private readonly FakeLlmProvider $fake) {}

        public function name(): string
        {
            return 'fake';
        }

        public function chat(ChatRequest $request): ChatResponse
        {
            return $this->fake->chat($request);
        }

        public function embed(array $texts): Embeddings
        {
            if (! $this->raced) {
                $this->raced = true;
                $row = (array) DB::table('ai_knowledge_chunks')->first();
                DB::table('ai_knowledge_chunks')->insert([...$row, 'id' => (string) Str::uuid7(), 'position' => 1]);
            }

            return $this->fake->embed($texts);
        }

        public function transcribe(string $path, string $mimeType, ?string $languageHint = null): Transcription
        {
            return $this->fake->transcribe($path, $mimeType, $languageHint);
        }
    };
    app()->instance(LlmProvider::class, $racer);

    $second = addKnowledge($this->headers, ['kind' => 'faq', 'question' => 'Do you ship to Aswan?', 'answer' => 'Yes.'])->assertCreated()->json('data.id');
    expect($racer->raced)->toBeTrue()
        ->and(inWs($this->ws, fn () => DB::table('ai_knowledge_chunks')->count()))->toBe(2)
        ->and(inWs($this->ws, fn () => DB::table('ai_knowledge_sources')->where('id', $second)->value('error')))->toBe('knowledge-full')
        ->and(inWs($this->ws, fn () => DB::table('ai_knowledge_sources')->where('id', $first)->value('status')))->toBe('ready');
});
