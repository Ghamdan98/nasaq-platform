<?php

namespace App\Support;

class CompanyPermissions
{
    public const ROLES = ['owner', 'setup_manager', 'hr', 'reviewer', 'member'];

    private const ROLE_PERMISSIONS = [
        'owner' => [
            'view_company_setup',
            'manage_company_setup',
            'review_company_setup',
            'complete_company_setup',
            'manage_company_members',
            'manage_data',
            'view_company_audit',
            'view_financial_setup',
            'manage_financial_setup',
            'review_financial_setup',
            'approve_financial_setup',
            'view_accounting_setup',
            'manage_accounting_setup',
            'view_accounting_journals',
            'manage_accounting_journals',
            'submit_accounting_journals',
            'review_accounting_journals',
            'post_accounting_journals',
            'reverse_accounting_journals',
            'request_accounting_period_close',
            'approve_accounting_period_close',
        ],
        'setup_manager' => [
            'view_company_setup',
            'manage_company_setup',
            'view_financial_setup',
            'manage_financial_setup',
            'view_accounting_setup',
            'manage_accounting_setup',
            'view_accounting_journals',
            'manage_accounting_journals',
            'submit_accounting_journals',
            'request_accounting_period_close',
        ],
        'hr' => [
            'view_company_setup',
        ],
        'reviewer' => [
            'view_company_setup',
            'review_company_setup',
            'complete_company_setup',
            'view_financial_setup',
            'review_financial_setup',
            'view_accounting_setup',
            'view_accounting_journals',
            'review_accounting_journals',
            'approve_accounting_period_close',
        ],
        'member' => [
            'view_company_setup',
        ],
    ];

    public static function forRole(string $role): array
    {
        $businessPermissions = match ($role) {
            'owner' => UserPermissions::automatic(),
            'hr' => UserPermissions::defaults('hr'),
            'reviewer' => UserPermissions::defaults('reviewer'),
            default => [],
        };

        return array_values(array_unique(array_merge(
            self::ROLE_PERMISSIONS[$role] ?? [],
            $businessPermissions,
        )));
    }

    public static function available(): array
    {
        return array_values(array_unique(array_merge(
            UserPermissions::names(),
            ...array_values(self::ROLE_PERMISSIONS),
        )));
    }
}
