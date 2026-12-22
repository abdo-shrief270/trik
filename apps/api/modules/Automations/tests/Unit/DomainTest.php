<?php

declare(strict_types=1);

use Modules\Automations\Domain\Condition;
use Modules\Automations\Domain\Definition;
use Modules\Automations\Domain\KeywordMatcher;
use Modules\Automations\Domain\Placeholders;
use Modules\Automations\Domain\RecipeLibrary;
use Modules\Automations\Domain\TextNormalizer;

it('folds Arabic for matching: diacritics, tatweel, alef, taa marbuta, alef maqsura, Arabic-Indic digits, punctuation', function (string $in, string $out): void {
    expect(TextNormalizer::fold($in))->toBe($out);
})->with([
    ['السِّعْـــر', 'السعر'],
    ['أسعار إيه آخر', 'اسعار ايه اخر'],
    ['شحنة مجانية', 'شحنه مجانيه'],
    ['على فين', 'علي فين'],
    ['عرض ٣ و ۴', 'عرض 3 و 4'],
    ["  Price?!\u{200F}  NOW ", 'price now'],
    ['ﻻ', 'لا'], // a presentation form, by NFKC
    ['کی کیف', 'كي كيف'], // Persian kaf and yeh (a Persian or Urdu keyboard)
]);

it('matches a keyword typed with Persian yeh and kaf as the Arabic one', function (): void {
    expect(KeywordMatcher::matches(TextNormalizer::fold('عایز اعرف الکمیه'), [TextNormalizer::fold('الكميه')], 'word'))->toBe('الكميه')
        ->and(KeywordMatcher::matches(TextNormalizer::fold('بکام'), [TextNormalizer::fold('بكام')], 'exact'))->toBe('بكام');
});

it('matches keywords exactly, as whole words or anywhere', function (): void {
    $folded = TextNormalizer::fold('عايز أعرف السعر لو سمحت');
    expect(KeywordMatcher::matches($folded, ['السعر'], 'word'))->toBe('السعر')
        ->and(KeywordMatcher::matches($folded, ['سعر'], 'word'))->toBeNull()
        ->and(KeywordMatcher::matches($folded, ['سعر'], 'contains'))->toBe('سعر')
        ->and(KeywordMatcher::matches($folded, ['السعر'], 'exact'))->toBeNull()
        ->and(KeywordMatcher::matches(TextNormalizer::fold('السِّعر'), ['السعر'], 'exact'))->toBe('السعر')
        ->and(KeywordMatcher::matches($folded, ['لو سمحت'], 'word'))->toBe('لو سمحت');
});

it('fills only the allowed variables and says which are missing', function (): void {
    $missing = [];
    expect(Placeholders::fill('Hi {{contact.first_name}}, order {{ order.number }} {{order.total}}', ['contact.first_name' => 'Mona', 'order.number' => '#1'], $missing))
        ->toBe('Hi Mona, order #1 ')
        ->and($missing)->toBe(['order.total'])
        ->and(Placeholders::unknown('{{contact.password}} {{contact.name}}'))->toBe(['contact.password']);
});

it('evaluates conditions against what is known about the customer', function (): void {
    $facts = ['contact.language' => 'ar', 'contact.tags' => ['t1'], 'order.total' => 50000, 'contact.attributes' => ['size' => 'L'], 'conversation.window_open' => false];
    expect(Condition::holds(['field' => 'contact.language', 'op' => 'eq', 'value' => 'ar'], $facts))->toBeTrue()
        ->and(Condition::holds(['field' => 'contact.tag', 'op' => 'has', 'value' => 't1'], $facts))->toBeTrue()
        ->and(Condition::holds(['field' => 'contact.tag', 'op' => 'not_has', 'value' => 't1'], $facts))->toBeFalse()
        ->and(Condition::holds(['field' => 'order.total', 'op' => 'gte', 'value' => 50000], $facts))->toBeTrue()
        ->and(Condition::holds(['field' => 'contact.attribute.size', 'op' => 'eq', 'value' => 'L'], $facts))->toBeTrue()
        ->and(Condition::holds(['field' => 'contact.attribute.color', 'op' => 'exists'], $facts))->toBeFalse()
        ->and(Condition::holds(['field' => 'conversation.window_open', 'op' => 'is', 'value' => true], $facts))->toBeFalse()
        ->and(Condition::problems(['field' => 'contact.password', 'op' => 'eq', 'value' => 1]))->not->toBe([]);
});

it('walks a definition: next, branches and the end', function (): void {
    $d = Definition::of(['trigger' => ['type' => 'order_delivered'], 'steps' => [
        ['id' => 'a', 'type' => 'wait', 'minutes' => 10],
        ['id' => 'b', 'type' => 'branch', 'condition' => ['field' => 'contact.language', 'op' => 'eq', 'value' => 'ar'], 'then' => 'c', 'else' => null],
        ['id' => 'c', 'type' => 'stop'],
    ]]);
    expect($d->firstStepId())->toBe('a')->and($d->nextAfter('a'))->toBe('b')->and($d->nextAfter('c'))->toBeNull()
        ->and(Definition::problems(['trigger' => ['type' => 'order_delivered'], 'steps' => [['id' => 'a', 'type' => 'stop', 'next' => 'a']]]))->toHaveKey('steps.0.next');
});

it('ships every recipe valid, in Arabic and English', function (): void {
    foreach (RecipeLibrary::all() as $recipe) {
        foreach (['ar', 'en'] as $language) {
            $installed = RecipeLibrary::install($recipe['key'], $language);
            expect($installed)->not->toBeNull()
                ->and(Definition::problems($installed === null ? null : $installed['definition']))->toBe([]);
        }
        expect($recipe['name'])->toHaveKeys(['ar', 'en'])->and($recipe['description'])->toHaveKeys(['ar', 'en']);
    }
});
