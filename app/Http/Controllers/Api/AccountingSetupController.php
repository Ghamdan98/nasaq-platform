<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AccountingAccount;
use App\Models\AccountingFiscalYear;
use App\Models\AccountingPeriod;
use App\Models\AuditLog;
use App\Models\Company;
use App\Models\CompanyMembership;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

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
            'is_open' => ['sometimes', 'required', 'boolean'],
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
            if (
                ! $period->is_open
                && ! ($data['is_open'] ?? false)
                && array_intersect(['name', 'starts_on', 'ends_on'], array_keys($data)) !== []
            ) {
                throw ValidationException::withMessages([
                    'is_open' => 'أعد فتح الفترة قبل تعديل اسمها أو نطاقها الزمني.',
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
