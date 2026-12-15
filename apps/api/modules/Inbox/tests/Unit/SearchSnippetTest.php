<?php

declare(strict_types=1);

use Modules\Inbox\Domain\SearchSnippet;

/** The inbox search's snippet (#548): the match as written, folded the way the database's search folds. */
it('cuts the text around the match, as written, whatever the Arabic letter forms', function (string $text, string $q, ?array $expected): void {
    expect(SearchSnippet::around($text, $q, 6, 6))->toBe($expected);
})->with([
    'ta marbuta as ha' => ['عايز أغيّر عنوان المدرسة بكرة', 'المدرسه', ['before' => '…عنوان ', 'text' => 'المدرسة', 'after' => ' بكرة']],
    'without the shadda' => ['عايز أغيّر عنوان', 'اغير', ['before' => 'عايز ', 'text' => 'أغيّر', 'after' => ' عنوان']],
    'any case' => ['Where is my ORDER today?', 'my order', ['before' => '…re is ', 'text' => 'my ORDER', 'after' => ' today…']],
    'Persian digits' => ['رقم الطلب ۱۲۳۴ لو سمحت', '1234', ['before' => '…الطلب ', 'text' => '۱۲۳۴', 'after' => ' لو سم…']],
    'new lines as spaces' => ["line one\nline two", 'two', ['before' => '…line ', 'text' => 'two', 'after' => '']],
    'not there' => ['شكراً', 'zzzz', null],
    'an empty query' => ['شكراً', 'ـ', null],
]);

it('folds like trik_search_normalize, even where that drops a character', function (): void {
    expect(SearchSnippet::fold('أحمد إبراهيم آمنة ۰۱۲ ﻻ ـ'))->toBe('احمد ابراهيم امنه 012 لا ')
        // the database's diacritics range (U+064B–U+0670) holds the Arabic-Indic digits too: dropped there, so here
        ->and(SearchSnippet::fold('طلب ١٢'))->toBe('طلب ');
});

it('keeps markup as text: the client shows it, never renders it', function (): void {
    expect(SearchSnippet::around('<b>order</b> 55', 'order'))->toBe(['before' => '<b>', 'text' => 'order', 'after' => '</b> 55']);
});
