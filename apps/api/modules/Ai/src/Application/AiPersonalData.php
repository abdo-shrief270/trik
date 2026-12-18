<?php

declare(strict_types=1);

namespace Modules\Ai\Application;

use App\Support\Privacy\DataSubject;
use App\Support\Privacy\PersonalDataSource;
use Illuminate\Support\Facades\DB;

/** The AI module in privacy requests: what customers wrote to the agent, its replies, hand-off summaries and voice transcripts. */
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
        ];
    }

    public function redact(DataSubject $subject): int
    {
        if ($subject->phones === []) {
            return 0;
        }

        return DB::table('ai_answers')->whereIn('contact_phone', $subject->phones)
            ->update(['customer_text' => null, 'reply' => null, 'corrected_text' => null, 'contact_phone' => ''])
            + DB::table('ai_conversations')->whereIn('contact_phone', $subject->phones)->update(['summary' => null, 'contact_phone' => ''])
            + DB::table('ai_transcripts')->whereIn('contact_phone', $subject->phones)->update(['text' => null, 'contact_phone' => '']);
    }
}
