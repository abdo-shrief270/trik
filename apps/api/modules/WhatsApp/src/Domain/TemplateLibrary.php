<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Domain;

/**
 * Ready templates (#53) in Egyptian Arabic, Gulf Arabic and English, for what Trik's flows send. "Use this" copies one
 * into a workspace as a draft (TemplateManager): the seller can change the words, then submit it to WhatsApp.
 *
 * The variables follow what each flow fills in, so a template made from here works with no mapping:
 *  - confirmation (Confirmation engine, LabProvider::APPROVED, the web app's CONFIRMATION_PRESET): {{1}} name, {{2}} order
 *    number, {{3}} amount; quick replies Confirm, Change, Cancel in that order;
 *  - address request (AddressCapture): {{1}} name, {{2}} order number;
 *  - shipping updates (Couriers): picked up, in transit, out for delivery, failed attempt: {{1}} name, {{2}} order number,
 *    {{3}} tracking link; delivered, returned: {{1}} name, {{2}} order number;
 *  - review request (Couriers): {{1}} name, {{2}} order number; quick replies good, okay, bad in that order;
 *  - re-order and abandoned cart (campaigns, marketing): {{1}} name, {{2}} product or store link.
 * Names end with the dialect (`_ar` Egyptian, `_ar_gulf`, `_en`); Meta's language code is `ar` for both Arabics.
 */
final class TemplateLibrary
{
    public const array USE_CASES = ['confirmation', 'address_request', 'shipping_update', 'review_request', 'reorder', 'abandoned_cart'];

    public const array DIALECTS = ['ar_eg', 'ar_gulf', 'en'];

    /**
     * use case => base name, category, variable meanings, then per dialect: body, examples, footer, quick replies.
     *
     * @var array<string, array{use_case: string, category: string, variables: list<string>, text: array<string, array{body: string, examples: list<string>, footer?: string, buttons?: list<string>}>}>
     */
    private const array ENTRIES = [
        'order_confirmation' => [
            'use_case' => 'confirmation', 'category' => 'utility', 'variables' => ['customer_name', 'order_number', 'amount'],
            'text' => [
                'ar_eg' => ['body' => 'أهلاً {{1}} 👋 طلبك رقم {{2}} وصلنا، والمطلوب عند الاستلام {{3}}. تأكد الطلب؟', 'examples' => ['منى', '1048', '950 ج.م'], 'buttons' => ['تأكيد', 'تعديل', 'إلغاء']],
                'ar_gulf' => ['body' => 'هلا {{1}} 👋 وصلنا طلبك رقم {{2}}، والمبلغ عند الاستلام {{3}}. نأكد الطلب؟', 'examples' => ['نورة', '1048', '250 ر.س'], 'buttons' => ['تأكيد', 'تعديل', 'إلغاء']],
                'en' => ['body' => 'Hi {{1}} 👋 We got your order {{2}}. You pay {{3}} on delivery. Shall we confirm it?', 'examples' => ['Mona', '1048', 'EGP 950'], 'buttons' => ['Confirm', 'Change', 'Cancel']],
            ],
        ],
        'address_request' => [
            'use_case' => 'address_request', 'category' => 'utility', 'variables' => ['customer_name', 'order_number'],
            'text' => [
                'ar_eg' => ['body' => 'أهلاً {{1}}، علشان نوصّل طلبك رقم {{2}} من غير تأخير، ابعتلنا العنوان بالتفصيل (المحافظة، المنطقة، الشارع، رقم العمارة والشقة) وأقرب علامة مميزة.', 'examples' => ['منى', '1048']],
                'ar_gulf' => ['body' => 'هلا {{1}}، عشان نوصل طلبك رقم {{2}} بدون تأخير، أرسل لنا العنوان كامل (المدينة، الحي، الشارع، رقم المبنى) وأقرب معلم.', 'examples' => ['نورة', '1048']],
                'en' => ['body' => 'Hi {{1}}, to deliver your order {{2}} without delay, please send us your full address (city, area, street, building and flat number) and a nearby landmark.', 'examples' => ['Mona', '1048']],
            ],
        ],
        'shipping_picked_up' => [
            'use_case' => 'shipping_update', 'category' => 'utility', 'variables' => ['customer_name', 'order_number', 'tracking_link'],
            'text' => [
                'ar_eg' => ['body' => 'أهلاً {{1}}، طلبك رقم {{2}} اتسلّم لشركة الشحن 📦 تقدر تتابعه من هنا: {{3}} شكراً لثقتك.', 'examples' => ['منى', '1048', 'https://track.example.com/1048']],
                'ar_gulf' => ['body' => 'هلا {{1}}، طلبك رقم {{2}} تسلمته شركة الشحن 📦 تقدر تتابعه من هنا: {{3}} شكراً لثقتك.', 'examples' => ['نورة', '1048', 'https://track.example.com/1048']],
                'en' => ['body' => 'Hi {{1}}, your order {{2}} is with the courier now 📦 Track it here: {{3}} Thank you for shopping with us.', 'examples' => ['Mona', '1048', 'https://track.example.com/1048']],
            ],
        ],
        'shipping_in_transit' => [
            'use_case' => 'shipping_update', 'category' => 'utility', 'variables' => ['customer_name', 'order_number', 'tracking_link'],
            'text' => [
                'ar_eg' => ['body' => 'أهلاً {{1}}، طلبك رقم {{2}} في الطريق ليك 🚚 تابعه من هنا: {{3}} وهنبلغك قبل ما يوصل.', 'examples' => ['منى', '1048', 'https://track.example.com/1048']],
                'ar_gulf' => ['body' => 'هلا {{1}}، طلبك رقم {{2}} في الطريق لك 🚚 تابعه من هنا: {{3}} وبنبلغك قبل لا يوصل.', 'examples' => ['نورة', '1048', 'https://track.example.com/1048']],
                'en' => ['body' => 'Hi {{1}}, your order {{2}} is on its way 🚚 Track it here: {{3}} We will let you know before it arrives.', 'examples' => ['Mona', '1048', 'https://track.example.com/1048']],
            ],
        ],
        'shipping_out_for_delivery' => [
            'use_case' => 'shipping_update', 'category' => 'utility', 'variables' => ['customer_name', 'order_number', 'tracking_link'],
            'text' => [
                'ar_eg' => ['body' => 'أهلاً {{1}}، المندوب خرج بطلبك رقم {{2}} النهارده 🛵 خلّي تليفونك جنبك. التتبع: {{3}} شكراً!', 'examples' => ['منى', '1048', 'https://track.example.com/1048']],
                'ar_gulf' => ['body' => 'هلا {{1}}، المندوب طلع بطلبك رقم {{2}} اليوم 🛵 خل جوالك قريب منك. التتبع: {{3}} شكراً!', 'examples' => ['نورة', '1048', 'https://track.example.com/1048']],
                'en' => ['body' => 'Hi {{1}}, your order {{2}} is out for delivery today 🛵 Please keep your phone close. Tracking: {{3}} Thank you!', 'examples' => ['Mona', '1048', 'https://track.example.com/1048']],
            ],
        ],
        'shipping_failed_attempt' => [
            'use_case' => 'shipping_update', 'category' => 'utility', 'variables' => ['customer_name', 'order_number', 'tracking_link'],
            'text' => [
                'ar_eg' => ['body' => 'أهلاً {{1}}، المندوب ما قدرش يوصلك النهارده بطلبك رقم {{2}}. رد علينا بالوقت المناسب ليك، أو تابع من هنا: {{3}} شكراً.', 'examples' => ['منى', '1048', 'https://track.example.com/1048']],
                'ar_gulf' => ['body' => 'هلا {{1}}، المندوب ما قدر يوصل لك اليوم بطلبك رقم {{2}}. رد علينا بالوقت المناسب لك، أو تابع من هنا: {{3}} شكراً.', 'examples' => ['نورة', '1048', 'https://track.example.com/1048']],
                'en' => ['body' => 'Hi {{1}}, the courier could not reach you today with your order {{2}}. Reply with a good time for you, or follow it here: {{3}} Thank you.', 'examples' => ['Mona', '1048', 'https://track.example.com/1048']],
            ],
        ],
        'shipping_delivered' => [
            'use_case' => 'shipping_update', 'category' => 'utility', 'variables' => ['customer_name', 'order_number'],
            'text' => [
                'ar_eg' => ['body' => 'أهلاً {{1}}، طلبك رقم {{2}} اتسلّم ✅ نتمنى يعجبك، ولو محتاج أي حاجة إحنا هنا.', 'examples' => ['منى', '1048']],
                'ar_gulf' => ['body' => 'هلا {{1}}، طلبك رقم {{2}} تم تسليمه ✅ نتمنى يعجبك، وإذا احتجت أي شي حنا موجودين.', 'examples' => ['نورة', '1048']],
                'en' => ['body' => 'Hi {{1}}, your order {{2}} was delivered ✅ We hope you love it. If you need anything, we are here.', 'examples' => ['Mona', '1048']],
            ],
        ],
        'shipping_returned' => [
            'use_case' => 'shipping_update', 'category' => 'utility', 'variables' => ['customer_name', 'order_number'],
            'text' => [
                'ar_eg' => ['body' => 'أهلاً {{1}}، طلبك رقم {{2}} رجع لينا. لو لسه عايزه رد علينا ونرتب معاك ميعاد توصيل جديد.', 'examples' => ['منى', '1048']],
                'ar_gulf' => ['body' => 'هلا {{1}}، طلبك رقم {{2}} رجع لنا. إذا لسا تبيه رد علينا ونرتب معك موعد توصيل جديد.', 'examples' => ['نورة', '1048']],
                'en' => ['body' => 'Hi {{1}}, your order {{2}} came back to us. If you still want it, reply and we will set a new delivery time with you.', 'examples' => ['Mona', '1048']],
            ],
        ],
        'review_request' => [
            'use_case' => 'review_request', 'category' => 'utility', 'variables' => ['customer_name', 'order_number'],
            'text' => [
                'ar_eg' => ['body' => 'أهلاً {{1}}، إيه رأيك في طلبك رقم {{2}}؟ رأيك بيفرق معانا 🙏', 'examples' => ['منى', '1048'], 'buttons' => ['ممتاز', 'كويس', 'مش راضي']],
                'ar_gulf' => ['body' => 'هلا {{1}}، وش رأيك بطلبك رقم {{2}}؟ رأيك يهمنا 🙏', 'examples' => ['نورة', '1048'], 'buttons' => ['ممتاز', 'زين', 'غير راضي']],
                'en' => ['body' => 'Hi {{1}}, how was your order {{2}}? Your opinion matters to us 🙏', 'examples' => ['Mona', '1048'], 'buttons' => ['Great', 'Okay', 'Not happy']],
            ],
        ],
        'reorder_reminder' => [
            'use_case' => 'reorder', 'category' => 'marketing', 'variables' => ['customer_name', 'store_link'],
            'text' => [
                'ar_eg' => ['body' => 'أهلاً {{1}} 👋 وحشتنا! لو حابب تطلب تاني نفس طلبك أو تشوف الجديد، اتفضل من هنا: {{2}} ودايماً تحت أمرك.', 'examples' => ['منى', 'https://shop.example.com'], 'footer' => 'ابعت STOP لو مش عايز رسايل العروض', 'buttons' => ['اطلب تاني']],
                'ar_gulf' => ['body' => 'هلا {{1}} 👋 اشتقنا لك! إذا تبي تطلب نفس طلبك مرة ثانية أو تشوف الجديد، تفضل من هنا: {{2}} وبالخدمة دايم.', 'examples' => ['نورة', 'https://shop.example.com'], 'footer' => 'أرسل STOP لإيقاف رسائل العروض', 'buttons' => ['أطلب مرة ثانية']],
                'en' => ['body' => 'Hi {{1}} 👋 We miss you! To order your favourites again or see what is new, tap here: {{2}} We are always happy to help.', 'examples' => ['Mona', 'https://shop.example.com'], 'footer' => 'Reply STOP to stop offers', 'buttons' => ['Order again']],
            ],
        ],
        'abandoned_cart' => [
            'use_case' => 'abandoned_cart', 'category' => 'marketing', 'variables' => ['customer_name', 'cart_link'],
            'text' => [
                'ar_eg' => ['body' => 'أهلاً {{1}}، سبت حاجات حلوة في السلة 🛒 كمّل طلبك من هنا قبل ما الكمية تخلص: {{2}} ولو عندك أي سؤال رد علينا.', 'examples' => ['منى', 'https://shop.example.com/cart/abc'], 'footer' => 'ابعت STOP لو مش عايز رسايل العروض'],
                'ar_gulf' => ['body' => 'هلا {{1}}، تركت أشياء حلوة في السلة 🛒 كمل طلبك من هنا قبل لا تخلص الكمية: {{2}} وإذا عندك أي سؤال رد علينا.', 'examples' => ['نورة', 'https://shop.example.com/cart/abc'], 'footer' => 'أرسل STOP لإيقاف رسائل العروض'],
                'en' => ['body' => 'Hi {{1}}, you left some good things in your cart 🛒 Finish your order here before they sell out: {{2}} Any questions? Just reply.', 'examples' => ['Mona', 'https://shop.example.com/cart/abc'], 'footer' => 'Reply STOP to stop offers'],
            ],
        ],
    ];

    /**
     * Every entry, optionally of one use case or dialect, in catalogue order.
     *
     * @return list<array{key: string, use_case: string, dialect: string, name: string, language: string, category: string, variables: list<string>, body: string, examples: list<string>, footer: string|null, buttons: list<string>}>
     */
    public static function all(?string $useCase = null, ?string $dialect = null): array
    {
        $out = [];
        foreach (self::ENTRIES as $base => $entry) {
            if ($useCase !== null && $entry['use_case'] !== $useCase) {
                continue;
            }
            foreach ($entry['text'] as $d => $text) {
                if ($dialect !== null && $d !== $dialect) {
                    continue;
                }
                $out[] = [
                    'key' => $base.'.'.$d,
                    'use_case' => $entry['use_case'],
                    'dialect' => $d,
                    'name' => $base.match ($d) {
                        'ar_eg' => '_ar', 'ar_gulf' => '_ar_gulf', default => '_en'
                    },
                    'language' => $d === 'en' ? 'en' : 'ar',
                    'category' => $entry['category'],
                    'variables' => $entry['variables'],
                    'body' => $text['body'],
                    'examples' => $text['examples'],
                    'footer' => $text['footer'] ?? null,
                    'buttons' => $text['buttons'] ?? [],
                ];
            }
        }

        return $out;
    }

    /** @return array{key: string, use_case: string, dialect: string, name: string, language: string, category: string, variables: list<string>, body: string, examples: list<string>, footer: string|null, buttons: list<string>}|null */
    public static function find(string $key): ?array
    {
        foreach (self::all() as $entry) {
            if ($entry['key'] === $key) {
                return $entry;
            }
        }

        return null;
    }
}
