<?php

declare(strict_types=1);

namespace Modules\Workspaces\Domain;

/**
 * Every action written to the workspace audit log (#87), with its name in Arabic and English for the audit screen and
 * its filter. AuditActionsTest checks that each action the code writes is listed here: add new ones in both places.
 */
final class AuditActions
{
    /** @var array<string, array{ar: string, en: string}> */
    private const array LABELS = [
        'workspace.created' => ['ar' => 'إنشاء مساحة العمل', 'en' => 'Workspace created'],
        'workspace.settings_changed' => ['ar' => 'تغيير إعدادات مساحة العمل', 'en' => 'Workspace settings changed'],
        'workspace.transferred' => ['ar' => 'نقل مساحة العمل لمؤسسة أخرى', 'en' => 'Workspace moved to another organization'],
        'workspace.feature_hidden' => ['ar' => 'إخفاء ميزة عن الفريق', 'en' => 'Feature hidden from the team'],
        'workspace.feature_shown' => ['ar' => 'إظهار ميزة للفريق', 'en' => 'Feature shown to the team'],
        'member.invited' => ['ar' => 'دعوة عضو', 'en' => 'Member invited'],
        'member.reinvited' => ['ar' => 'إعادة دعوة عضو', 'en' => 'Member invited again'],
        'member.invitation_revoked' => ['ar' => 'سحب دعوة', 'en' => 'Invitation withdrawn'],
        'member.joined' => ['ar' => 'انضمام عضو', 'en' => 'Member joined'],
        'member.added' => ['ar' => 'إضافة عضو', 'en' => 'Member added'],
        'member.role_changed' => ['ar' => 'تغيير دور عضو', 'en' => 'Member role changed'],
        'member.removed' => ['ar' => 'إزالة عضو', 'en' => 'Member removed'],
        'member.left' => ['ar' => 'مغادرة عضو', 'en' => 'Member left'],
        'role.created' => ['ar' => 'إنشاء دور', 'en' => 'Role created'],
        'role.updated' => ['ar' => 'تعديل دور', 'en' => 'Role changed'],
        'role.deleted' => ['ar' => 'حذف دور', 'en' => 'Role deleted'],
        'team.created' => ['ar' => 'إنشاء فريق', 'en' => 'Team created'],
        'team.updated' => ['ar' => 'تعديل فريق', 'en' => 'Team changed'],
        'team.deleted' => ['ar' => 'حذف فريق', 'en' => 'Team deleted'],
        'team.settings_changed' => ['ar' => 'تغيير مواعيد العمل وقواعد المحادثات', 'en' => 'Working hours and inbox rules changed'],
        'branch.created' => ['ar' => 'إضافة فرع', 'en' => 'Branch added'],
        'branch.updated' => ['ar' => 'تعديل فرع', 'en' => 'Branch changed'],
        'branch.deleted' => ['ar' => 'حذف فرع', 'en' => 'Branch deleted'],
        'team.agent_changed' => ['ar' => 'تغيير حالة أو سعة موظف', 'en' => "Agent's status or capacity changed"],
        // supervision (WP27)
        'team.conversation_taken_over' => ['ar' => 'مشرف تولّى محادثة', 'en' => 'Supervisor took over a conversation'],
        'team.conversation_reassigned' => ['ar' => 'مشرف حوّل محادثة', 'en' => 'Supervisor reassigned a conversation'],
        'team.coaching_note_created' => ['ar' => 'ملاحظة توجيه لموظف', 'en' => 'Coaching note written'],
        'team.coaching_note_deleted' => ['ar' => 'حذف ملاحظة توجيه', 'en' => 'Coaching note deleted'],
        'team.quality_checklist_created' => ['ar' => 'إنشاء قائمة تقييم الجودة', 'en' => 'Quality checklist created'],
        'team.quality_checklist_updated' => ['ar' => 'تعديل قائمة تقييم الجودة', 'en' => 'Quality checklist changed'],
        'team.quality_review_created' => ['ar' => 'تقييم جودة محادثة', 'en' => 'Conversation quality reviewed'],
        'team.target_set' => ['ar' => 'تحديد هدف شهري لموظف', 'en' => "Agent's monthly target set"],
        'orders.bulk_confirm' => ['ar' => 'تأكيد طلبات بالجملة', 'en' => 'Orders confirmed in bulk'],
        'orders.bulk_cancel' => ['ar' => 'إلغاء طلبات بالجملة', 'en' => 'Orders cancelled in bulk'],
        'orders.bulk_remind' => ['ar' => 'تذكير طلبات بالجملة', 'en' => 'Order reminders sent in bulk'],
        // the confirmation power-ups (#190–#193)
        'orders.call_dialled' => ['ar' => 'اتصال برقم مخفي من طابور المكالمات', 'en' => 'Hidden number dialled from the call queue'],
        'orders.hold_released' => ['ar' => 'فك إيقاف طلب', 'en' => 'Order hold released'],
        'orders.deposit_received' => ['ar' => 'تسجيل وصول عربون', 'en' => 'Deposit recorded as received'],
        'orders.deposit_waived' => ['ar' => 'إلغاء عربون', 'en' => 'Deposit waived'],
        'inbox.note_edited' => ['ar' => 'تعديل ملاحظة داخلية', 'en' => 'Internal note edited'],
        'inbox.note_deleted' => ['ar' => 'حذف ملاحظة داخلية', 'en' => 'Internal note deleted'],
        'inbox.quick_reply_created' => ['ar' => 'إضافة رد سريع للفريق', 'en' => 'Team quick reply added'],
        'inbox.quick_reply_updated' => ['ar' => 'تعديل رد سريع للفريق', 'en' => 'Team quick reply changed'],
        'inbox.quick_reply_deleted' => ['ar' => 'حذف رد سريع للفريق', 'en' => 'Team quick reply deleted'],
        'inbox.tag_created' => ['ar' => 'إضافة وسم', 'en' => 'Tag added'],
        'inbox.tag_updated' => ['ar' => 'تعديل وسم', 'en' => 'Tag changed'],
        'inbox.tag_deleted' => ['ar' => 'حذف وسم', 'en' => 'Tag deleted'],
        'inbox.bulk_assign' => ['ar' => 'إسناد محادثات بالجملة', 'en' => 'Conversations assigned in bulk'],
        'inbox.bulk_close' => ['ar' => 'إغلاق محادثات بالجملة', 'en' => 'Conversations closed in bulk'],
        'inbox.bulk_reopen' => ['ar' => 'إعادة فتح محادثات بالجملة', 'en' => 'Conversations reopened in bulk'],
        'inbox.bulk_tag' => ['ar' => 'وسم محادثات بالجملة', 'en' => 'Conversations tagged in bulk'],
        'inbox.bulk_untag' => ['ar' => 'إزالة وسم من محادثات بالجملة', 'en' => 'Tags removed in bulk'],
        'inbox.bulk_snooze' => ['ar' => 'تأجيل محادثات بالجملة', 'en' => 'Conversations snoozed in bulk'],
        'inbox.bulk_unsnooze' => ['ar' => 'إلغاء تأجيل محادثات بالجملة', 'en' => 'Conversations woken in bulk'],
        'inbox.bulk_priority' => ['ar' => 'تغيير أولوية محادثات بالجملة', 'en' => 'Priority changed in bulk'],
        'chat_link.created' => ['ar' => 'إنشاء رابط محادثة', 'en' => 'Chat link created'],
        'chat_link.updated' => ['ar' => 'تعديل رابط محادثة', 'en' => 'Chat link changed'],
        'chat_link.deleted' => ['ar' => 'حذف رابط محادثة', 'en' => 'Chat link deleted'],
        // more channels (WP26)
        'channels.account_connected' => ['ar' => 'ربط صفحة أو حساب إنستجرام', 'en' => 'Page or Instagram account connected'],
        'channels.account_disconnected' => ['ar' => 'فصل صفحة أو حساب أو شات الموقع', 'en' => 'Channel account disconnected'],
        'channels.webchat_created' => ['ar' => 'إنشاء شات الموقع', 'en' => 'Website chat created'],
        'channels.webchat_updated' => ['ar' => 'تعديل شات الموقع', 'en' => 'Website chat changed'],
        'channels.identity_linked' => ['ar' => 'ربط شخص بعميل', 'en' => 'Person linked to a customer'],
        'channels.identity_unlinked' => ['ar' => 'فك ربط شخص بعميل', 'en' => 'Person unlinked from a customer'],
        'channels.comment_rule_created' => ['ar' => 'إنشاء قاعدة رد على التعليقات', 'en' => 'Comment rule created'],
        'channels.comment_rule_updated' => ['ar' => 'تعديل قاعدة رد على التعليقات', 'en' => 'Comment rule changed'],
        'channels.comment_rule_deleted' => ['ar' => 'حذف قاعدة رد على التعليقات', 'en' => 'Comment rule deleted'],
        'website_button.saved' => ['ar' => 'حفظ زر الموقع', 'en' => 'Website button saved'],
        'developer.key_created' => ['ar' => 'إنشاء مفتاح API', 'en' => 'API key created'],
        'developer.key_updated' => ['ar' => 'تعديل مفتاح API', 'en' => 'API key changed'],
        'developer.key_rotated' => ['ar' => 'استبدال مفتاح API', 'en' => 'API key replaced'],
        'developer.key_revoked' => ['ar' => 'إلغاء مفتاح API', 'en' => 'API key revoked'],
        'developer.webhook_created' => ['ar' => 'إضافة webhook', 'en' => 'Webhook added'],
        'developer.webhook_updated' => ['ar' => 'تعديل webhook', 'en' => 'Webhook changed'],
        'developer.webhook_deleted' => ['ar' => 'حذف webhook', 'en' => 'Webhook deleted'],
        'developer.webhook_secret_rotated' => ['ar' => 'سر توقيع جديد لـ webhook', 'en' => 'Webhook signing secret replaced'],
        'developer.webhook_disabled' => ['ar' => 'إيقاف webhook بعد فشل متكرر', 'en' => 'Webhook switched off after failures'],
        'automation.created' => ['ar' => 'إنشاء أتمتة', 'en' => 'Automation created'],
        'automation.updated' => ['ar' => 'تعديل أتمتة', 'en' => 'Automation changed'],
        'automation.published' => ['ar' => 'نشر أتمتة', 'en' => 'Automation published'],
        'automation.restored' => ['ar' => 'رجوع لنسخة سابقة من أتمتة', 'en' => 'Automation version restored'],
        'automation.paused' => ['ar' => 'إيقاف أتمتة مؤقتاً', 'en' => 'Automation paused'],
        'automation.resumed' => ['ar' => 'تشغيل أتمتة', 'en' => 'Automation resumed'],
        'automation.archived' => ['ar' => 'أرشفة أتمتة', 'en' => 'Automation archived'],
        'automation.message_cap_reached' => ['ar' => 'أتمتة وصلت للحد الأقصى من الرسائل في التشغيل', 'en' => 'Automation stopped at its message limit'],
        'couriers.account_connected' => ['ar' => 'ربط حساب شركة شحن', 'en' => 'Courier account connected'],
        'couriers.account_updated' => ['ar' => 'تعديل حساب شركة شحن', 'en' => 'Courier account changed'],
        'couriers.account_disconnected' => ['ar' => 'فصل حساب شركة شحن', 'en' => 'Courier account disconnected'],
        'couriers.handoff_started' => ['ar' => 'تسليم طلبات لشركة الشحن', 'en' => 'Orders handed to a courier'],
        'couriers.settlement_imported' => ['ar' => 'استيراد تسوية شركة الشحن', 'en' => 'Courier settlement imported'],
        'couriers.suggestion_overridden' => ['ar' => 'اختيار شركة شحن غير المقترحة', 'en' => 'Suggested courier overridden'],
        'couriers.return_approved' => ['ar' => 'الموافقة على مرتجع', 'en' => 'Return approved'],
        'couriers.return_rejected' => ['ar' => 'رفض مرتجع', 'en' => 'Return rejected'],
        'couriers.return_resolved' => ['ar' => 'إنهاء مرتجع', 'en' => 'Return resolved'],
        'payments.account_connected' => ['ar' => 'ربط حساب بوابة دفع', 'en' => 'Payment gateway account connected'],
        'payments.account_updated' => ['ar' => 'تعديل حساب بوابة دفع', 'en' => 'Payment gateway account changed'],
        'payments.account_disconnected' => ['ar' => 'فصل حساب بوابة دفع', 'en' => 'Payment gateway account disconnected'],
        'payments.link_created' => ['ar' => 'إنشاء لينك دفع', 'en' => 'Payment link created'],
        'payments.link_refunded' => ['ar' => 'استرداد دفعة', 'en' => 'Payment refunded'],
        'campaign.created' => ['ar' => 'إنشاء حملة', 'en' => 'Campaign created'],
        'campaign.updated' => ['ar' => 'تعديل حملة', 'en' => 'Campaign changed'],
        'campaign.scheduled' => ['ar' => 'جدولة حملة', 'en' => 'Campaign scheduled'],
        'campaign.started' => ['ar' => 'بدء إرسال حملة', 'en' => 'Campaign started sending'],
        'campaign.deferred' => ['ar' => 'تأجيل حملة', 'en' => 'Campaign deferred'],
        'campaign.completed' => ['ar' => 'اكتمال حملة', 'en' => 'Campaign completed'],
        'campaign.cancelled' => ['ar' => 'إلغاء حملة', 'en' => 'Campaign cancelled'],
        'campaign.failed' => ['ar' => 'فشل حملة', 'en' => 'Campaign failed'],
        'campaign.part_started' => ['ar' => 'بدء جزء من حملة', 'en' => 'Campaign part started'],
        'campaign.part_deferred' => ['ar' => 'تأجيل جزء من حملة للغد', 'en' => 'Campaign part moved to the next day'],
        'campaign.remaining_cancelled' => ['ar' => 'إلغاء باقي أجزاء حملة', 'en' => 'Remaining campaign parts cancelled'],
        'campaign.remaining_stopped' => ['ar' => 'توقف باقي أجزاء حملة', 'en' => 'Remaining campaign parts stopped'],
        'message_costs.budget_updated' => ['ar' => 'تعديل ميزانية الرسائل', 'en' => 'Message budget changed'],
        'ai.settings_updated' => ['ar' => 'تعديل إعدادات الذكاء الاصطناعي', 'en' => 'AI settings changed'],
        'ai.answer_reviewed' => ['ar' => 'مراجعة رد للمساعد الذكي', 'en' => 'AI answer reviewed'],
        'compliance.request_received' => ['ar' => 'استلام طلب خصوصية', 'en' => 'Privacy request received'],
        'compliance.data_exported' => ['ar' => 'تجهيز بيانات عميل', 'en' => "Customer's data exported"],
        'compliance.data_redacted' => ['ar' => 'مسح بيانات عميل', 'en' => "Customer's data erased"],
        'compliance.export_downloaded' => ['ar' => 'تنزيل بيانات عميل', 'en' => "Customer's data downloaded"],
        'compliance.retention_changed' => ['ar' => 'تغيير مدة الاحتفاظ بالبيانات', 'en' => 'Retention settings changed'],
        'support_access.requested' => ['ar' => 'طلب دخول الدعم', 'en' => 'Support access requested'],
        'support_access.granted' => ['ar' => 'السماح بدخول الدعم', 'en' => 'Support access granted'],
        'support_access.revoked' => ['ar' => 'إلغاء دخول الدعم', 'en' => 'Support access revoked'],
        'billing.plan_chosen' => ['ar' => 'اختيار خطة الاشتراك', 'en' => 'Plan chosen'],
        'billing.cancelled' => ['ar' => 'إلغاء الاشتراك', 'en' => 'Subscription cancelled'],
        'billing.resumed' => ['ar' => 'استئناف الاشتراك', 'en' => 'Subscription resumed'],
        'billing.overage_changed' => ['ar' => 'تغيير إعداد الطلبات الزائدة عن الباقة', 'en' => 'Extra orders setting changed'],
        'billing.currency_changed' => ['ar' => 'عملة الفوترة اتغيرت مع تغيير الدولة', 'en' => 'Billing currency changed with the country'],
        'billing.currency_kept' => ['ar' => 'عملة الفوترة ما اتغيرتش مع تغيير الدولة', 'en' => 'Billing currency kept after a country change'],
        'billing.pending_change_kept' => ['ar' => 'التجديد على نفس الباقة: الباقة المطلوبة مش متاحة بعملة الفوترة', 'en' => 'Renewed on the same plan: the chosen plan is not sold in the billing currency'],
        'whatsapp.number_connected' => ['ar' => 'ربط رقم WhatsApp', 'en' => 'WhatsApp number connected'],
        'whatsapp.onboarding_failed' => ['ar' => 'تعذر ربط رقم WhatsApp', 'en' => 'WhatsApp number connection failed'],
        'whatsapp.number_updated' => ['ar' => 'تعديل إعدادات رقم WhatsApp', 'en' => 'WhatsApp number settings changed'],
        'whatsapp.test_number_created' => ['ar' => 'إنشاء رقم التجربة', 'en' => 'Test number created'],
        'whatsapp.template_submitted' => ['ar' => 'إرسال قالب رسالة للمراجعة', 'en' => 'Message template submitted for review'],
        'whatsapp.template_deleted' => ['ar' => 'حذف قالب رسالة', 'en' => 'Message template deleted'],
        'commerce.api_key_created' => ['ar' => 'إنشاء مفتاح API لمتجر', 'en' => 'Store API key created'],
        'commerce.api_key_rotated' => ['ar' => 'تبديل مفتاح API لمتجر', 'en' => 'Store API key replaced'],
        'commerce.api_key_revoked' => ['ar' => 'إلغاء مفتاح API لمتجر', 'en' => 'Store API key revoked'],
        'commerce.webhook_created' => ['ar' => 'إضافة عنوان webhook لمتجر', 'en' => 'Store webhook endpoint added'],
        'commerce.webhook_secret_rotated' => ['ar' => 'تغيير مفتاح توقيع webhook', 'en' => 'Store webhook signing secret replaced'],
        'commerce.webhook_deleted' => ['ar' => 'حذف عنوان webhook لمتجر', 'en' => 'Store webhook endpoint removed'],
    ];

    /** @return array<string, array{ar: string, en: string}> action => label */
    public static function all(): array
    {
        return self::LABELS;
    }

    public static function has(string $action): bool
    {
        return isset(self::LABELS[$action]);
    }

    /** @return list<string> the groups (the part before the dot), for "member.*"-style filters */
    public static function groups(): array
    {
        return array_values(array_unique(array_map(fn (string $a): string => explode('.', $a)[0], array_keys(self::LABELS))));
    }
}
