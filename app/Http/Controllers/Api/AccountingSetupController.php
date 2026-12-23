<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AccountingAccount;
use App\Models\AccountingFiscalYear;
use App\Models\AccountingJournalEntry;
use App\Models\AccountingJournalEntryLine;
use App\Models\AccountingPeriod;
use App\Models\AuditLog;
use App\Models\Company;
use App\Models\CompanyMembership;
use App\Services\Accounting\CommercialChartOfAccountsTemplate;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use LogicException;

class AccountingSetupController extends Controller
{
    private const ACCOUNT_CATEGORIES = ['asset', 'liability', 'equity', 'revenue', 'expense'];

    public function index(Request $request)
    {
        $membership = $this->membership($request);
        abort_unless(
            $membership->hasPermission('view_accounting_setup')
                || $membership->hasPermission('manage_accounting_setup')
                || $membership->hasPermission('view_accounting_journals')
                || $membership->hasPermission('manage_accounting_journals'),
            403
        );

        return response()->json([
            'categories' => self::ACCOUNT_CATEGORIES,
            'accounts' => AccountingAccount::query()
                ->with('parent:id,company_id,code,name_ar')
                ->where('company_id', $membership->company_id)
                ->orderBy('code')
                ->get(),
            'fiscal_years' => AccountingFiscalYear::query()
                ->with('periods')
                ->where('company_id', $membership->company_id)
                ->orderBy('starts_on')
                ->get(),
            'posting_available' => false,
        ]);
    }

    public function storeAccount(Request $request)
    {
        $membership = $this->manager($request);
        $companyId = $membership->company_id;
        if (is_string($request->input('code'))) {
            $request->merge(['code' => trim($request->input('code'))]);
        }
        $data = $request->validate([
            'code' => [
                'required',
                'string',
                'max:64',
                Rule::unique('accounting_accounts', 'code')->where('company_id', $companyId),
            ],
            'name_ar' => ['required', 'string', 'max:255'],
            'name_en' => ['nullable', 'string', 'max:255'],
            'category' => ['required', Rule::in(self::ACCOUNT_CATEGORIES)],
            'parent_account_id' => [
                'nullable',
                'integer',
                Rule::exists('accounting_accounts', 'id')
                    ->where('company_id', $companyId)
                    ->where('is_group', true)
                    ->where('is_active', true),
            ],
            'is_group' => ['required', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $account = DB::transaction(function () use ($request, $membership, $data) {
            $company = Company::query()->lockForUpdate()->findOrFail($membership->company_id);
            $this->ensureCompanySetupComplete($company);

            if (($data['parent_account_id'] ?? null) !== null) {
                $parent = AccountingAccount::query()
                    ->where('company_id', $company->getKey())
                    ->lockForUpdate()
                    ->find($data['parent_account_id']);
                $this->assertEligibleAccountParent($parent);
            }

            $account = AccountingAccount::create([
                ...$data,
                'company_id' => $company->getKey(),
                'code' => trim($data['code']),
                'parent_account_id' => $data['parent_account_id'] ?? null,
                'is_active' => $data['is_active'] ?? true,
            ]);

            $this->audit($request, $membership, 'accounting_account_created', $account, null, $this->accountValues($account));

            return $account;
        });

        return response()->json(['account' => $account->load('parent:id,company_id,code,name_ar')], 201);
    }

    public function applyCommercialTemplate(Request $request, CommercialChartOfAccountsTemplate $template)
    {
        $membership = $this->manager($request);

        $result = DB::transaction(function () use ($request, $membership, $template) {
            $company = Company::query()->lockForUpdate()->findOrFail($membership->company_id);
            $this->ensureCompanySetupComplete($company);

            abort_if(
                AccountingAccount::query()->where('company_id', $membership->company_id)->exists(),
                409,
                'لا يمكن تطبيق القالب لأن دليل الحسابات يحتوي على حسابات بالفعل.'
            );

            $accountsByCode = [];
            $accounts = [];
            foreach ($template->accounts() as $definition) {
                $parentCode = $definition['parent_code'];
                if ($parentCode !== null && ! isset($accountsByCode[$parentCode])) {
                    throw new LogicException("Chart template parent account {$parentCode} must be defined before its child.");
                }

                $account = AccountingAccount::create([
                    'company_id' => $membership->company_id,
                    'code' => $definition['code'],
                    'name_ar' => $definition['name_ar'],
                    'name_en' => $definition['name_en'],
                    'category' => $definition['category'],
                    'parent_account_id' => $parentCode === null ? null : $accountsByCode[$parentCode]->getKey(),
                    'is_group' => $definition['is_group'],
                    'is_active' => $definition['is_active'] ?? true,
                ]);
                $accountsByCode[$account->code] = $account;
                $accounts[] = $account;
            }

            $this->audit(
                $request,
                $membership,
                'accounting_chart_template_applied',
                $accounts[0],
                null,
                [
                    'template' => CommercialChartOfAccountsTemplate::ID,
                    'version' => CommercialChartOfAccountsTemplate::VERSION,
                    'accounts_created' => count($accounts),
                ]
            );

            return count($accounts);
        }, 3);

        return response()->json([
            'template' => CommercialChartOfAccountsTemplate::ID,
            'version' => CommercialChartOfAccountsTemplate::VERSION,
            'accounts_created' => $result,
        ], 201);
    }

    public function updateAccount(Request $request, int $accountId)
    {
        $membership = $this->manager($request);
        if (is_string($request->input('code'))) {
            $request->merge(['code' => trim($request->input('code'))]);
        }
        $account = AccountingAccount::query()
            ->where('company_id', $membership->company_id)
            ->findOrFail($accountId);
        $data = $request->validate([
            'code' => [
                'sometimes',
                'required',
                'string',
                'max:64',
                Rule::unique('accounting_accounts', 'code')
                    ->where('company_id', $membership->company_id)
                    ->ignore($account->getKey()),
            ],
            'name_ar' => ['sometimes', 'required', 'string', 'max:255'],
            'name_en' => ['sometimes', 'nullable', 'string', 'max:255'],
            'category' => ['sometimes', 'required', Rule::in(self::ACCOUNT_CATEGORIES)],
            'parent_account_id' => [
                'sometimes',
                'nullable',
                'integer',
                Rule::exists('accounting_accounts', 'id')
                    ->where('company_id', $membership->company_id)
                    ->where('is_group', true)
                    ->where('is_active', true),
            ],
            'is_group' => ['sometimes', 'required', 'boolean'],
            'is_active' => ['sometimes', 'required', 'boolean'],
        ]);
        if ($data === []) {
            throw ValidationException::withMessages(['account' => 'حدد حقلًا واحدًا على الأقل لتحديث الحساب.']);
        }

        $account = DB::transaction(function () use ($request, $membership, $accountId, $data) {
            $company = Company::query()->lockForUpdate()->findOrFail($membership->company_id);
            $this->ensureCompanySetupComplete($company);
            $account = AccountingAccount::query()
                ->where('company_id', $membership->company_id)
                ->lockForUpdate()
                ->findOrFail($accountId);

            $parentId = array_key_exists('parent_account_id', $data)
                ? $data['parent_account_id']
                : $account->parent_account_id;
            if ($parentId && $this->wouldCreateCycle($account, (int) $parentId, $membership->company_id)) {
                throw ValidationException::withMessages(['parent_account_id' => 'لا يمكن وضع الحساب تحت نفسه أو تحت أحد فروعه.']);
            }

            $isGroup = $data['is_group'] ?? $account->is_group;
            if (! $isGroup && $account->children()->exists()) {
                throw ValidationException::withMessages(['is_group' => 'لا يمكن تحويل حساب تجميعي له حسابات فرعية إلى حساب قابل للترحيل.']);
            }

            $parentChanged = array_key_exists('parent_account_id', $data)
                && (($data['parent_account_id'] === null && $account->parent_account_id !== null)
                    || ($data['parent_account_id'] !== null
                        && (int) $data['parent_account_id'] !== (int) $account->parent_account_id));
            $groupTypeChanged = array_key_exists('is_group', $data)
                && (bool) $isGroup !== (bool) $account->is_group;
            $hasPostedActivity = ($parentChanged || $groupTypeChanged)
                && $this->hasPostedJournalLines($account);

            if ($parentChanged && $hasPostedActivity) {
                throw ValidationException::withMessages([
                    'parent_account_id' => 'لا يمكن نقل حساب له قيود مرحلة؛ يلزم إجراء تغيير محاسبي مراجع يحفظ الأثر التاريخي.',
                ]);
            }
            if ($groupTypeChanged && $hasPostedActivity) {
                throw ValidationException::withMessages([
                    'is_group' => 'لا يمكن تغيير طبيعة حساب له قيود مرحلة؛ يلزم إجراء تغيير محاسبي مراجع يحفظ الأثر التاريخي.',
                ]);
            }
            if ($parentChanged && $parentId !== null) {
                $parent = AccountingAccount::query()
                    ->where('company_id', $membership->company_id)
                    ->lockForUpdate()
                    ->find($parentId);
                $this->assertEligibleAccountParent($parent);
            }

            if (isset($data['is_active']) && ! $data['is_active']
                && $account->children()->where('is_active', true)->exists()) {
                throw ValidationException::withMessages(['is_active' => 'عطّل الحسابات الفرعية الفعالة قبل تعطيل هذا الحساب.']);
            }

            $oldValues = $this->accountValues($account);
            $account->fill($data)->save();
            $this->audit($request, $membership, 'accounting_account_updated', $account, $oldValues, $this->accountValues($account));

            return $account->load('parent:id,company_id,code,name_ar');
        });

        return response()->json(['account' => $account]);
    }

    private function assertEligibleAccountParent(?AccountingAccount $parent): void
    {
        if (! $parent || ! $parent->is_group || ! $parent->is_active) {
            throw ValidationException::withMessages([
                'parent_account_id' => 'يجب اختيار حساب أب تجميعي وفعال ضمن المنشأة الحالية.',
            ]);
        }

        if ($this->hasPostedJournalLines($parent)) {
            throw ValidationException::withMessages([
                'parent_account_id' => 'لا يمكن اختيار حساب أب له قيود مرحلة؛ اختر حسابًا تجميعيًا بلا حركات أو استخدم إجراء تغيير مراجع.',
            ]);
        }
    }

    private function hasPostedJournalLines(AccountingAccount $account): bool
    {
        return AccountingJournalEntryLine::query()
            ->where('company_id', $account->company_id)
            ->where('account_id', $account->getKey())
            ->whereHas('journalEntry', fn ($query) => $query->where('status', AccountingJournalEntry::STATUS_POSTED))
            ->exists();
    }

    public function storeFiscalYear(Request $request)
    {
        $membership = $this->manager($request);
        if (is_string($request->input('name'))) {
            $request->merge(['name' => trim($request->input('name'))]);
        }
        $data = $request->validate([
            'name' => [
                'required',
                'string',
                'max:100',
                Rule::unique('accounting_fiscal_years', 'name')->where('company_id', $membership->company_id),
            ],
            'starts_on' => ['required', 'date_format:Y-m-d'],
            'ends_on' => ['required', 'date_format:Y-m-d', 'after_or_equal:starts_on'],
        ]);

        $year = DB::transaction(function () use ($request, $membership, $data) {
            $company = Company::query()->lockForUpdate()->findOrFail($membership->company_id);
            $this->ensureCompanySetupComplete($company);
            $this->assertFiscalYearDoesNotOverlap($membership->company_id, $data['starts_on'], $data['ends_on']);

            $year = AccountingFiscalYear::create([
                ...$data,
                'company_id' => $membership->company_id,
                'name' => trim($data['name']),
            ]);
            $this->audit($request, $membership, 'accounting_fiscal_year_created', $year, null, $this->fiscalYearValues($year));

            return $year;
        });

        return response()->json(['fiscal_year' => $year->load('periods')], 201);
    }

    public function updateFiscalYear(Request $request, int $fiscalYearId)
    {
        $membership = $this->manager($request);
        if (is_string($request->input('name'))) {
            $request->merge(['name' => trim($request->input('name'))]);
        }
        $year = AccountingFiscalYear::query()
            ->where('company_id', $membership->company_id)
            ->findOrFail($fiscalYearId);
        $data = $request->validate([
            'name' => [
                'sometimes',
                'required',
                'string',
                'max:100',
                Rule::unique('accounting_fiscal_years', 'name')
                    ->where('company_id', $membership->company_id)
                    ->ignore($year->getKey()),
            ],
            'starts_on' => ['sometimes', 'required', 'date_format:Y-m-d'],
            'ends_on' => ['sometimes', 'required', 'date_format:Y-m-d'],
        ]);
        if ($data === []) {
            throw ValidationException::withMessages(['fiscal_year' => 'حدد حقلًا واحدًا على الأقل لتحديث السنة المالية.']);
        }

        $year = DB::transaction(function () use ($request, $membership, $fiscalYearId, $data) {
            $company = Company::query()->lockForUpdate()->findOrFail($membership->company_id);
            $this->ensureCompanySetupComplete($company);
            $year = AccountingFiscalYear::query()
                ->where('company_id', $membership->company_id)
                ->lockForUpdate()
                ->findOrFail($fiscalYearId);
            $startsOn = $data['starts_on'] ?? $year->starts_on->toDateString();
            $endsOn = $data['ends_on'] ?? $year->ends_on->toDateString();
            if ($endsOn < $startsOn) {
                throw ValidationException::withMessages(['ends_on' => 'يجب أن يكون تاريخ النهاية بعد تاريخ البداية أو مساويًا له.']);
            }

            $this->assertFiscalYearDoesNotOverlap($membership->company_id, $startsOn, $endsOn, $year->getKey());
            if ($year->periods()
                ->where(fn ($query) => $query->where('starts_on', '<', $startsOn)->orWhere('ends_on', '>', $endsOn))
                ->exists()) {
                throw ValidationException::withMessages(['starts_on' => 'نطاق السنة الجديدة يجب أن يحتوي جميع فتراتها الحالية.']);
            }

            $oldValues = $this->fiscalYearValues($year);
            $year->fill($data)->save();
            $this->audit($request, $membership, 'accounting_fiscal_year_updated', $year, $oldValues, $this->fiscalYearValues($year));

            return $year->load('periods');
        });

        return response()->json(['fiscal_year' => $year]);
    }

    public function storePeriod(Request $request, int $fiscalYearId)
    {
        $membership = $this->manager($request);
        if (is_string($request->input('name'))) {
            $request->merge(['name' => trim($request->input('name'))]);
        }
        $year = AccountingFiscalYear::query()
            ->where('company_id', $membership->company_id)
            ->findOrFail($fiscalYearId);
        $data = $request->validate([
            'name' => [
                'required',
                'string',
                'max:100',
                Rule::unique('accounting_periods', 'name')
                    ->where('company_id', $membership->company_id)
                    ->where('fiscal_year_id', $year->getKey()),
            ],
            'starts_on' => ['required', 'date_format:Y-m-d', 'after_or_equal:'.$year->starts_on->toDateString()],
            'ends_on' => ['required', 'date_format:Y-m-d', 'after_or_equal:starts_on', 'before_or_equal:'.$year->ends_on->toDateString()],
        ]);

        $period = DB::transaction(function () use ($request, $membership, $fiscalYearId, $data) {
            $company = Company::query()->lockForUpdate()->findOrFail($membership->company_id);
            $this->ensureCompanySetupComplete($company);
            $year = AccountingFiscalYear::query()
                ->where('company_id', $membership->company_id)
                ->lockForUpdate()
                ->findOrFail($fiscalYearId);
            $this->assertPeriodDoesNotOverlap($membership->company_id, $year->getKey(), $data['starts_on'], $data['ends_on']);

            $period = AccountingPeriod::create([
                ...$data,
                'company_id' => $membership->company_id,
                'fiscal_year_id' => $year->getKey(),
                'name' => trim($data['name']),
            ]);
            $this->audit($request, $membership, 'accounting_period_created', $period, null, $this->periodValues($period));

            return $period;
        });

        return response()->json(['period' => $period], 201);
    }

    public function updatePeriod(Request $request, int $periodId)
    {
        $membership = $this->manager($request);
        if (is_string($request->input('name'))) {
            $request->merge(['name' => trim($request->input('name'))]);
        }
        $period = AccountingPeriod::query()
            ->where('company_id', $membership->company_id)
            ->with('fiscalYear')
            ->findOrFail($periodId);
        $year = $period->fiscalYear;
        $data = $request->validate([
            'name' => [
                'sometimes',
                'required',
                'string',
                'max:100',
                Rule::unique('accounting_periods', 'name')
                    ->where('company_id', $membership->company_id)
                    ->where('fiscal_year_id', $year->getKey())
                    ->ignore($period->getKey()),
            ],
            'starts_on' => ['sometimes', 'required', 'date_format:Y-m-d'],
            'ends_on' => ['sometimes', 'required', 'date_format:Y-m-d'],
            // Closing/reopening goes through the period close workflow (request + independent approval).
            'is_open' => ['prohibited'],
        ], [
            'is_open.prohibited' => 'لا يُغيَّر فتح الفترة أو إقفالها من هنا؛ استخدم طلب الإقفال أو إعادة الفتح ليُعتمد من مستخدم مخوّل.',
        ]);
        if ($data === []) {
            throw ValidationException::withMessages(['period' => 'حدد حقلًا واحدًا على الأقل لتحديث الفترة.']);
        }

        $period = DB::transaction(function () use ($request, $membership, $periodId, $data) {
            $company = Company::query()->lockForUpdate()->findOrFail($membership->company_id);
            $this->ensureCompanySetupComplete($company);
            $period = AccountingPeriod::query()
                ->where('company_id', $membership->company_id)
                ->with('fiscalYear')
                ->lockForUpdate()
                ->findOrFail($periodId);
            $year = $period->fiscalYear;
            if ($period->status !== AccountingPeriod::STATUS_OPEN) {
                throw ValidationException::withMessages([
                    'period' => 'لا تُعدّل فترة مقفلة أو قيد مراجعة الإقفال؛ أعد فتحها عبر طلب معتمد أولًا.',
                ]);
            }
            $startsOn = $data['starts_on'] ?? $period->starts_on->toDateString();
            $endsOn = $data['ends_on'] ?? $period->ends_on->toDateString();
            if ($endsOn < $startsOn) {
                throw ValidationException::withMessages(['ends_on' => 'يجب أن يكون تاريخ النهاية بعد تاريخ البداية أو مساويًا له.']);
            }
            if ($startsOn < $year->starts_on->toDateString() || $endsOn > $year->ends_on->toDateString()) {
                throw ValidationException::withMessages(['starts_on' => 'يجب أن تقع الفترة بالكامل داخل سنتها المالية.']);
            }
            $this->assertPeriodDoesNotOverlap(
                $membership->company_id,
                $year->getKey(),
                $startsOn,
                $endsOn,
                $period->getKey()
            );
            if ($period->journalEntries()->where(fn ($query) => $query
                ->where('entry_date', '<', $startsOn)
                ->orWhere('entry_date', '>', $endsOn))->exists()) {
                throw ValidationException::withMessages([
                    'starts_on' => 'لا يمكن تغيير نطاق الفترة بما يخرج قيودًا محفوظة عنها.',
                ]);
            }

            $oldValues = $this->periodValues($period);
            $period->fill($data)->save();
            $this->audit($request, $membership, 'accounting_period_updated', $period, $oldValues, $this->periodValues($period));

            return $period;
        });

        return response()->json(['period' => $period], 200);
    }

    private function membership(Request $request): CompanyMembership
    {
        return $request->attributes->get('company_membership');
    }

    private function manager(Request $request): CompanyMembership
    {
        $membership = $this->membership($request);
        abort_unless($membership->hasPermission('manage_accounting_setup'), 403);

        return $membership;
    }

    private function ensureCompanySetupComplete(Company $company): void
    {
        abort_unless($company->setup_status === 'completed', 409, 'أكمل ملف المنشأة قبل إعداد دليل الحسابات والفترات.');
    }

    private function assertFiscalYearDoesNotOverlap(string $companyId, string $startsOn, string $endsOn, ?int $exceptId = null): void
    {
        $query = AccountingFiscalYear::query()
            ->where('company_id', $companyId)
            ->where('starts_on', '<=', $endsOn)
            ->where('ends_on', '>=', $startsOn);
        if ($exceptId !== null) {
            $query->where('id', '<>', $exceptId);
        }
        if ($query->exists()) {
            throw ValidationException::withMessages(['starts_on' => 'يتداخل نطاق التواريخ مع سنة مالية أخرى.']);
        }
    }

    private function assertPeriodDoesNotOverlap(
        string $companyId,
        int $fiscalYearId,
        string $startsOn,
        string $endsOn,
        ?int $exceptId = null
    ): void {
        $query = AccountingPeriod::query()
            ->where('company_id', $companyId)
            ->where('fiscal_year_id', $fiscalYearId)
            ->where('starts_on', '<=', $endsOn)
            ->where('ends_on', '>=', $startsOn);
        if ($exceptId !== null) {
            $query->where('id', '<>', $exceptId);
        }
        if ($query->exists()) {
            throw ValidationException::withMessages(['starts_on' => 'يتداخل نطاق التواريخ مع فترة أخرى في السنة المالية.']);
        }
    }

    private function wouldCreateCycle(AccountingAccount $account, int $parentId, string $companyId): bool
    {
        $parent = AccountingAccount::query()
            ->where('company_id', $companyId)
            ->find($parentId);

        while ($parent) {
            if ($parent->is($account)) {
                return true;
            }
            $parent = $parent->parent_account_id
                ? AccountingAccount::query()->where('company_id', $companyId)->find($parent->parent_account_id)
                : null;
        }

        return false;
    }

    private function accountValues(AccountingAccount $account): array
    {
        return $account->only([
            'code',
            'name_ar',
            'name_en',
            'category',
            'parent_account_id',
            'is_group',
            'is_active',
        ]);
    }

    private function fiscalYearValues(AccountingFiscalYear $year): array
    {
        return [
            'name' => $year->name,
            'starts_on' => $year->starts_on->toDateString(),
            'ends_on' => $year->ends_on->toDateString(),
        ];
    }

    private function periodValues(AccountingPeriod $period): array
    {
        return [
            'fiscal_year_id' => $period->fiscal_year_id,
            'name' => $period->name,
            'starts_on' => $period->starts_on->toDateString(),
            'ends_on' => $period->ends_on->toDateString(),
            'is_open' => $period->is_open,
            'status' => $period->status,
        ];
    }

    private function audit(
        Request $request,
        CompanyMembership $membership,
        string $action,
        AccountingAccount|AccountingFiscalYear|AccountingPeriod $entity,
        ?array $oldValues,
        array $newValues
    ): void {
        AuditLog::create([
            'user_id' => $request->user()->getKey(),
            'company_id' => $membership->company_id,
            'action' => $action,
            'entity_type' => $entity::class,
            'entity_id' => $entity->getKey(),
            'old_values_json' => $oldValues,
            'new_values_json' => $newValues,
            'ip_address' => $request->ip(),
        ]);
    }
}
