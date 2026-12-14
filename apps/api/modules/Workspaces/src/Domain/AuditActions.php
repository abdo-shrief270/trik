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
        'team.agent_changed' => ['ar' => 'تغيير حالة أو سعة موظف', 'en' => "Agent's status or capacity changed"],
        'orders.bulk_confirm' => ['ar' => 'تأكيد طلبات بالجملة', 'en' => 'Orders confirmed in bulk'],
        'orders.bulk_cancel' => ['ar' => 'إلغاء طلبات بالجملة', 'en' => 'Orders cancelled in bulk'],
        'orders.bulk_remind' => ['ar' => 'تذكير طلبات بالجملة', 'en' => 'Order reminders sent in bulk'],
        'campaign.created' => ['ar' => 'إنشاء حملة', 'en' => 'Campaign created'],
        'campaign.updated' => ['ar' => 'تعديل حملة', 'en' => 'Campaign changed'],
        'campaign.scheduled' => ['ar' => 'جدولة حملة', 'en' => 'Campaign scheduled'],
        'campaign.started' => ['ar' => 'بدء إرسال حملة', 'en' => 'Campaign started sending'],
        'campaign.deferred' => ['ar' => 'تأجيل حملة', 'en' => 'Campaign deferred'],
        'campaign.completed' => ['ar' => 'اكتمال حملة', 'en' => 'Campaign completed'],
        'campaign.cancelled' => ['ar' => 'إلغاء حملة', 'en' => 'Campaign cancelled'],
        'campaign.failed' => ['ar' => 'فشل حملة', 'en' => 'Campaign failed'],
        'compliance.request_received' => ['ar' => 'استلام طلب خصوصية', 'en' => 'Privacy request received'],
        'compliance.data_exported' => ['ar' => 'تجهيز بيانات عميل', 'en' => "Customer's data exported"],
        'compliance.data_redacted' => ['ar' => 'مسح بيانات عميل', 'en' => "Customer's data erased"],
        'compliance.export_downloaded' => ['ar' => 'تنزيل بيانات عميل', 'en' => "Customer's data downloaded"],
        'support_access.requested' => ['ar' => 'طلب دخول الدعم', 'en' => 'Support access requested'],
        'support_access.granted' => ['ar' => 'السماح بدخول الدعم', 'en' => 'Support access granted'],
        'support_access.revoked' => ['ar' => 'إلغاء دخول الدعم', 'en' => 'Support access revoked'],
        'billing.plan_chosen' => ['ar' => 'اختيار خطة الاشتراك', 'en' => 'Plan chosen'],
        'billing.cancelled' => ['ar' => 'إلغاء الاشتراك', 'en' => 'Subscription cancelled'],
        'billing.resumed' => ['ar' => 'استئناف الاشتراك', 'en' => 'Subscription resumed'],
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
