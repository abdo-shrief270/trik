<?php

declare(strict_types=1);

namespace Modules\Ai\Domain;

/** The readable text of an HTML page (#256): scripts, styles and navigation dropped, block elements as paragraphs. */
final class HtmlText
{
    public static function of(string $html): string
    {
        $html = (string) preg_replace('#<(script|style|noscript|svg|template|iframe|head|nav|footer)\b[^>]*>.*?</\1\s*>#is', ' ', $html);
        $html = (string) preg_replace('#<!--.*?-->#s', ' ', $html);
        $html = (string) preg_replace('#<(br|/p|/div|/li|/h[1-6]|/tr|/section|/article)\b[^>]*>#i', "\n\n", $html);
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = (string) preg_replace('/[ \t\x{00A0}]+/u', ' ', $text);
        $text = implode("\n", array_map('trim', explode("\n", $text)));
        $text = (string) preg_replace('/\n\s*\n(\s*\n)+/u', "\n\n", $text);

        return trim($text);
    }
}
