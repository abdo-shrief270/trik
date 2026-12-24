<?php

declare(strict_types=1);

namespace Modules\Workspaces\Domain;

/**
 * Seller-facing names of the features, in English and Arabic, for the emails the feature notices send (the apps have
 * their own copy in their i18n files). A feature missing here is named by its key in words.
 */
final class FeatureNames
{
    /** @var array<string, array{en: string, ar: string}> */
    public const array NAMES = [
        'inbox' => ['en' => 'Inbox', 'ar' => 'صندوق الرسائل'],
        'orders' => ['en' => 'Orders', 'ar' => 'الطلبات'],
        'contacts' => ['en' => 'Customers', 'ar' => 'العملاء'],
        'billing' => ['en' => 'Billing', 'ar' => 'الفواتير'],
        'whatsapp_onboarding' => ['en' => 'Connect WhatsApp in the app', 'ar' => 'ربط WhatsApp من التطبيق'],
        'media' => ['en' => 'Photos, files and voice notes', 'ar' => 'الصور والملفات والرسائل الصوتية'],
        'interactive_messages' => ['en' => 'Lists and buttons in chat', 'ar' => 'القوائم والأزرار في المحادثة'],
        'commerce' => ['en' => 'Store connection', 'ar' => 'ربط المتجر'],
        'commerce_woocommerce' => ['en' => 'WooCommerce', 'ar' => 'ووكومرس'],
        'commerce_sheets' => ['en' => 'Google Sheets orders', 'ar' => 'طلبات جوجل شيتس'],
        'commerce_custom' => ['en' => 'Custom store API', 'ar' => 'ربط متجر مخصص'],
        'own_meta_app' => ['en' => 'Your own Meta app', 'ar' => 'تطبيق Meta بتاعك'],
        'store_pages' => ['en' => 'Trik inside your store', 'ar' => 'تريك جوه متجرك'],
        'risk' => ['en' => 'Refusal risk score', 'ar' => 'درجة خطر الرفض'],
        'risk_actions' => ['en' => 'Risk actions', 'ar' => 'إجراءات الخطر'],
        'deposits' => ['en' => 'Deposits', 'ar' => 'العربون'],
        'deposit_links' => ['en' => 'Deposit payment links', 'ar' => 'روابط دفع العربون'],
        'confirmation_ladder' => ['en' => 'Reminders and quiet hours', 'ar' => 'التذكيرات وساعات الهدوء'],
        'call_queue' => ['en' => 'Call queue', 'ar' => 'قائمة المكالمات'],
        'order_checks' => ['en' => 'Duplicate and fake order checks', 'ar' => 'فحص الطلبات المكررة والوهمية'],
        'upsell' => ['en' => 'Upsell at confirmation', 'ar' => 'عرض إضافي عند التأكيد'],
        'couriers' => ['en' => 'Couriers', 'ar' => 'شركات الشحن'],
        'payment_links' => ['en' => 'Payment links', 'ar' => 'روابط الدفع'],
        'campaigns' => ['en' => 'Campaigns', 'ar' => 'الحملات'],
        'automations' => ['en' => 'Automations', 'ar' => 'الأتمتة'],
        'chat_commerce' => ['en' => 'Selling in chat', 'ar' => 'البيع في المحادثة'],
        'crm' => ['en' => 'Segments, pipeline and tasks', 'ar' => 'الشرائح والصفقات والمهام'],
        'instagram' => ['en' => 'Instagram', 'ar' => 'إنستجرام'],
        'messenger' => ['en' => 'Messenger', 'ar' => 'ماسنجر'],
        'webchat' => ['en' => 'Website chat', 'ar' => 'محادثة الموقع'],
        'ai_assist' => ['en' => 'AI assistant in the inbox', 'ar' => 'المساعد الذكي في صندوق الرسائل'],
        'ai_agent' => ['en' => 'AI agent', 'ar' => 'المساعد الذكي للعملاء'],
        'reports' => ['en' => 'Message costs and reports', 'ar' => 'تكلفة الرسائل والتقارير'],
        'profit' => ['en' => 'True profit', 'ar' => 'الربح الحقيقي'],
        'ad_spend' => ['en' => 'Ad spend', 'ar' => 'مصاريف الإعلانات'],
        'supervision' => ['en' => 'Team supervision', 'ar' => 'متابعة الفريق'],
        'developer_api' => ['en' => 'Developer platform', 'ar' => 'منصة المطورين'],
        'branches' => ['en' => 'Branches', 'ar' => 'الفروع'],
        'data_requests' => ['en' => 'Customer data requests', 'ar' => 'طلبات بيانات العملاء'],
        'retention' => ['en' => 'Data retention', 'ar' => 'مدة الاحتفاظ بالبيانات'],
        'notifications' => ['en' => 'Notifications', 'ar' => 'الإشعارات'],
        'command_bar' => ['en' => 'Search everything', 'ar' => 'البحث في كل حاجة'],
        'order_exports' => ['en' => 'Orders export', 'ar' => 'تصدير الطلبات'],
        'customer_pages' => ['en' => 'Tracking and payment pages', 'ar' => 'صفحات التتبع والدفع'],
        'gulf' => ['en' => 'Gulf countries', 'ar' => 'دول الخليج'],
    ];

    /** Features an owner can't hide from the team (FLAGS.md: the inbox, orders and confirmation). */
    public const array ALWAYS_SHOWN = ['inbox', 'orders', 'contacts', 'confirmation_ladder'];

    /** @return array{en: string, ar: string} */
    public static function of(string $feature): array
    {
        $words = ucfirst(str_replace('_', ' ', $feature));

        return self::NAMES[$feature] ?? ['en' => $words, 'ar' => $words];
    }
}
