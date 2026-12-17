<?php

declare(strict_types=1);

namespace Modules\Automations\Domain;

/**
 * Ready automations (#130, #131, #200, #240) a workspace installs as a draft, edits and publishes. Free-form texts carry
 * Arabic (Egyptian) and English; template steps use the template library's names (WhatsApp's TemplateLibrary: create the
 * template from the library first, then publish), in the language picked at install. Nothing is sent until the seller
 * publishes; every recipe installs as a draft.
 */
final class RecipeLibrary
{
    /**
     * @var array<string, array{category: string, name: array{ar: string, en: string}, description: array{ar: string, en: string}, templates: list<string>, definition: array<string, mixed>}>
     */
    private const array RECIPES = [
        'confirmation_follow_up' => [
            'category' => 'orders',
            'name' => ['ar' => 'شكر بعد تأكيد الطلب', 'en' => 'Thank-you after confirmation'],
            'description' => ['ar' => 'رسالة شكر للعميل أول ما يأكد طلبه، فيها رقم الطلب.', 'en' => 'Thanks the customer as soon as they confirm, with the order number.'],
            'templates' => [],
            'definition' => [
                'trigger' => ['type' => 'order_confirmed'],
                'settings' => ['purpose' => 'utility'],
                'steps' => [
                    ['id' => 'thanks', 'type' => 'send_text', 'text' => [
                        'ar' => 'شكراً {{contact.first_name}} 🙏 طلبك رقم {{order.number}} اتأكد وبنجهزه للشحن. هنبعتلك رابط التتبع أول ما يخرج.',
                        'en' => 'Thank you {{contact.first_name}} 🙏 Your order {{order.number}} is confirmed and being prepared. We will send the tracking link as soon as it ships.',
                    ]],
                ],
            ],
        ],
        'abandoned_cart' => [
            'category' => 'marketing',
            'name' => ['ar' => 'تذكير السلة المتروكة', 'en' => 'Abandoned cart reminder'],
            'description' => ['ar' => 'بعد ساعة من ترك السلة: تذكير برابط إكمال الطلب، ويقف لو العميل طلب.', 'en' => 'One hour after a cart is left: a reminder with its link; stops if the customer orders.'],
            'templates' => ['abandoned_cart'],
            'definition' => [
                'trigger' => ['type' => 'cart_abandoned', 'after_minutes' => 60],
                'exit' => ['on_order' => true],
                'settings' => ['purpose' => 'marketing', 'once_per_contact' => false, 'cooldown_minutes' => 1440],
                'steps' => [
                    ['id' => 'remind', 'type' => 'send_template', 'template' => ['name' => 'abandoned_cart', 'language' => '', 'params' => ['{{contact.first_name}}', '{{cart.url}}']]],
                ],
            ],
        ],
        'shipping_updates' => [
            'category' => 'orders',
            'name' => ['ar' => 'تحديث الشحن', 'en' => 'Shipping update'],
            'description' => ['ar' => 'لما الطلب يتشحن: رسالة برقم الطلب ورابط التتبع.', 'en' => 'When an order ships: a message with the order number and the tracking link.'],
            'templates' => ['shipping_picked_up'],
            'definition' => [
                'trigger' => ['type' => 'order_shipped'],
                'settings' => ['purpose' => 'utility'],
                'steps' => [
                    ['id' => 'shipped', 'type' => 'send_template', 'template' => ['name' => 'shipping_picked_up', 'language' => '', 'params' => ['{{contact.first_name}}', '{{order.number}}', '{{order.tracking_url}}']]],
                ],
            ],
        ],
        'review_request' => [
            'category' => 'orders',
            'name' => ['ar' => 'طلب تقييم', 'en' => 'Review request'],
            'description' => ['ar' => 'بعد التسليم بـ ٣ أيام: نسأل العميل عن رأيه.', 'en' => 'Three days after delivery: ask the customer what they thought.'],
            'templates' => ['review_request'],
            'definition' => [
                'trigger' => ['type' => 'order_delivered'],
                'settings' => ['purpose' => 'utility'],
                'steps' => [
                    ['id' => 'wait', 'type' => 'wait', 'minutes' => 4320],
                    ['id' => 'ask', 'type' => 'send_template', 'template' => ['name' => 'review_request', 'language' => '', 'params' => ['{{contact.first_name}}', '{{order.number}}']]],
                ],
            ],
        ],
        'reorder' => [
            'category' => 'marketing',
            'name' => ['ar' => 'تذكير بإعادة الطلب', 'en' => 'Re-order reminder'],
            'description' => ['ar' => 'بعد التسليم بـ ٣٠ يوم: تذكير بالطلب تاني (للمنتجات اللي بتخلص). غيّر رابط المتجر قبل النشر.', 'en' => '30 days after delivery: a reminder to order again (for products that run out). Put your store link in before publishing.'],
            'templates' => ['reorder_reminder'],
            'definition' => [
                'trigger' => ['type' => 'order_delivered'],
                'exit' => ['on_order' => true],
                'settings' => ['purpose' => 'marketing'],
                'steps' => [
                    ['id' => 'wait', 'type' => 'wait', 'minutes' => 43200],
                    ['id' => 'remind', 'type' => 'send_template', 'template' => ['name' => 'reorder_reminder', 'language' => '', 'params' => ['{{contact.first_name}}', 'https://example.com']]],
                ],
            ],
        ],
        'welcome' => [
            'category' => 'conversations',
            'name' => ['ar' => 'رسالة ترحيب', 'en' => 'Welcome message'],
            'description' => ['ar' => 'أول رسالة من عميل جديد: ترحيب وسؤال إزاي نساعده.', 'en' => 'A new customer\'s first message: a welcome and how we can help.'],
            'templates' => [],
            'definition' => [
                'trigger' => ['type' => 'message_received', 'new_conversation_only' => true],
                'settings' => ['purpose' => 'utility', 'once_per_contact' => true],
                'steps' => [
                    ['id' => 'welcome', 'type' => 'send_text', 'text' => [
                        'ar' => 'أهلاً {{contact.first_name}} 👋 نورتنا! قولنا محتاج إيه وهنرد عليك في أسرع وقت.',
                        'en' => 'Hi {{contact.first_name}} 👋 Welcome! Tell us what you need and we will get back to you shortly.',
                    ]],
                ],
            ],
        ],
        'after_hours' => [
            'category' => 'conversations',
            'name' => ['ar' => 'رد خارج مواعيد العمل', 'en' => 'After-hours reply'],
            'description' => ['ar' => 'لو العميل كتب وإحنا قافلين: نقوله هنرد أول ما نفتح (مرة كل ١٢ ساعة).', 'en' => 'A customer writes while you are closed: tell them you will answer when you open (once per 12 hours).'],
            'templates' => [],
            'definition' => [
                'trigger' => ['type' => 'message_received'],
                'conditions' => [['field' => 'time.business_hours', 'op' => 'is', 'value' => false]],
                'settings' => ['purpose' => 'utility', 'cooldown_minutes' => 720],
                'steps' => [
                    ['id' => 'closed', 'type' => 'send_text', 'text' => [
                        'ar' => 'شكراً لرسالتك 🙏 إحنا برّه مواعيد العمل دلوقتي، وهنرد عليك أول ما نفتح.',
                        'en' => 'Thanks for your message 🙏 We are closed right now and will answer as soon as we open.',
                    ]],
                ],
            ],
        ],
        'faq_price' => [
            'category' => 'faq',
            'name' => ['ar' => 'سؤال: السعر', 'en' => 'FAQ: price'],
            'description' => ['ar' => 'لما العميل يسأل عن السعر: رد جاهز (اكتب أسعارك قبل النشر).', 'en' => 'A customer asks the price: a ready answer (write your prices before publishing).'],
            'templates' => [],
            'definition' => [
                'trigger' => ['type' => 'keyword', 'match' => 'word', 'keywords' => ['السعر', 'سعر', 'بكام', 'كام سعره', 'price', 'how much', 'cost']],
                'settings' => ['purpose' => 'utility', 'cooldown_minutes' => 60],
                'steps' => [
                    ['id' => 'answer', 'type' => 'send_text', 'text' => [
                        'ar' => 'أهلاً {{contact.first_name}}، الأسعار كلها موجودة على صفحة كل منتج. ابعتلنا اسم المنتج أو صورته ونقولك سعره على طول.',
                        'en' => 'Hi {{contact.first_name}}, every product page shows its price. Send us the product name or a photo and we will tell you right away.',
                    ]],
                ],
            ],
        ],
        'faq_delivery' => [
            'category' => 'faq',
            'name' => ['ar' => 'سؤال: مدة التوصيل', 'en' => 'FAQ: delivery time'],
            'description' => ['ar' => 'لما العميل يسأل الطلب هيوصل امتى.', 'en' => 'A customer asks when the order will arrive.'],
            'templates' => [],
            'definition' => [
                'trigger' => ['type' => 'keyword', 'match' => 'word', 'keywords' => ['التوصيل', 'توصيل', 'الشحن', 'شحن', 'هيوصل امتي', 'امتي يوصل', 'delivery', 'shipping', 'when will it arrive']],
                'settings' => ['purpose' => 'utility', 'cooldown_minutes' => 60],
                'steps' => [
                    ['id' => 'answer', 'type' => 'send_text', 'text' => [
                        'ar' => 'التوصيل بياخد من ٢ لـ ٥ أيام عمل حسب المحافظة، والدفع عند الاستلام متاح. لو عندك طلب ابعتلنا رقمه ونتابعه معاك.',
                        'en' => 'Delivery takes 2 to 5 working days depending on the city, and cash on delivery is available. If you have an order, send us its number and we will check it.',
                    ]],
                ],
            ],
        ],
        'faq_returns' => [
            'category' => 'faq',
            'name' => ['ar' => 'سؤال: الاسترجاع والاستبدال', 'en' => 'FAQ: returns and exchanges'],
            'description' => ['ar' => 'لما العميل يسأل عن سياسة الاسترجاع (عدّل المدة حسب سياستك).', 'en' => 'A customer asks about returns (edit the period to your policy).'],
            'templates' => [],
            'definition' => [
                'trigger' => ['type' => 'keyword', 'match' => 'word', 'keywords' => ['استرجاع', 'الاسترجاع', 'استبدال', 'الاستبدال', 'ارجاع', 'return', 'refund', 'exchange']],
                'settings' => ['purpose' => 'utility', 'cooldown_minutes' => 60],
                'steps' => [
                    ['id' => 'answer', 'type' => 'send_text', 'text' => [
                        'ar' => 'تقدر تسترجع أو تستبدل خلال ١٤ يوم من الاستلام لو المنتج بحالته. ابعتلنا رقم الطلب وسبب الاسترجاع وهنرتب معاك.',
                        'en' => 'You can return or exchange within 14 days of delivery if the product is unused. Send us the order number and the reason and we will arrange it.',
                    ]],
                ],
            ],
        ],
    ];

    /** @return list<array{key: string, category: string, name: array{ar: string, en: string}, description: array{ar: string, en: string}, trigger: string, templates: list<string>}> */
    public static function all(): array
    {
        $out = [];
        foreach (self::RECIPES as $key => $r) {
            $out[] = ['key' => $key, 'category' => $r['category'], 'name' => $r['name'], 'description' => $r['description'],
                'trigger' => (string) $r['definition']['trigger']['type'], 'templates' => $r['templates']];
        }

        return $out;
    }

    public static function exists(string $key): bool
    {
        return isset(self::RECIPES[$key]);
    }

    /**
     * The recipe's definition for a workspace: template steps take the library's name in that language
     * (`abandoned_cart_ar`, language `ar`; `abandoned_cart_en`, `en`).
     *
     * @return array{name: string, description: string, definition: array<string, mixed>}|null
     */
    public static function install(string $key, string $language): ?array
    {
        $recipe = self::RECIPES[$key] ?? null;
        if ($recipe === null) {
            return null;
        }
        $language = $language === 'en' ? 'en' : 'ar';
        $definition = $recipe['definition'];
        $steps = [];
        foreach ($definition['steps'] as $step) {
            if ($step['type'] === 'send_template' && isset($step['template'])) {
                $step['template']['name'] = $step['template']['name'].'_'.$language;
                $step['template']['language'] = $language;
            }
            $steps[] = $step;
        }
        $definition['steps'] = $steps;

        return ['name' => $recipe['name'][$language], 'description' => $recipe['description'][$language], 'definition' => $definition];
    }
}
