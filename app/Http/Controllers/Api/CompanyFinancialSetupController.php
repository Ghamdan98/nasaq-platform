<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AccountingAccount;
use App\Models\AccountingFiscalYear;
use App\Models\AccountingPeriod;
use App\Models\AuditLog;
use App\Models\Company;
use App\Models\CompanyFinancialSetupVersion;
use App\Models\CompanyMembership;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class CompanyFinancialSetupController extends Controller
{
    private const FIELDS = [
        'reporting_framework',
        'reporting_framework_details',
        'accounting_basis',
        'base_currency',
        'fiscal_year_start',
        'fiscal_year_end',
        'period_frequency',
        'first_year_transition',
        'chart_setup_mode',
        'opening_balance_approach',
        'journal_workflow',
        'requested_modules',
        'requested_reports',
        'tax_registration_claim',
        'tax_registration_number',
        'tax_effective_from',
    ];

    private const MODULES = [
        'cash_bank',
        'receivables',
        'payables',
        'sales',
        'purchases',
        'inventory',
        'fixed_assets',
        'hr_advances',
    ];

    private const REPORTS = [
        'trial_balance',
        'general_ledger',
        'financial_position',
        'income_statement',
        'cash_flow',
        'aging',
    ];

    public function show(Request $request)
    {
        $membership = $this->membership($request);
        abort_unless($membership->hasPermission('view_financial_setup'), 403);
        $this->ensureFinancialSetupStorage();

        $setup = CompanyFinancialSetupVersion::query()
            ->where('company_id', $membership->company_id)
            ->orderByDesc('version')
            ->first();

        $state = $this->postingReadiness($membership->company_id, $setup);

        return response()->json([
            'setup' => $setup ? $this->payload($setup, $state) : null,
            'recommendations' => $this->recommendations(),
            'capabilities' => [
                'ledger' => $state['can_start_posting'] ? 'available' : 'not_ready',
                'chart_of_accounts' => $state['account_count'] > 0 ? 'ready' : 'in_preparation',
                'opening_balances' => $setup?->status === 'approved'
                    && $setup->opening_balance_approach === 'trial_balance'
                    && $state['postable_account_count'] > 0
                    && $state['fiscal_year_count'] > 0
                        ? 'ready'
                        : 'not_ready',
                'tax_calculation' => 'not_available',
                'electronic_invoicing' => 'not_available',
                'can_start_posting' => $state['can_start_posting'],
                'account_count' => $state['account_count'],
                'postable_account_count' => $state['postable_account_count'],
                'fiscal_year_count' => $state['fiscal_year_count'],
                'period_count' => $state['period_count'],
                'open_period_count' => $state['open_period_count'],
            ],
        ]);
    }

    public function saveDraft(Request $request)
    {
        $membership = $this->membership($request);
        abort_unless($membership->hasPermission('manage_financial_setup'), 403);
        $this->ensureFinancialSetupStorage();
        $data = $request->validate($this->rules());
        $changes = array_intersect_key($data, array_flip(self::FIELDS));

        if ($changes === []) {
            throw ValidationException::withMessages([
                'setup' => 'أدخل تعديلًا واحدًا على الأقل لحفظ مسودة الإعداد المالي.',
            ]);
        }

        $setup = DB::transaction(function () use ($request, $membership, $data, $changes) {
            $company = Company::query()->lockForUpdate()->findOrFail($membership->company_id);
            abort_unless($company->setup_status === 'completed', 409, 'أكمل ملف المنشأة قبل تهيئة إعداداتها المالية.');

            $latest = CompanyFinancialSetupVersion::query()
                ->where('company_id', $company->getKey())
                ->orderByDesc('version')
                ->lockForUpdate()
                ->first();

            if ($latest) {
                abort_if(
                    ! isset($data['version'], $data['revision'])
                    || (int) $data['version'] !== $latest->version
                    || (int) $data['revision'] !== $latest->revision,
                    409,
                    'تغير إصدار الإعداد المالي؛ أعد تحميل الصفحة قبل الحفظ.'
                );
            }

            if (! $latest) {
                $setup = new CompanyFinancialSetupVersion($this->defaults());
                $setup->company_id = $company->getKey();
                $setup->version = 1;
                $setup->revision = 0;
                $setup->created_by = $request->user()->getKey();
            } elseif ($latest->status === 'approved') {
                $setup = $latest->replicate();
                $setup->version = $latest->version + 1;
                $setup->revision = 0;
                $setup->status = 'draft';
                $setup->reviewed_at = null;
                $setup->reviewed_by = null;
                $setup->approved_at = null;
                $setup->approved_by = null;
                $setup->effective_from = null;
                $setup->created_by = $request->user()->getKey();
            } else {
                $setup = $latest;
            }

            $oldValues = $setup->exists
                ? [
                    'version' => $setup->version,
                    'revision' => $setup->revision,
                    ...$this->auditValues($setup->only(array_keys($changes))),
                ]
                : [];
            $this->assertNoFrozenChanges($setup, $changes);
            $this->assertDateRange($setup, $changes);
            $setup->fill($changes);
            $setup->decision_states = $this->decisionStates($setup, $changes);
            $setup->revision++;
            $setup->status = 'draft';
            $setup->reviewed_at = null;
            $setup->reviewed_by = null;
            $setup->approved_at = null;
            $setup->approved_by = null;
            $setup->effective_from = null;
            $setup->updated_by = $request->user()->getKey();
            $setup->tax_verification_status = $this->taxVerificationStatus($setup);
            $setup->save();

            $newValues = [
                'version' => $setup->version,
                'revision' => $setup->revision,
                ...$this->auditValues($setup->only(array_keys($changes))),
            ];
            $this->audit(
                $request,
                $company,
                $setup,
                'company_financial_setup_draft_saved',
                $oldValues,
                $newValues
            );

            return $setup;
        });

        return response()->json(['setup' => $this->payload($setup)]);
    }

    public function review(Request $request)
    {
        $membership = $this->membership($request);
        abort_unless($membership->hasPermission('review_financial_setup'), 403);
        $this->ensureFinancialSetupStorage();
        $data = $request->validate([
            'version' => ['required', 'integer', 'min:1'],
            'revision' => ['required', 'integer', 'min:1'],
        ]);

        $setup = DB::transaction(function () use ($request, $membership, $data) {
            $setup = $this->lockCurrent($membership, $data);
            abort_if($setup->status === 'approved', 409, 'هذا الإصدار معتمد ولا يحتاج إلى مراجعة جديدة.');
            $this->assertReviewable($setup);

            $setup->status = 'reviewed';
            $setup->reviewed_by = $request->user()->getKey();
            $setup->reviewed_at = now();
            $setup->save();

            $this->audit($request, $setup->company, $setup, 'company_financial_setup_reviewed', null, [
                'version' => $setup->version,
                'revision' => $setup->revision,
            ]);

            return $setup;
        });

        return response()->json(['setup' => $this->payload($setup)]);
    }

    public function approve(Request $request)
    {
        $membership = $this->membership($request);
        abort_unless($membership->hasPermission('approve_financial_setup'), 403);
        $this->ensureFinancialSetupStorage();
        $data = $request->validate([
            'version' => ['required', 'integer', 'min:1'],
            'revision' => ['required', 'integer', 'min:1'],
            'confirmation' => ['required', 'accepted'],
        ]);

        $setup = DB::transaction(function () use ($request, $membership, $data) {
            $setup = $this->lockCurrent($membership, $data);
            abort_unless(
                $setup->status === 'reviewed'
                && $setup->reviewed_by !== null
                && $setup->reviewed_at !== null,
                409,
                'راجع إصدار الإعداد المالي الحالي قبل اعتماده.'
            );
            $this->assertReviewable($setup);

            $setup->status = 'approved';
            $setup->approved_by = $request->user()->getKey();
            $setup->approved_at = now();
            $setup->effective_from = $setup->fiscal_year_start;
            $accountCount = AccountingAccount::query()->where('company_id', $setup->company_id)->count();
            $setup->chart_setup_status = $accountCount > 0 ? 'ready' : 'in_preparation';
            $setup->save();

            $generatedPeriods = $accountCount > 0
                ? $this->ensureFiscalYearAndPeriods($setup)
                : [];

            $this->audit($request, $setup->company, $setup, 'company_financial_setup_approved', null, [
                'version' => $setup->version,
                'revision' => $setup->revision,
                'effective_from' => $setup->effective_from?->toDateString(),
                'chart_setup_status' => $setup->chart_setup_status,
                'generated_fiscal_periods' => $generatedPeriods,
            ]);

            return $setup;
        });

        return response()->json(['setup' => $this->payload($setup)]);
    }

    private function membership(Request $request): CompanyMembership
    {
        $membership = $request->attributes->get('company_membership');
        abort_unless($membership instanceof CompanyMembership, 403, 'يلزم سياق منشأة نشط.');

        return $membership;
    }

    private function ensureFinancialSetupStorage(): void
    {
        if (Schema::hasTable('company_financial_setup_versions')) {
            return;
        }

        Log::error('Company financial setup storage is unavailable; database migration is pending.');
        abort(503, 'قاعدة البيانات غير مهيأة للتهيئة المالية. يلزم تطبيق ترحيلات قاعدة البيانات المعتمدة.');
    }

    private function lockCurrent(CompanyMembership $membership, array $data): CompanyFinancialSetupVersion
    {
        $setup = CompanyFinancialSetupVersion::query()
            ->where('company_id', $membership->company_id)
            ->orderByDesc('version')
            ->lockForUpdate()
            ->firstOrFail();

        abort_if(
            (int) $data['version'] !== $setup->version || (int) $data['revision'] !== $setup->revision,
            409,
            'تغير إصدار الإعداد المالي؛ أعد تحميل الصفحة.'
        );

        return $setup;
    }

    private function assertReviewable(CompanyFinancialSetupVersion $setup): void
    {
        $errors = [];
        if (! preg_match('/^[A-Z]{3}$/', $setup->base_currency)) {
            $errors['base_currency'][] = 'أدخل رمز عملة صالحًا مكونًا من ثلاثة أحرف كبيرة.';
        }
        if (! $setup->fiscal_year_start || ! $setup->fiscal_year_end) {
            $errors['fiscal_year'][] = 'حدد بداية السنة المالية ونهايتها.';
        } elseif ($setup->fiscal_year_end->lt($setup->fiscal_year_start)) {
            $errors['fiscal_year_end'][] = 'يجب أن تكون نهاية السنة المالية بعد بدايتها.';
        }
        if ($setup->accounting_basis === 'unknown') {
            $errors['accounting_basis'][] = 'حدد أساس التسجيل أو اترك الإعداد مسودة حتى يحسمه المسؤول المالي.';
        }
        if (! in_array($setup->opening_balance_approach, ['new_start', 'trial_balance', 'detailed'], true)) {
            $errors['opening_balance_approach'][] = 'حدد طريقة الأرصدة الافتتاحية قبل اعتماد التهيئة.';
        }
        if ($setup->opening_balance_approach !== 'trial_balance') {
            $errors['opening_balance_approach'][] = 'يدعم الإصدار الحالي إدخال الأرصدة الافتتاحية بميزان مراجعة فقط.';
        }
        if (! AccountingAccount::query()->where('company_id', $setup->company_id)->exists()) {
            $errors['chart_setup_status'][] = 'اعتمد دليل حسابات واحدًا على الأقل قبل اعتماد التهيئة المالية.';
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    private function ensureFiscalYearAndPeriods(CompanyFinancialSetupVersion $setup): int
    {
        if (! $setup->fiscal_year_start || ! $setup->fiscal_year_end) {
            return 0;
        }

        $start = $setup->fiscal_year_start->toDateString();
        $end = $setup->fiscal_year_end->toDateString();
        $year = AccountingFiscalYear::query()
            ->where('company_id', $setup->company_id)
            ->where('starts_on', $start)
            ->where('ends_on', $end)
            ->first();

        if (! $year) {
            $year = AccountingFiscalYear::create([
                'company_id' => $setup->company_id,
                'name' => 'السنة المالية '.$setup->fiscal_year_start->format('Y'),
                'starts_on' => $start,
                'ends_on' => $end,
            ]);
        }

        if ($year->periods()->exists()) {
            return $year->periods()->count();
        }

        $cursor = CarbonImmutable::parse($start);
        $yearEnd = CarbonImmutable::parse($end);
        $created = 0;
        $periodIndex = 1;

        while ($cursor->lte($yearEnd)) {
            $periodEnd = match ($setup->period_frequency) {
                'monthly' => $cursor->endOfMonth(),
                'quarterly' => $cursor->addMonths(3)->subDay(),
                'annual' => $yearEnd,
                default => $yearEnd,
            };
            if ($periodEnd->gt($yearEnd)) {
                $periodEnd = $yearEnd;
            }

            AccountingPeriod::create([
                'company_id' => $setup->company_id,
                'fiscal_year_id' => $year->getKey(),
                'name' => match ($setup->period_frequency) {
                    'monthly' => 'فترة '.$periodIndex,
                    'quarterly' => 'ربع '.$periodIndex,
                    'annual' => 'السنة المالية',
                    default => 'الفترة '.$periodIndex,
                },
                'starts_on' => $cursor->toDateString(),
                'ends_on' => $periodEnd->toDateString(),
                'is_open' => true,
            ]);
            $created++;
            $periodIndex++;

            if ($setup->period_frequency === 'custom') {
                break;
            }
            $cursor = $periodEnd->addDay();
        }

        return $created;
    }

    private function assertDateRange(CompanyFinancialSetupVersion $setup, array $changes): void
    {
        $start = $changes['fiscal_year_start'] ?? $setup->fiscal_year_start?->toDateString();
        $end = $changes['fiscal_year_end'] ?? $setup->fiscal_year_end?->toDateString();

        if ($start && $end && $end < $start) {
            throw ValidationException::withMessages([
                'fiscal_year_end' => 'يجب أن تكون نهاية السنة المالية مساوية للبداية أو بعدها.',
            ]);
        }
    }

    private function assertNoFrozenChanges(CompanyFinancialSetupVersion $setup, array $changes): void
    {
        if (! $setup->posting_started_at) {
            return;
        }

        foreach (['base_currency', 'fiscal_year_start', 'fiscal_year_end'] as $field) {
            $current = in_array($field, ['fiscal_year_start', 'fiscal_year_end'], true)
                ? $setup->{$field}?->toDateString()
                : $setup->{$field};
            if (array_key_exists($field, $changes) && (string) $changes[$field] !== (string) $current) {
                throw ValidationException::withMessages([
                    $field => 'لا يمكن تغيير هذا الإعداد بعد بدء الترحيل؛ يلزم مسار تحويل أو تغيير مؤرخ مستقل.',
                ]);
            }
        }
    }

    private function decisionStates(CompanyFinancialSetupVersion $setup, array $changes): array
    {
        $states = $setup->decision_states ?? [];
        foreach (array_keys($changes) as $field) {
            $value = $setup->{$field};
            if ($field === 'reporting_framework' && $value !== 'unknown') {
                $states[$field] = 'verification_required';
            } elseif ($field === 'accounting_basis' && $value === 'cash') {
                $states[$field] = 'verification_required';
            } elseif ($field === 'tax_registration_claim' || $field === 'tax_registration_number' || $field === 'tax_effective_from') {
                $states[$field] = blank($value) || $value === 'unknown' ? 'unknown' : 'verification_required';
            } elseif ($value === 'unknown' || $value === null || $value === '') {
                $states[$field] = 'unknown';
            } else {
                $states[$field] = 'company_choice';
            }
        }

        return $states;
    }

    private function taxVerificationStatus(CompanyFinancialSetupVersion $setup): string
    {
        return $setup->tax_registration_claim === 'unknown'
            && blank($setup->tax_registration_number)
            ? 'not_configured'
            : 'verification_required';
    }

    private function defaults(): array
    {
        $year = now()->year;

        return [
            'reporting_framework' => 'unknown',
            'accounting_basis' => 'accrual',
            'base_currency' => 'SAR',
            'fiscal_year_start' => sprintf('%04d-01-01', $year),
            'fiscal_year_end' => sprintf('%04d-12-31', $year),
            'period_frequency' => 'monthly',
            'first_year_transition' => false,
            'chart_setup_mode' => 'template',
            'chart_setup_status' => 'in_preparation',
            'opening_balance_approach' => 'unknown',
            'journal_workflow' => 'draft_review_approve_post',
            'requested_modules' => [],
            'requested_reports' => ['trial_balance', 'general_ledger', 'financial_position', 'income_statement'],
            'decision_states' => [
                'reporting_framework' => 'unknown',
                'accounting_basis' => 'system_default',
                'base_currency' => 'system_default',
                'fiscal_year_start' => 'system_default',
                'fiscal_year_end' => 'system_default',
                'period_frequency' => 'system_default',
                'chart_setup_mode' => 'system_default',
                'opening_balance_approach' => 'unknown',
                'tax_registration_claim' => 'unknown',
                'requested_modules' => 'company_choice',
                'requested_reports' => 'system_default',
            ],
            'tax_registration_claim' => 'unknown',
            'tax_verification_status' => 'not_configured',
        ];
    }

    private function recommendations(): array
    {
        $year = now()->year;

        return [
            'reporting_framework' => ['value' => 'unknown', 'state' => 'verification_required'],
            'reporting_framework_details' => ['value' => null, 'state' => 'unknown'],
            'accounting_basis' => ['value' => 'accrual', 'state' => 'system_default'],
            'base_currency' => ['value' => 'SAR', 'state' => 'system_default'],
            'fiscal_year_start' => ['value' => sprintf('%04d-01-01', $year), 'state' => 'system_default'],
            'fiscal_year_end' => ['value' => sprintf('%04d-12-31', $year), 'state' => 'system_default'],
            'period_frequency' => ['value' => 'monthly', 'state' => 'system_default'],
            'tax' => ['state' => 'verification_required', 'calculation_available' => false],
        ];
    }

    /**
     * Single source for posting readiness, shared by `capabilities` and `setup.readiness`.
     * Mirrors what the journal workflow enforces: an active postable account and an open period.
     */
    private function postingReadiness(string $companyId, ?CompanyFinancialSetupVersion $setup): array
    {
        $accountCount = AccountingAccount::query()->where('company_id', $companyId)->count();
        $postableAccountCount = AccountingAccount::query()
            ->where('company_id', $companyId)
            ->where('is_group', false)
            ->where('is_active', true)
            ->count();
        $yearCount = AccountingFiscalYear::query()->where('company_id', $companyId)->count();
        $periodCount = AccountingPeriod::query()->where('company_id', $companyId)->count();
        $openPeriodCount = AccountingPeriod::query()
            ->where('company_id', $companyId)
            ->where('is_open', true)
            ->count();

        $reasons = [];
        if ($postableAccountCount === 0) {
            $reasons[] = 'chart_of_accounts_not_available';
        }
        if ($yearCount === 0 || $periodCount === 0) {
            $reasons[] = 'fiscal_periods_not_ready';
        } elseif ($openPeriodCount === 0) {
            $reasons[] = 'no_open_period';
        }
        if ($setup?->opening_balance_approach !== 'trial_balance') {
            $reasons[] = 'opening_balance_trial_balance_required';
        }

        return [
            'account_count' => $accountCount,
            'postable_account_count' => $postableAccountCount,
            'fiscal_year_count' => $yearCount,
            'period_count' => $periodCount,
            'open_period_count' => $openPeriodCount,
            'structural_blocking_reasons' => $reasons,
            'can_start_posting' => $setup?->status === 'approved' && $reasons === [],
        ];
    }

    private function payload(CompanyFinancialSetupVersion $setup, ?array $state = null): array
    {
        $state ??= $this->postingReadiness($setup->company_id, $setup);
        $blockingReasons = [];
        if ($setup->status !== 'approved') {
            $blockingReasons[] = 'financial_setup_not_approved';
        }
        array_push($blockingReasons, ...$state['structural_blocking_reasons']);

        // Owner decision (23 Dec 2026): unresolved policy items are warnings and do not gate posting readiness.
        $warnings = [];
        if (($setup->decision_states['reporting_framework'] ?? null) === 'unknown') {
            $warnings[] = 'reporting_framework_unknown';
        } elseif (($setup->decision_states['reporting_framework'] ?? null) === 'verification_required') {
            $warnings[] = 'reporting_framework_verification_required';
        }
        if ($setup->accounting_basis === 'unknown') {
            $warnings[] = 'accounting_basis_unknown';
        } elseif (($setup->decision_states['accounting_basis'] ?? null) === 'verification_required') {
            $warnings[] = 'accounting_basis_verification_required';
        }
        $canStartPosting = $state['can_start_posting'];

        $values = $setup->only([
            'id',
            'version',
            'revision',
            'status',
            'reporting_framework',
            'reporting_framework_details',
            'accounting_basis',
            'base_currency',
            'fiscal_year_start',
            'fiscal_year_end',
            'period_frequency',
            'first_year_transition',
            'chart_setup_mode',
            'chart_setup_status',
            'opening_balance_approach',
            'journal_workflow',
            'requested_modules',
            'requested_reports',
            'decision_states',
            'tax_registration_claim',
            'tax_effective_from',
            'tax_verification_status',
            'effective_from',
            'reviewed_at',
            'reviewed_by',
            'approved_at',
            'approved_by',
            'posting_started_at',
            'created_by',
            'updated_by',
        ]);
        $values['tax_registration_number_present'] = filled($setup->getRawOriginal('tax_registration_number'));

        return [
            ...$values,
            'readiness' => [
                'setup_approved' => $setup->status === 'approved',
                'can_start_posting' => $canStartPosting,
                'blocking_reasons' => array_values(array_unique($blockingReasons)),
                'warnings' => $warnings,
                'tax_transactions_available' => false,
            ],
        ];
    }

    private function auditValues(array $values): array
    {
        if (array_key_exists('tax_registration_number', $values)) {
            $values['tax_registration_number'] = filled($values['tax_registration_number'])
                ? '[encrypted value changed]'
                : null;
        }

        return $values;
    }

    private function audit(
        Request $request,
        Company $company,
        CompanyFinancialSetupVersion $setup,
        string $action,
        ?array $oldValues,
        ?array $newValues
    ): void {
        AuditLog::create([
            'user_id' => $request->user()->getKey(),
            'company_id' => $company->getKey(),
            'action' => $action,
            'entity_type' => CompanyFinancialSetupVersion::class,
            'entity_id' => $setup->getKey(),
            'old_values_json' => $oldValues,
            'new_values_json' => $newValues,
            'ip_address' => $request->ip(),
        ]);
    }

    private function rules(): array
    {
        return [
            'version' => ['sometimes', 'integer', 'min:1'],
            'revision' => ['sometimes', 'integer', 'min:0'],
            'reporting_framework' => ['sometimes', Rule::in(['unknown', 'ifrs_full', 'ifrs_sme', 'other'])],
            'reporting_framework_details' => ['sometimes', 'nullable', 'string', 'max:500'],
            'accounting_basis' => ['sometimes', Rule::in(['unknown', 'accrual', 'cash'])],
            'base_currency' => ['sometimes', 'required', 'string', 'regex:/^[A-Z]{3}$/'],
            'fiscal_year_start' => ['sometimes', 'required', 'date'],
            'fiscal_year_end' => ['sometimes', 'required', 'date'],
            'period_frequency' => ['sometimes', Rule::in(['monthly', 'quarterly', 'annual', 'custom'])],
            'first_year_transition' => ['sometimes', 'boolean'],
            'chart_setup_mode' => ['sometimes', Rule::in(['template', 'import', 'custom', 'unknown'])],
            'opening_balance_approach' => ['sometimes', Rule::in(['unknown', 'new_start', 'trial_balance', 'detailed'])],
            'journal_workflow' => ['sometimes', Rule::in(['draft_review_approve_post', 'simplified', 'manual', 'unknown'])],
            'requested_modules' => ['sometimes', 'array'],
            'requested_modules.*' => [Rule::in(self::MODULES)],
            'requested_reports' => ['sometimes', 'array'],
            'requested_reports.*' => [Rule::in(self::REPORTS)],
            'tax_registration_claim' => ['sometimes', Rule::in(['unknown', 'registered_claimed', 'not_registered_claimed'])],
            'tax_registration_number' => ['sometimes', 'nullable', 'string', 'max:100'],
            'tax_effective_from' => ['sometimes', 'nullable', 'date'],
        ];
    }
}
