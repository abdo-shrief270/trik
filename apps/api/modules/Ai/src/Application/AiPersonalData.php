<?php

declare(strict_types=1);

namespace Modules\Ai\Application;

use App\Support\Privacy\DataSubject;
use App\Support\Privacy\PersonalDataSource;
use Illuminate\Support\Facades\DB;

/**
 * The AI module in privacy requests: what customers wrote to the agent, its replies, hand-off summaries, voice
 * transcripts, answers a reviewer added to the agent's knowledge from their messages, and the agent's tool inputs.
 */
final class AiPersonalData implements PersonalDataSource
{
    public function name(): string
    {
        return 'ai';
    }

    public function expand(DataSubject $subject): DataSubject
    {
        return $subject;
    }

    public function export(DataSubject $subject): array
    {
        if ($subject->phones === []) {
            return [];
        }

        return [
            'answers' => DB::table('ai_answers')->whereIn('contact_phone', $subject->phones)->orderBy('created_at')
                ->get(['created_at', 'customer_text', 'reply', 'outcome'])->map(fn (\stdClass $r): array => (array) $r)->all(),
            'summaries' => DB::table('ai_conversations')->whereIn('contact_phone', $subject->phones)->whereNotNull('summary')->pluck('summary')->all(),
            'transcripts' => DB::table('ai_transcripts')->whereIn('contact_phone', $subject->phones)->orderBy('created_at')
                ->get(['created_at', 'text'])->map(fn (\stdClass $r): array => (array) $r)->all(),
            // a reviewer turned the customer's question and the reply into an answer the agent reuses (#264)
            'learned_answers' => DB::table('ai_knowledge_sources')->where('kind', 'answer')
                ->whereIn('answer_id', DB::table('ai_answers')->whereIn('contact_phone', $subject->phones)->select('id'))
                ->get(['created_at', 'question', 'answer'])->map(fn (\stdClass $r): array => (array) $r)->all(),
        ];
    }

    public function redact(DataSubject $subject): int
    {
        if ($subject->phones === []) {
            return 0;
        }

        $answers = DB::table('ai_answers')->whereIn('contact_phone', $subject->phones)->pluck('id')->all();
        $conversations = DB::table('ai_conversations')->whereIn('contact_phone', $subject->phones)->pluck('conversation_id')->all();
        $removed = 0;
        foreach (array_chunk($answers, 1000) as $ids) {
            // answers learned from this customer's words (their chunks go with them), and what the agent's tools were
            // given and returned for them (the hand-off summary, an order note)
            $removed += DB::table('ai_knowledge_sources')->where('kind', 'answer')->whereIn('answer_id', $ids)->delete();
            $removed += DB::table('ai_actions')->whereIn('answer_id', $ids)->update(['input' => '{}', 'result' => '{}']);
        }
        foreach (array_chunk($conversations, 1000) as $ids) {
            $removed += DB::table('ai_actions')->whereIn('conversation_id', $ids)->update(['input' => '{}', 'result' => '{}']);
        }

        return $removed + DB::table('ai_answers')->whereIn('contact_phone', $subject->phones)
            ->update(['customer_text' => null, 'reply' => null, 'corrected_text' => null, 'contact_phone' => ''])
            + DB::table('ai_conversations')->whereIn('contact_phone', $subject->phones)->update(['summary' => null, 'contact_phone' => ''])
            + DB::table('ai_transcripts')->whereIn('contact_phone', $subject->phones)->update(['text' => null, 'contact_phone' => '']);
    }
}
