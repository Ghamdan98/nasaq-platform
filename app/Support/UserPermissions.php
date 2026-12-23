<?php

namespace App\Support;

class UserPermissions
{
    /**
     * Permissions that are never part of a role's automatic grant (not even admin/owner "all permissions").
     * They apply only when selected explicitly for a user. See docs/ACCOUNTING_PERIOD_CLOSE_DESIGN.md §6.
     */
    public const OPT_IN = ['self_approve_accounting_period_close'];

    public static function optIn(): array
    {
        return self::OPT_IN;
    }

    /** Every grantable permission except the opt-in ones. */
    public static function automatic(): array
    {
        return array_values(array_diff(self::names(), self::OPT_IN));
    }

    public static function groups(): array
    {
        return [
            'الموظفون' => ['manage_employees' => 'إدارة الموظفين والاستيراد', 'view_employee_sensitive' => 'عرض الرواتب والبيانات الحساسة'],
            'المحاسبة والقيود' => [
                'view_accounting_journals' => 'عرض القيود ودفتر الأستاذ والتقارير',
                'manage_accounting_journals' => 'إنشاء وتعديل وإلغاء مسودات القيود',
                'submit_accounting_journals' => 'إرسال القيود للمراجعة وإنشاء القيود العكسية',
                'review_accounting_journals' => 'اعتماد أو إعادة أو رفض القيود',
                'post_accounting_journals' => 'ترحيل القيود المعتمدة إلى دفتر الأستاذ',
                'reverse_accounting_journals' => 'طلب قيود عكسية للقيود المرحلة',
            ],
            'إقفال الفترات المالية' => [
                'self_approve_accounting_period_close' => 'اعتماد طلب إقفال أو إعادة فتح فترة قدّمه المستخدم بنفسه (مثلًا لمنشأة بمستخدم واحد). غير ممنوحة افتراضيًا لأي دور.',
            ],
            'التصفيات' => ['view_transactions' => 'عرض التصفيات', 'create_transactions' => 'إنشاء التصفيات', 'edit_transactions' => 'تعديل المسودات', 'adjust_transaction_values' => 'تعديل القيم المحسوبة', 'submit_transactions' => 'إرسال للمراجعة', 'review_transactions' => 'مراجعة التصفيات', 'approve_transactions' => 'اعتماد التصفيات', 'approve_legal_review_transaction' => 'اعتماد التصفيات التي تتطلب مراجعة قانونية', 'reject_transactions' => 'رفض التصفيات', 'request_transaction_changes' => 'طلب التعديل', 'cancel_transactions' => 'إلغاء التصفيات قبل الترحيل', 'reopen_approved_transaction' => 'إعادة فتح المعتمد', 'export_transactions' => 'تصدير وطباعة التصفيات'],
            'السلف' => ['view_advances' => 'عرض السلف وتقاريرها', 'manage_advances' => 'إنشاء طلبات السلف وإدارة مرفقاتها', 'approve_advances' => 'اعتماد السلف', 'post_advance_movements' => 'تسجيل صرف وسداد السلف', 'reverse_advance_movements' => 'عكس حركات السلف'],
            'التسوية المالية' => ['review_financial_settlements' => 'المراجعة المالية', 'review_advance_legal' => 'مراجعة خصم السلف قانونيًا', 'post_settlements' => 'ترحيل التصفيات', 'pay_settlements' => 'تسجيل صرف التصفيات', 'reverse_settlements' => 'إلغاء مالي وعكس الصرف'],
        ];
    }

    public static function names(): array
    {
        return array_keys(array_merge(...array_values(self::groups())));
    }

    public static function defaults(string $role): array
    {
        return match ($role) {
            'admin' => self::automatic(),
            'hr' => ['manage_employees', 'view_employee_sensitive', 'view_accounting_journals', 'manage_accounting_journals', 'submit_accounting_journals', 'view_advances', 'manage_advances', 'view_transactions', 'create_transactions', 'edit_transactions', 'submit_transactions', 'export_transactions'],
            'reviewer' => ['view_accounting_journals', 'review_accounting_journals', 'view_advances', 'review_financial_settlements', 'view_transactions', 'review_transactions', 'approve_transactions', 'reject_transactions', 'request_transaction_changes', 'export_transactions'],
            default => [],
        };
    }
}
