<?php

declare(strict_types=1);

namespace Modules\Ai\Domain;

/**
 * Before a template goes to Meta (#266): will it likely be classed as MARKETING, which costs far more than UTILITY to
 * send (and Meta re-classifies utility templates that promote)? Explainable rules over the template's own text only:
 * promotional words and offers point to marketing; a specific transaction (an order, a shipment, a payment, with a
 * variable for it) points to utility; a code to authentication. No other seller's data is used (a cross-tenant
 * "what got approved" model would need data Trik can't justify sharing between sellers).
 */
final class TemplateCategoryAdvisor
{
    private const array MARKETING = [
        'discount', 'sale', 'offer', 'promo', 'promotion', 'coupon', 'off', 'free shipping', 'new arrivals', 'new collection',
        'limited time', 'shop now', 'buy now', 'order now', 'exclusive', 'deal', 'deals', 'black friday', 'reward', 'we miss you',
        'check out our', 'don t miss', 'last chance', 'gift', 'bestseller', 'best seller', 'subscribe',
        'خصم', 'خصومات', 'عرض', 'عروض', 'تخفيض', 'تخفيضات', 'كوبون', 'كود خصم', 'شحن مجاني', 'مجانا', 'لفتره محدوده', 'اشتري الان',
        'اطلب الان', 'تسوق', 'وصل حديثا', 'تشكيله جديده', 'هديه', 'الجمعه البيضاء', 'متفوتش', 'لا تفوت', 'حصري', 'وحشتنا', 'اوكازيون',
    ];

    private const array UTILITY = [
        'order', 'your order', 'order number', 'shipment', 'shipped', 'shipping', 'delivery', 'delivered', 'tracking', 'track',
        'confirm', 'confirmation', 'payment', 'paid', 'invoice', 'receipt', 'refund', 'appointment', 'reservation', 'address',
        'طلب', 'طلبك', 'رقم الطلب', 'شحن', 'الشحنه', 'شحنتك', 'توصيل', 'التوصيل', 'تتبع', 'تاكيد', 'اكد', 'دفع', 'الدفع', 'فاتوره',
        'ايصال', 'استرداد', 'موعد', 'حجز', 'العنوان',
    ];

    private const array AUTHENTICATION = ['code', 'otp', 'verification', 'verify', 'one time', 'password', 'رمز', 'رمز التحقق', 'كود التفعيل', 'كلمه السر'];

    /**
     * @param  list<string>  $buttons  the buttons' texts
     * @return array{likely_category: string, requested_category: string|null, risk: string, marketing_signals: list<string>, utility_signals: list<string>, reasons: list<string>}
     */
    public static function advise(string $body, ?string $header = null, ?string $footer = null, array $buttons = [], ?string $requested = null): array
    {
        $text = implode("\n", array_filter([$header, $body, $footer, ...$buttons], fn (?string $s): bool => $s !== null && $s !== ''));
        $n = ' '.TextNormaliser::normalise($text).' ';
        $marketing = self::found($n, self::MARKETING);
        if (preg_match('/\d+\s*%|%\s*\d+/u', $text) === 1) {
            $marketing[] = '%';
        }
        $utility = self::found($n, self::UTILITY);
        $auth = self::found($n, self::AUTHENTICATION);
        $variables = (int) preg_match_all('/\{\{\s*[\w.]+\s*\}\}/u', $body);

        $likely = match (true) {
            $auth !== [] && $marketing === [] && $variables >= 1 && mb_strlen($body) < 300 => 'authentication',
            $marketing !== [] => 'marketing',
            $utility !== [] && $variables >= 1 => 'utility',
            $utility !== [] => 'utility',
            default => 'marketing', // no transaction named: Meta treats generic messages as marketing
        };
        $reasons = [];
        if ($marketing !== []) {
            $reasons[] = 'promotional_words';
        }
        if ($utility === [] && $likely !== 'authentication') {
            $reasons[] = 'no_transaction_named';
        }
        if ($utility !== [] && $variables === 0) {
            $reasons[] = 'no_variable_for_the_transaction';
        }
        $requested = $requested !== null ? strtolower($requested) : null;
        $risk = match (true) {
            $requested === null => $likely === 'marketing' ? 'medium' : 'low',
            $requested === $likely && ($likely !== 'utility' || $reasons === []) => 'low',
            $requested === 'utility' && $likely === 'marketing' => 'high',
            $requested === $likely => 'medium',
            default => 'high',
        };

        return [
            'likely_category' => $likely,
            'requested_category' => $requested,
            'risk' => $risk,
            'marketing_signals' => array_values(array_unique($marketing)),
            'utility_signals' => array_values(array_unique($utility)),
            'reasons' => $reasons,
        ];
    }

    /**
     * @param  list<string>  $phrases
     * @return list<string>
     */
    private static function found(string $normalised, array $phrases): array
    {
        $out = [];
        foreach ($phrases as $phrase) {
            if (str_contains($normalised, ' '.TextNormaliser::normalise($phrase).' ')) {
                $out[] = $phrase;
            }
        }

        return $out;
    }
}
