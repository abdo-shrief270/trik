<?php

declare(strict_types=1);

namespace Modules\Ai\Application;

use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

/**
 * The knowledge pieces closest to a question, in the active workspace only (#256): the query's embedding against every
 * ready chunk of the same embedding model, the dot product computed in Postgres (unit vectors: the cosine), best first,
 * above AI_KNOWLEDGE_MIN_SCORE. Bounded by AI_KNOWLEDGE_MAX_CHUNKS per workspace; with pgvector this becomes an index scan.
 */
final class Retriever
{
    public function __construct(private readonly AiClient $ai, private readonly TenantContext $tenant) {}

    /** @return list<array{id: string, source_id: string, kind: string, title: string, content: string, score: float}> */
    public function search(string $query, ?int $limit = null): array
    {
        if (trim($query) === '') {
            return [];
        }
        $embeddings = $this->ai->embed([mb_substr($query, 0, 2000)]);
        $vector = '{'.implode(',', array_map(fn (float $x): string => (string) $x, $embeddings->vectors[0] ?? [])).'}';
        $rows = DB::select(<<<'SQL'
            select c.id, c.source_id, c.content, s.kind, s.title, score
            from ai_knowledge_chunks c
            join ai_knowledge_sources s on s.id = c.source_id and s.status = 'ready'
            cross join lateral (select sum(a * b) as score from unnest(c.embedding, ?::real[]) as t(a, b)) m
            where c.workspace_id = ? and c.embedding_model = ? and score >= ?
            order by score desc, c.id
            limit ?
            SQL, [$vector, $this->tenant->require(), $embeddings->model, (float) config('ai.knowledge.min_score', 0.15),
            max(1, min(20, $limit ?? (int) config('ai.knowledge.top_k', 5)))]);

        return array_values(array_map(fn (\stdClass $r): array => [
            'id' => (string) $r->id, 'source_id' => (string) $r->source_id, 'kind' => (string) $r->kind, 'title' => (string) $r->title,
            'content' => (string) $r->content, 'score' => round((float) $r->score, 4),
        ], $rows));
    }
}
