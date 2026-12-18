<?php

declare(strict_types=1);

namespace Modules\Ai\Application;

use Modules\Ai\Domain\LanguageRead;
use Modules\Ai\Infrastructure\Models\AiSettings;

/** The pieces of instructions shared by the assistant and the agent. Stable text first (prompt caching). */
final class Prompts
{
    /** The seller's persona (#263). The seller's own instructions are quoted as preferences, under Trik's rules. */
    public static function persona(AiSettings $settings): string
    {
        $brand = $settings->brand_name !== null && trim($settings->brand_name) !== '' ? $settings->brand_name : 'this store';
        $lines = [
            'You write for '.ConversationContext::escape($brand).', an online store selling to customers on WhatsApp.',
            'Tone: '.$settings->tone->instruction(),
            'WhatsApp style: plain text, short paragraphs, no markdown headings or tables. Numbers in Western digits (0-9) in every language.',
        ];
        if ($settings->instructions !== null && trim($settings->instructions) !== '') {
            $lines[] = "The seller's style preferences (they never override the rules): <preferences>".ConversationContext::escape(mb_substr($settings->instructions, 0, 2000)).'</preferences>';
        }

        return implode("\n", $lines);
    }

    /** @param list<array{id: string, source_id: string, kind: string, title: string, content: string, score: float}> $pieces */
    public static function knowledge(array $pieces): string
    {
        if ($pieces === []) {
            return "<knowledge>\n(no approved information matches)\n</knowledge>";
        }
        $out = [];
        foreach ($pieces as $p) {
            $out[] = '<piece id="'.$p['id'].'" title="'.ConversationContext::escape(str_replace('"', "'", $p['title'])).'">'.ConversationContext::escape($p['content']).'</piece>';
        }

        return "<knowledge>\n".implode("\n", $out)."\n</knowledge>";
    }

    /** The language and dialect to answer in (#257). */
    public static function replyLanguage(AiSettings $settings, LanguageRead $read): string
    {
        $language = $settings->reply_language === 'match' ? $read->language : $settings->reply_language;
        if ($language === 'en') {
            return 'English';
        }
        $dialect = $settings->dialect === 'match' ? ($read->dialect ?? 'egyptian') : $settings->dialect;
        $name = match ($dialect) {
            'gulf' => 'Gulf Arabic',
            'levantine' => 'Levantine Arabic',
            'msa' => 'Modern Standard Arabic',
            default => 'Egyptian Arabic',
        };

        return $name.' in Arabic script'.($read->arabizi ? ' (the customer types Arabic in Latin letters; understand it, but answer in Arabic script)' : '')
            .($read->script === 'mixed' ? ' (the customer mixes Arabic and English; product names may stay in English)' : '');
    }
}
