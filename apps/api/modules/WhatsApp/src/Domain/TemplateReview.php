<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Domain;

/**
 * Templates in Meta's shape (#52): builds the components from the template manager's fields, checks them for what Meta
 * rejects (before a submission is wasted: a rejected name+language can't be reused for weeks), and maps Meta's rejection
 * reasons to a suggested fix. Pure: no framework code.
 *
 * Checks (`errors` refuse a submission; `warnings` don't):
 *  - body: required, at most 1,024 characters; variables {{1}}…{{n}} in order, not first or last, one example each;
 *  - header: text at most 60 characters with at most one variable, or a media placeholder (image, video, document);
 *  - footer: at most 60 characters, no variables;
 *  - buttons: at most 10 (2 links, 1 phone number), text at most 25 characters, links https;
 *  - warnings: few words for many variables (Meta's "too many variables for its length"), a media header without a
 *    sample, marketing without a way to opt out.
 */
final class TemplateReview
{
    public const int BODY_MAX = 1024;

    public const int HEADER_MAX = 60;

    public const int FOOTER_MAX = 60;

    public const int BUTTON_TEXT_MAX = 25;

    public const int BUTTONS_MAX = 10;

    public const array HEADER_FORMATS = ['text', 'image', 'video', 'document'];

    public const array BUTTON_TYPES = ['quick_reply', 'url', 'phone_number'];

    /** Meta's rejection reasons => suggestion code. */
    private const array SUGGESTIONS = [
        'INVALID_FORMAT' => 'fix-format',
        'ABUSIVE_CONTENT' => 'remove-abusive-content',
        'INCORRECT_CATEGORY' => 'change-category',
        'TAG_CONTENT_MISMATCH' => 'change-category',
        'PROMOTIONAL' => 'use-marketing',
        'SCAM' => 'remove-misleading-content',
    ];

    /** @var array<string, array{en: string, ar: string}> */
    private const array SUGGESTION_TEXT = [
        'fix-format' => [
            'en' => 'Check the variables: {{1}}, {{2}}… in order, never the first or last thing in the text, and give an example for each. Keep the footer and buttons short.',
            'ar' => 'راجع المتغيرات: {{1}} و{{2}}… بالترتيب، ومش في أول ولا آخر الرسالة، واكتب مثال لكل واحد. وخلي التذييل والأزرار قصيرة.',
        ],
        'remove-abusive-content' => [
            'en' => 'Remove words that could read as threatening, rude or pressuring, then submit again.',
            'ar' => 'شيل أي كلام ممكن يتفهم إنه تهديد أو قلة ذوق أو ضغط على العميل، وابعته تاني.',
        ],
        'change-category' => [
            'en' => 'The category does not match the text. Use Utility only for a specific order or account update; anything that promotes or sells is Marketing.',
            'ar' => 'التصنيف مش مناسب للنص. "خدمي" (Utility) لتحديث عن طلب أو حساب معين بس، وأي حاجة فيها عرض أو بيع تبقى "تسويقي" (Marketing).',
        ],
        'use-marketing' => [
            'en' => 'WhatsApp read this as promotional. Remove offers and discounts from a Utility template, or submit it as Marketing.',
            'ar' => 'WhatsApp اعتبرها رسالة ترويجية. شيل العروض والخصومات من القالب الخدمي، أو قدّمه كتسويقي.',
        ],
        'remove-misleading-content' => [
            'en' => 'Make the text plainly about your store and the customer\'s order; remove anything that could look misleading, and use your own domain for links.',
            'ar' => 'خلي النص واضح إنه عن متجرك وطلب العميل، وشيل أي حاجة ممكن تبان مضللة، واستخدم رابط دومين متجرك.',
        ],
        'fix-variables' => [
            'en' => 'Use fewer variables, or add more fixed words around them, and give an example for each.',
            'ar' => 'قلل المتغيرات أو زوّد الكلام الثابت حواليها، واكتب مثال لكل متغير.',
        ],
        'make-unique' => [
            'en' => 'A template with the same text exists already. Change the wording or use the existing one.',
            'ar' => 'فيه قالب بنفس النص قبل كده. غيّر الصياغة أو استخدم القالب الموجود.',
        ],
        'fix-links' => [
            'en' => 'Use full https links on your own domain; avoid link shorteners.',
            'ar' => 'استخدم روابط https كاملة على دومين متجرك، ومن غير اختصار روابط.',
        ],
        'review-policy' => [
            'en' => 'Read WhatsApp\'s template guidelines, adjust the text and submit again, or ask Trik support.',
            'ar' => 'راجع قواعد قوالب WhatsApp، عدّل النص وابعته تاني، أو كلم دعم Trik.',
        ],
    ];

    /**
     * Meta's components from the manager's fields.
     *
     * @param  array{format: string, text?: string|null, example?: string|null}|null  $header
     * @param  list<string>  $examples  one per body variable
     * @param  list<array{type: string, text: string, url?: string|null, phone_number?: string|null, example?: string|null}>  $buttons
     * @return list<array<string, mixed>>
     */
    public static function components(?array $header, string $body, array $examples, ?string $footer, array $buttons): array
    {
        $components = [];
        if ($header !== null) {
            $format = strtoupper($header['format']);
            $h = ['type' => 'HEADER', 'format' => $format];
            if ($format === 'TEXT') {
                $h['text'] = (string) ($header['text'] ?? '');
                if (($header['example'] ?? null) !== null && $header['example'] !== '') {
                    $h['example'] = ['header_text' => [(string) $header['example']]];
                }
            } elseif (($header['example'] ?? null) !== null && $header['example'] !== '') {
                // a media sample: an upload handle (Meta's resumable upload) or a sample URL
                $h['example'] = ['header_handle' => [(string) $header['example']]];
            }
            $components[] = $h;
        }

        $b = ['type' => 'BODY', 'text' => $body];
        if (self::variables($body) !== [] && $examples !== []) {
            $b['example'] = ['body_text' => [array_values($examples)]];
        }
        $components[] = $b;

        if ($footer !== null && trim($footer) !== '') {
            $components[] = ['type' => 'FOOTER', 'text' => trim($footer)];
        }

        if ($buttons !== []) {
            $components[] = ['type' => 'BUTTONS', 'buttons' => array_map(static function (array $button): array {
                $type = strtoupper($button['type']);
                $out = ['type' => $type, 'text' => $button['text']];
                if ($type === 'URL') {
                    $out['url'] = (string) ($button['url'] ?? '');
                    if (($button['example'] ?? null) !== null && $button['example'] !== '') {
                        $out['example'] = [(string) $button['example']];
                    }
                } elseif ($type === 'PHONE_NUMBER') {
                    $out['phone_number'] = (string) ($button['phone_number'] ?? '');
                }

                return $out;
            }, $buttons)];
        }

        return $components;
    }

    /**
     * The manager's fields read back from components (for the API).
     *
     * @param  list<array<string, mixed>>  $components
     * @return array{header: array{format: string, text: string|null, example: string|null}|null, body: string, examples: list<string>, footer: string|null, buttons: list<array{type: string, text: string, url: string|null, phone_number: string|null}>}
     */
    public static function fields(array $components): array
    {
        $out = ['header' => null, 'body' => '', 'examples' => [], 'footer' => null, 'buttons' => []];
        foreach ($components as $c) {
            $type = strtoupper((string) ($c['type'] ?? ''));
            if ($type === 'HEADER') {
                $format = strtolower((string) ($c['format'] ?? 'text'));
                $ex = $c['example'] ?? [];
                $sample = is_array($ex) ? ($ex['header_text'][0] ?? $ex['header_handle'][0] ?? null) : null;
                $out['header'] = ['format' => $format, 'text' => isset($c['text']) ? (string) $c['text'] : null, 'example' => is_scalar($sample) ? (string) $sample : null];
            } elseif ($type === 'BODY') {
                $out['body'] = (string) ($c['text'] ?? '');
                $rows = $c['example']['body_text'][0] ?? [];
                $out['examples'] = is_array($rows) ? array_values(array_map(static fn (mixed $v): string => is_scalar($v) ? (string) $v : '', $rows)) : [];
            } elseif ($type === 'FOOTER') {
                $out['footer'] = (string) ($c['text'] ?? '');
            } elseif ($type === 'BUTTONS') {
                foreach ((array) ($c['buttons'] ?? []) as $b) {
                    if (is_array($b)) {
                        $out['buttons'][] = [
                            'type' => strtolower((string) ($b['type'] ?? 'quick_reply')),
                            'text' => (string) ($b['text'] ?? ''),
                            'url' => isset($b['url']) ? (string) $b['url'] : null,
                            'phone_number' => isset($b['phone_number']) ? (string) $b['phone_number'] : null,
                        ];
                    }
                }
            }
        }

        return $out;
    }

    /**
     * What Meta would reject (errors) or may reject (warnings).
     *
     * @param  list<array<string, mixed>>  $components
     * @return array{errors: list<array{code: string, field: string}>, warnings: list<array{code: string, field: string}>}
     */
    public static function check(array $components, string $category): array
    {
        $f = self::fields($components);
        $errors = [];
        $warnings = [];

        $body = $f['body'];
        $vars = self::variables($body);
        if (trim($body) === '') {
            $errors[] = ['code' => 'body-missing', 'field' => 'body'];
        }
        if (mb_strlen($body) > self::BODY_MAX) {
            $errors[] = ['code' => 'body-too-long', 'field' => 'body'];
        }
        $distinct = array_values(array_unique($vars));
        sort($distinct);
        if ($distinct !== [] && $distinct !== range(1, count($distinct))) {
            $errors[] = ['code' => 'variables-not-sequential', 'field' => 'body'];
        }
        if (preg_match('/^\s*\{\{\d+\}\}/u', $body) === 1 || preg_match('/\{\{\d+\}\}[\s.!?؟]*$/u', $body) === 1) {
            $errors[] = ['code' => 'variable-at-edge', 'field' => 'body'];
        }
        if (count($f['examples']) < count($distinct) || in_array('', array_map('trim', array_slice($f['examples'], 0, count($distinct))), true)) {
            $errors[] = ['code' => 'examples-missing', 'field' => 'body.examples'];
        }
        $words = count(preg_split('/\s+/u', trim((string) preg_replace('/\{\{\d+\}\}/', ' ', $body)), -1, PREG_SPLIT_NO_EMPTY) ?: []);
        if ($distinct !== [] && $words < 3 * count($distinct)) {
            $warnings[] = ['code' => 'too-many-variables', 'field' => 'body'];
        }

        if ($f['header'] !== null) {
            if (! in_array($f['header']['format'], self::HEADER_FORMATS, true)) {
                $errors[] = ['code' => 'header-format-invalid', 'field' => 'header.format'];
            } elseif ($f['header']['format'] === 'text') {
                $text = (string) $f['header']['text'];
                if (trim($text) === '' || mb_strlen($text) > self::HEADER_MAX) {
                    $errors[] = ['code' => 'header-text-invalid', 'field' => 'header.text'];
                }
                $hv = self::variables($text);
                if (count($hv) > 1 || ($hv !== [] && $hv !== [1])) {
                    $errors[] = ['code' => 'header-variables', 'field' => 'header.text'];
                } elseif ($hv !== [] && ($f['header']['example'] ?? '') === '') {
                    $errors[] = ['code' => 'examples-missing', 'field' => 'header.example'];
                }
            } elseif (($f['header']['example'] ?? null) === null) {
                $warnings[] = ['code' => 'header-sample-missing', 'field' => 'header.example'];
            }
        }

        if ($f['footer'] !== null && (mb_strlen($f['footer']) > self::FOOTER_MAX || self::variables($f['footer']) !== [])) {
            $errors[] = ['code' => 'footer-invalid', 'field' => 'footer'];
        }

        $buttons = $f['buttons'];
        $byType = array_count_values(array_map(static fn (array $b): string => $b['type'], $buttons));
        if (count($buttons) > self::BUTTONS_MAX || ($byType['url'] ?? 0) > 2 || ($byType['phone_number'] ?? 0) > 1) {
            $errors[] = ['code' => 'too-many-buttons', 'field' => 'buttons'];
        }
        foreach ($buttons as $i => $b) {
            if (! in_array($b['type'], self::BUTTON_TYPES, true) || trim($b['text']) === '' || mb_strlen($b['text']) > self::BUTTON_TEXT_MAX) {
                $errors[] = ['code' => 'button-invalid', 'field' => "buttons.{$i}"];
            } elseif ($b['type'] === 'url' && preg_match('#^https://[^\s/$.?\#].[^\s]*$#i', (string) $b['url']) !== 1) {
                $errors[] = ['code' => 'button-url-invalid', 'field' => "buttons.{$i}.url"];
            } elseif ($b['type'] === 'phone_number' && preg_match('/^\+?\d{8,15}$/', (string) $b['phone_number']) !== 1) {
                $errors[] = ['code' => 'button-phone-invalid', 'field' => "buttons.{$i}.phone_number"];
            }
        }

        if (strtolower($category) === 'marketing') {
            $optOut = $f['footer'] !== null && preg_match('/stop|إيقاف|ايقاف|وقف/iu', $f['footer']) === 1;
            foreach ($buttons as $b) {
                $optOut = $optOut || preg_match('/stop|إيقاف|ايقاف|وقف/iu', $b['text']) === 1;
            }
            if (! $optOut) {
                $warnings[] = ['code' => 'marketing-opt-out-missing', 'field' => 'footer'];
            }
        }

        return ['errors' => $errors, 'warnings' => $warnings];
    }

    /**
     * A suggested fix for Meta's rejection reason (its `reason` code or free text).
     *
     * @return array{code: string, en: string, ar: string}
     */
    public static function suggestion(?string $reason): array
    {
        $r = strtoupper(trim((string) $reason));
        $code = self::SUGGESTIONS[$r] ?? match (true) {
            str_contains($r, 'VARIABLE') || str_contains($r, 'PARAMETER') => 'fix-variables',
            str_contains($r, 'DUPLICATE') || str_contains($r, 'ALREADY EXISTS') => 'make-unique',
            str_contains($r, 'URL') || str_contains($r, 'LINK') => 'fix-links',
            str_contains($r, 'CATEGORY') => 'change-category',
            str_contains($r, 'FORMAT') => 'fix-format',
            default => 'review-policy',
        };

        return ['code' => $code, ...self::SUGGESTION_TEXT[$code]];
    }

    /** @return list<int> the variable numbers in order of appearance */
    public static function variables(string $text): array
    {
        preg_match_all('/\{\{(\d+)\}\}/', $text, $m);

        return array_map('intval', $m[1]);
    }
}
