<?php

declare(strict_types=1);

use Modules\WhatsApp\Domain\MessagingTier;
use Modules\WhatsApp\Domain\TemplateReview;

/* Meta's template rules (#52) and the number's tier and quality (#54), without the framework. */

function reviewCodes(array $components, string $category = 'utility'): array
{
    $r = TemplateReview::check($components, $category);

    return [array_column($r['errors'], 'code'), array_column($r['warnings'], 'code')];
}

it('builds Meta\'s components and reads them back', function (): void {
    $components = TemplateReview::components(['format' => 'image', 'example' => 'https://cdn.example.com/a.jpg'], 'Hi {{1}}, your order number {{2}} is ready for pickup today.', ['Mona', '1048'], 'Trik', [
        ['type' => 'quick_reply', 'text' => 'OK'], ['type' => 'url', 'text' => 'Track', 'url' => 'https://t.example.com/{{1}}', 'example' => 'abc'], ['type' => 'phone_number', 'text' => 'Call', 'phone_number' => '+201000000000'],
    ]);
    expect($components[0])->toBe(['type' => 'HEADER', 'format' => 'IMAGE', 'example' => ['header_handle' => ['https://cdn.example.com/a.jpg']]])
        ->and($components[3]['buttons'][1])->toBe(['type' => 'URL', 'text' => 'Track', 'url' => 'https://t.example.com/{{1}}', 'example' => ['abc']]);
    $fields = TemplateReview::fields($components);
    expect($fields['body'])->toBe('Hi {{1}}, your order number {{2}} is ready for pickup today.')->and($fields['examples'])->toBe(['Mona', '1048'])
        ->and($fields['header']['format'])->toBe('image')->and(array_column($fields['buttons'], 'type'))->toBe(['quick_reply', 'url', 'phone_number']);
    expect(reviewCodes($components))->toBe([[], []]);
});

it('finds what Meta rejects before it is submitted', function (): void {
    expect(reviewCodes(TemplateReview::components(null, '{{1}} and {{3}}', ['a'], null, []))[0])
        ->toContain('variables-not-sequential', 'variable-at-edge', 'examples-missing');
    expect(reviewCodes(TemplateReview::components(null, '', [], null, []))[0])->toContain('body-missing');
    expect(reviewCodes(TemplateReview::components(null, str_repeat('x', 1025), [], null, []))[0])->toContain('body-too-long');
    expect(reviewCodes(TemplateReview::components(['format' => 'text', 'text' => 'A {{1}} {{2}}'], 'Hello there.', [], null, []))[0])->toContain('header-variables');
    expect(reviewCodes(TemplateReview::components(null, 'Hello there.', [], null, array_fill(0, 11, ['type' => 'quick_reply', 'text' => 'x'])))[0])->toContain('too-many-buttons');
    expect(reviewCodes(TemplateReview::components(null, 'Hello there.', [], null, [['type' => 'url', 'text' => 'Go', 'url' => 'http://insecure.example.com']]))[0])->toContain('button-url-invalid');
    // a marketing template without a way to stop: a warning, not an error
    expect(reviewCodes(TemplateReview::components(null, 'Big sale today on everything.', [], null, []), 'marketing'))->toBe([[], ['marketing-opt-out-missing']]);
});

it('suggests a fix for Meta\'s rejection reasons, in Arabic and English', function (?string $reason, string $code): void {
    $s = TemplateReview::suggestion($reason);
    expect($s['code'])->toBe($code)->and($s['en'])->not->toBe('')->and($s['ar'])->not->toBe('');
})->with([
    ['INCORRECT_CATEGORY', 'change-category'],
    ['INVALID_FORMAT', 'fix-format'],
    ['ABUSIVE_CONTENT', 'remove-abusive-content'],
    ['TAG_CONTENT_MISMATCH', 'change-category'],
    ['Duplicate content of an existing template', 'make-unique'],
    ['Variable parameters are not allowed at the end', 'fix-variables'],
    [null, 'review-policy'],
    ['something new', 'review-policy'],
]);

it('reads Meta\'s tiers, quality drops and throughput', function (): void {
    expect(MessagingTier::limit('TIER_1K'))->toBe(1000)->and(MessagingTier::limit('1K'))->toBe(1000)
        ->and(MessagingTier::limit('tier_250'))->toBe(250)->and(MessagingTier::limit('TIER_UNLIMITED'))->toBeNull()
        ->and(MessagingTier::limit('nonsense'))->toBeNull()->and(MessagingTier::normalise('100k'))->toBe('TIER_100K');
    expect(MessagingTier::qualityDropped('GREEN', 'YELLOW'))->toBeTrue()->and(MessagingTier::qualityDropped('YELLOW', 'RED'))->toBeTrue()
        ->and(MessagingTier::qualityDropped('RED', 'GREEN'))->toBeFalse()->and(MessagingTier::qualityDropped(null, 'RED'))->toBeFalse()
        ->and(MessagingTier::qualityDropped('GREEN', 'UNKNOWN'))->toBeFalse();
    expect(MessagingTier::messagesPerSecond('HIGH'))->toBe(1000)->and(MessagingTier::messagesPerSecond('STANDARD'))->toBe(80)
        ->and(MessagingTier::messagesPerSecond(null, 40))->toBe(40);
});
