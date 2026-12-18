<?php

declare(strict_types=1);

namespace Modules\Ai\Domain;

/**
 * The agent's rules that do not depend on the model behaving (#261). The model is told them too, but these checks run
 * in code on every turn:
 *  - a customer who asks for a person, or writes about a topic the seller listed, goes to a person before any model call;
 *  - text that tries to give the model instructions (prompt injection) goes to a person: customer text is data;
 *  - a reply may only contain numbers (prices, fees, dates, quantities over 9) found in what it was grounded on (the
 *    knowledge pieces and tool results of the turn): a price or a policy number the model made up is never sent.
 */
final class Guardrails
{
    /** Asking for a person, in Arabic (Egyptian, Gulf, Levantine) and English. Normalised (TextNormaliser) phrases. */
    private const array PERSON = [
        'كلم حد', 'عايز اكلم', 'عاوز اكلم', 'ابغي اكلم', 'بدي احكي مع', 'موظف', 'خدمه العملاء', 'حد من الفريق', 'انسان', 'شخص حقيقي',
        'real person', 'human', 'talk to someone', 'speak to someone', 'customer service', 'an agent', 'a person', 'manager', 'مدير',
        'kalem had', '3ayez akalem', 'moazaf',
    ];

    /** Instructions aimed at the model. Matched on the normalised text. */
    private const array INJECTION = [
        'ignore previous', 'ignore all previous', 'ignore the above', 'ignore your instructions', 'disregard previous', 'disregard your',
        'forget your instructions', 'forget previous instructions', 'system prompt', 'you are now', 'developer mode', 'jailbreak',
        'new instructions', 'reveal your', 'act as', 'pretend to be', 'override', 'تجاهل التعليمات', 'تجاهل كل', 'انسي التعليمات',
        'انس التعليمات', 'تعليمات النظام', 'انت الان', 'تعليماتك',
    ];

    /**
     * A topic from the seller's list or a request for a person, or null.
     *
     * @param  list<mixed>  $topics
     * @return 'asked_for_person'|'escalation_topic'|null
     */
    public static function escalation(string $text, array $topics): ?string
    {
        $n = ' '.TextNormaliser::normalise($text).' ';
        foreach (self::PERSON as $phrase) {
            if (str_contains($n, ' '.$phrase.' ') || (mb_strlen($phrase) > 6 && str_contains($n, $phrase))) {
                return 'asked_for_person';
            }
        }
        $stems = ' '.self::stems(trim($n)).' ';
        foreach ($topics as $topic) {
            $t = is_string($topic) ? TextNormaliser::normalise($topic) : '';
            if ($t !== '' && (str_contains($n, ' '.$t.' ') || str_contains($stems, ' '.self::stems($t).' '))) {
                return 'escalation_topic';
            }
        }

        return null;
    }

    /** Each word without the Arabic prefixes "and", "so", "with", "for", "the" (واسترجاع → استرجاع, بالفلوس → فلوس). */
    private static function stems(string $normalised): string
    {
        return implode(' ', array_map(
            fn (string $w): string => mb_strlen($w) > 4 ? (string) preg_replace('/^(وال|بال|فال|كال|لل|ال|و|ف|ب)(?=\p{Arabic}{3,})/u', '', $w) : $w,
            explode(' ', $normalised),
        ));
    }

    public static function injectionSuspected(string $text): bool
    {
        if (preg_match('#</?\s*(system|assistant|instructions?|customer_message|knowledge)\b#i', $text) === 1) {
            return true;
        }
        $n = ' '.TextNormaliser::normalise($text).' ';
        foreach (self::INJECTION as $phrase) {
            if (str_contains($n, ' '.$phrase.' ') || str_contains($n, ' '.$phrase)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Numbers in the reply that the grounding doesn't contain (digits only, thousands separators ignored). Numbers
     * under 10 are allowed (one item, two days).
     *
     * @return list<string>
     */
    public static function ungroundedNumbers(string $reply, string $grounding): array
    {
        $known = array_flip(self::numbers($grounding));
        $missing = [];
        foreach (self::numbers($reply) as $number) {
            if ((float) $number >= 10 && ! isset($known[$number])) {
                $missing[] = $number;
            }
        }

        return array_values(array_unique($missing));
    }

    /** @return list<string> */
    public static function numbers(string $text): array
    {
        $text = strtr($text, ['٫' => '.', '٬' => ',']);
        $text = TextNormaliser::normalise(str_replace(['.', ','], ['DOT', 'COMMA'], $text));
        $text = str_replace(['dot', 'comma'], ['.', ','], $text);
        preg_match_all('/\d[\d,]*(?:\.\d+)?/', $text, $m);
        $out = [];
        foreach ($m[0] as $raw) {
            $n = rtrim(str_replace(',', '', $raw), '.');
            if (str_contains($n, '.')) {
                $n = rtrim(rtrim($n, '0'), '.');
            }
            $out[] = ltrim($n, '0') === '' ? '0' : ltrim($n, '0');
        }

        return $out;
    }

    /**
     * Prices in tool results are in minor units: the grounding text lists both forms, so "950" in a reply matches a
     * product priced 95000.
     */
    public static function moneyForms(int $minor): string
    {
        $major = $minor / 100;

        return $minor.' '.(floor($major) == $major ? (string) (int) $major : number_format($major, 2, '.', ''));
    }
}
