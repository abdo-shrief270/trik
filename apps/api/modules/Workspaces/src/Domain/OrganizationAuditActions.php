<?php

declare(strict_types=1);

namespace Modules\Workspaces\Domain;

/**
 * Every action written to the organization audit log (#373), with its name in Arabic and English for the screen and its
 * filter. OrganizationAuditTest checks that each action the code writes is listed here: add new ones in both places.
 */
final class OrganizationAuditActions
{
    /** @var array<string, array{ar: string, en: string}> */
    private const array LABELS = [
        'organization.renamed' => ['ar' => 'تغيير اسم المؤسسة', 'en' => 'Organization renamed'],
        'organization.member.role_changed' => ['ar' => 'تغيير دور في المؤسسة', 'en' => 'Organization role changed'],
        'organization.member.removed' => ['ar' => 'إزالة شخص من المؤسسة', 'en' => 'Removed from the organization'],
        'organization.member.left' => ['ar' => 'مغادرة المؤسسة', 'en' => 'Left the organization'],
        'workspace.created' => ['ar' => 'إنشاء مساحة عمل', 'en' => 'Workspace created'],
        'workspace.deleted' => ['ar' => 'حذف مساحة عمل', 'en' => 'Workspace deleted'],
        'workspace.member.added' => ['ar' => 'إضافة عضو لمساحة عمل', 'en' => 'Member added to a workspace'],
        'workspace.member.role_changed' => ['ar' => 'تغيير دور عضو في مساحة عمل', 'en' => "Member's workspace role changed"],
        'workspace.member.removed' => ['ar' => 'إزالة عضو من مساحة عمل', 'en' => 'Member removed from a workspace'],
        'workspace.transfer_requested' => ['ar' => 'طلب نقل مساحة عمل', 'en' => 'Workspace transfer requested'],
        'workspace.transfer_accepted' => ['ar' => 'قبول نقل مساحة عمل', 'en' => 'Workspace transfer accepted'],
        'workspace.transfer_declined' => ['ar' => 'رفض نقل مساحة عمل', 'en' => 'Workspace transfer declined'],
        'workspace.transfer_cancelled' => ['ar' => 'إلغاء نقل مساحة عمل', 'en' => 'Workspace transfer cancelled'],
        'billing.contact_changed' => ['ar' => 'تغيير بيانات الفوترة', 'en' => 'Billing contact changed'],
        'billing.plan_chosen' => ['ar' => 'اختيار خطة لمساحة عمل', 'en' => 'Plan chosen for a workspace'],
        'billing.cancelled' => ['ar' => 'إلغاء اشتراك مساحة عمل', 'en' => "Workspace's subscription cancelled"],
        'billing.resumed' => ['ar' => 'استئناف اشتراك مساحة عمل', 'en' => "Workspace's subscription resumed"],
        'billing.overage_changed' => ['ar' => 'تغيير إعداد الطلبات الزائدة لمساحة عمل', 'en' => "Workspace's extra orders setting changed"],
    ];

    /** @return array<string, array{ar: string, en: string}> */
    public static function all(): array
    {
        return self::LABELS;
    }

    public static function has(string $action): bool
    {
        return isset(self::LABELS[$action]);
    }
}
