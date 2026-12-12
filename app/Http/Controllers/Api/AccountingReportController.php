<?php

namespace App\Http\Controllers\Api;

use App\Exports\Accounting\AccountingReportSpreadsheet;
use App\Http\Controllers\Controller;
use App\Models\AccountingAccount;
use App\Models\AccountingLedgerLine;
use App\Models\Company;
use App\Models\CompanyMembership;
use App\Services\SystemSettingsService;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Mpdf\Mpdf;
use Mpdf\Output\Destination;

class AccountingReportController extends Controller
{
    public function exportTrialBalance(Request $request, string $format)
    {
        $this->assertFormat($format);
        $membership = $this->viewer($request);
        $data = $request->validate([
            'from_date' => ['required', 'date_format:Y-m-d'],
            'to_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:from_date'],
        ]);
        $data['header'] = $this->reportHeader($membership->company_id);
        $response = $this->trialBalance($request);
        $report = $response->getData(true);

        $columns = [
            ['key' => 'code', 'label' => 'رمز الحساب'],
            ['key' => 'name_ar', 'label' => 'اسم الحساب'],
            ['key' => 'opening_debit', 'label' => 'رصيد أول المدة مدين'],
            ['key' => 'opening_credit', 'label' => 'رصيد أول المدة دائن'],
            ['key' => 'period_debit', 'label' => 'حركة مدين'],
            ['key' => 'period_credit', 'label' => 'حركة دائن'],
            ['key' => 'closing_debit', 'label' => 'رصيد آخر المدة مدين'],
            ['key' => 'closing_credit', 'label' => 'رصيد آخر المدة دائن'],
        ];
        $moneyKeys = ['opening_debit', 'opening_credit', 'period_debit', 'period_credit', 'closing_debit', 'closing_credit'];
        $rows = array_map(fn (array $account) => [
            'code' => $account['code'],
            'name_ar' => $account['name_ar'],
            'opening_debit' => $account['opening_debit'],
            'opening_credit' => $account['opening_credit'],
            'period_debit' => $account['period_debit'],
            'period_credit' => $account['period_credit'],
            'closing_debit' => $account['closing_debit'],
            'closing_credit' => $account['closing_credit'],
        ], $report['accounts']);

        $totals = array_merge(['label' => 'الإجمالي'], array_intersect_key($report['totals'], array_flip($moneyKeys)));
        return $this->downloadReport(
            $format,
            'ميزان المراجعة',
            'trial-balance',
            $data['header'],
            ['من تاريخ' => $report['from_date'], 'إلى تاريخ' => $report['to_date']],
            $columns,
            $rows,
            $totals,
            $moneyKeys,
            [
                'balanced' => (bool) $report['totals']['is_balanced'],
                'text' => $report['totals']['is_balanced'] ? 'ميزان المراجعة متوازن.' : 'ميزان المراجعة غير متوازن؛ يجب مراجعة القيود المرحّلة.',
            ]
        );
    }

    public function exportGeneralLedger(Request $request, string $format)
    {
        $this->assertFormat($format);
        $membership = $this->viewer($request);
        $header = $this->reportHeader($membership->company_id);
        $response = $this->generalLedger($request);
        $report = $response->getData(true);

        $columns = [
            ['key' => 'entry_date', 'label' => 'التاريخ'],
            ['key' => 'entry_number', 'label' => 'رقم القيد'],
            ['key' => 'reference', 'label' => 'المرجع'],
            ['key' => 'description', 'label' => 'الوصف'],
            ['key' => 'debit', 'label' => 'مدين'],
            ['key' => 'credit', 'label' => 'دائن'],
            ['key' => 'balance_debit', 'label' => 'الرصيد مدين'],
            ['key' => 'balance_credit', 'label' => 'الرصيد دائن'],
        ];
        $moneyKeys = ['debit', 'credit', 'balance_debit', 'balance_credit'];
        $rows = array_map(fn (array $line) => [
            'entry_date' => $line['entry_date'],
            'entry_number' => $line['entry_number'] ?? '—',
            'reference' => $line['reference'] ?? '—',
            'description' => $line['description'] ?? '—',
            'debit' => $line['debit'],
            'credit' => $line['credit'],
            'balance_debit' => $line['balance_debit'],
            'balance_credit' => $line['balance_credit'],
        ], $report['lines']);
        $totals = [
            'label' => 'الإجمالي',
            'debit' => $report['period_debit'],
            'credit' => $report['period_credit'],
            'balance_debit' => $report['closing_debit'],
            'balance_credit' => $report['closing_credit'],
        ];

        return $this->downloadReport(
            $format,
            'دفتر الأستاذ العام',
            'general-ledger',
            $header,
            [
                'الحساب' => $report['account']['code'].' — '.$report['account']['name_ar'],
                'من تاريخ' => $report['from_date'],
                'إلى تاريخ' => $report['to_date'],
                'رصيد أول المدة مدين' => $report['opening_debit'],
                'رصيد أول المدة دائن' => $report['opening_credit'],
            ],
            $columns,
            $rows,
            $totals,
            $moneyKeys
        );
    }

    public function exportFinancialPosition(Request $request, string $format)
    {
        $this->assertFormat($format);
        $membership = $this->viewer($request);
        $response = $this->financialPosition($request);
        $report = $response->getData(true);
        $rows = [];
        foreach ([['الأصول', 'assets'], ['الالتزامات', 'liabilities'], ['حقوق الملكية', 'equity']] as [$sectionLabel, $sectionKey]) {
            foreach ($report['sections'][$sectionKey] as $account) {
                $rows[] = [
                    'section' => $sectionLabel,
                    'code' => $account['code'],
                    'name_ar' => $account['name_ar'],
                    'amount' => $account['amount'],
                ];
            }
        }
        $columns = [
            ['key' => 'section', 'label' => 'القسم'],
            ['key' => 'code', 'label' => 'رمز الحساب'],
            ['key' => 'name_ar', 'label' => 'الحساب'],
            ['key' => 'amount', 'label' => 'المبلغ'],
        ];
        $totals = [
            'label' => 'الأصول / الالتزامات وحقوق الملكية',
            'amount' => $report['totals']['assets'].' / '.$report['totals']['liabilities_and_equity'],
        ];

        return $this->downloadReport(
            $format,
            'قائمة المركز المالي',
            'financial-position',
            $this->reportHeader($membership->company_id),
            ['حتى تاريخ' => $report['as_of_date']],
            $columns,
            $rows,
            $totals,
            ['amount'],
            [
                'balanced' => (bool) $report['totals']['is_balanced'],
                'text' => $report['totals']['is_balanced']
                    ? 'قائمة المركز المالي متوازنة.'
                    : 'قائمة المركز المالي غير متوازنة؛ الفرق '.$report['totals']['difference'],
            ],
            $report['notice'] ?? null
        );
    }

    public function exportIncomeStatement(Request $request, string $format)
    {
        $this->assertFormat($format);
        $membership = $this->viewer($request);
        $response = $this->incomeStatement($request);
        $report = $response->getData(true);
        $rows = [];
        foreach (['revenue' => 'الإيرادات', 'expense' => 'المصروفات'] as $sectionKey => $sectionLabel) {
            foreach ($report['sections'][$sectionKey] as $account) {
                $rows[] = [
                    'section' => $sectionLabel,
                    'code' => $account['code'],
                    'name_ar' => $account['name_ar'],
                    'amount' => $account['amount'],
                ];
            }
        }
        $columns = [
            ['key' => 'section', 'label' => 'القسم'],
            ['key' => 'code', 'label' => 'رمز الحساب'],
            ['key' => 'name_ar', 'label' => 'الحساب'],
            ['key' => 'amount', 'label' => 'المبلغ'],
        ];
        $totals = [
            'label' => 'صافي الدخل',
            'amount' => $report['totals']['net_income'],
        ];

        return $this->downloadReport(
            $format,
            'قائمة الدخل',
            'income-statement',
            $this->reportHeader($membership->company_id),
            ['من تاريخ' => $report['from_date'], 'إلى تاريخ' => $report['to_date']],
            $columns,
            $rows,
            $totals,
            ['amount'],
            [
                'balanced' => (bool) $report['totals']['is_profit'],
                'text' => 'إجمالي الإيرادات '.$report['totals']['revenue'].' · إجمالي المصروفات '.$report['totals']['expense'].' · صافي الدخل '.$report['totals']['net_income'],
            ],
            $report['notice'] ?? null
        );
    }

    public function financialPosition(Request $request)
    {
        $membership = $this->viewer($request);
        $data = $request->validate([
            'as_of_date' => ['required', 'date_format:Y-m-d'],
        ]);
        $companyId = $membership->company_id;

        $accounts = AccountingAccount::query()
            ->where('company_id', $companyId)
            ->whereIn('category', ['asset', 'liability', 'equity'])
            ->orderBy('code')
            ->get(['id', 'code', 'name_ar', 'category', 'parent_account_id', 'is_group', 'is_active']);

        $totalsByAccount = array_fill_keys($accounts->pluck('id')->all(), 0);
        $movements = AccountingLedgerLine::query()
            ->join('accounting_journal_entries as report_entries', function ($join) {
                $join->on('report_entries.id', '=', 'accounting_ledger_lines.journal_entry_id')
                    ->on('report_entries.company_id', '=', 'accounting_ledger_lines.company_id');
            })
            ->where('accounting_ledger_lines.company_id', $companyId)
            ->where('report_entries.status', 'posted')
            ->where('accounting_ledger_lines.entry_date', '<=', $data['as_of_date'])
            ->select('accounting_ledger_lines.account_id')
            ->selectRaw("SUM(CASE WHEN accounting_ledger_lines.side = 'debit' THEN accounting_ledger_lines.amount_minor ELSE -accounting_ledger_lines.amount_minor END) AS net_minor")
            ->groupBy('accounting_ledger_lines.account_id')
            ->get();

        $accountsById = $accounts->keyBy(fn (AccountingAccount $account) => (int) $account->getKey());
        foreach ($movements as $movement) {
            $accountId = (int) $movement->account_id;
            $visited = [];
            $currentId = $accountId;
            while (isset($totalsByAccount[$currentId]) && ! isset($visited[$currentId])) {
                $visited[$currentId] = true;
                $totalsByAccount[$currentId] += (int) $movement->net_minor;
                $parentId = $accountsById[$currentId]->parent_account_id;
                $currentId = $parentId === null ? null : (int) $parentId;
            }
        }

        $sections = [
            'assets' => [],
            'liabilities' => [],
            'equity' => [],
        ];
        $assetMinor = 0;
        $liabilityMinor = 0;
        $equityMinor = 0;

        foreach ($accounts as $account) {
            $netMinor = $totalsByAccount[(int) $account->getKey()] ?? 0;
            $displayMinor = in_array($account->category, ['liability', 'equity'], true)
                ? -$netMinor
                : $netMinor;
            if ($account->category === 'asset') {
                $assetMinor += $account->is_group ? 0 : $displayMinor;
            } elseif ($account->category === 'liability') {
                $liabilityMinor += $account->is_group ? 0 : $displayMinor;
            } elseif ($account->category === 'equity') {
                $equityMinor += $account->is_group ? 0 : $displayMinor;
            }

            $row = [
                'id' => $account->getKey(),
                'code' => $account->code,
                'name_ar' => $account->name_ar,
                'is_group' => $account->is_group,
                'is_active' => $account->is_active,
                'level' => $this->accountLevel($account, $accountsById),
                'amount' => $this->formatMinor($displayMinor),
            ];
            $sections[$account->category === 'asset' ? 'assets' : ($account->category === 'liability' ? 'liabilities' : 'equity')][] = $row;
        }

        $liabilitiesAndEquityMinor = $liabilityMinor + $equityMinor;

        return response()->json([
            'as_of_date' => $data['as_of_date'],
            'header' => $this->reportHeader($companyId),
            'sections' => $sections,
            'totals' => [
                'assets' => $this->formatMinor($assetMinor),
                'liabilities' => $this->formatMinor($liabilityMinor),
                'equity' => $this->formatMinor($equityMinor),
                'liabilities_and_equity' => $this->formatMinor($liabilitiesAndEquityMinor),
                'difference' => $this->formatMinor($assetMinor - $liabilitiesAndEquityMinor),
                'is_balanced' => $assetMinor === $liabilitiesAndEquityMinor,
            ],
            'notice' => 'قائمة أولية مبنية على فئات دليل الحسابات؛ الأرباح والخسائر غير المرحلة ومخصصات نهاية الفترة تحتاج معالجة محاسبية مستقلة.',
        ]);
    }

    public function incomeStatement(Request $request)
    {
        $membership = $this->viewer($request);
        $data = $request->validate([
            'from_date' => ['required', 'date_format:Y-m-d'],
            'to_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:from_date'],
        ]);
        $companyId = $membership->company_id;

        $accounts = AccountingAccount::query()
            ->where('company_id', $companyId)
            ->whereIn('category', ['revenue', 'expense'])
            ->orderBy('code')
            ->get(['id', 'code', 'name_ar', 'category', 'parent_account_id', 'is_group', 'is_active']);

        $totalsByAccount = array_fill_keys($accounts->pluck('id')->all(), 0);
        $movements = AccountingLedgerLine::query()
            ->join('accounting_journal_entries as report_entries', function ($join) {
                $join->on('report_entries.id', '=', 'accounting_ledger_lines.journal_entry_id')
                    ->on('report_entries.company_id', '=', 'accounting_ledger_lines.company_id');
            })
            ->where('accounting_ledger_lines.company_id', $companyId)
            ->where('report_entries.status', 'posted')
            ->whereBetween('accounting_ledger_lines.entry_date', [$data['from_date'], $data['to_date']])
            ->select('accounting_ledger_lines.account_id')
            ->selectRaw("SUM(CASE WHEN accounting_ledger_lines.side = 'debit' THEN accounting_ledger_lines.amount_minor ELSE -accounting_ledger_lines.amount_minor END) AS net_minor")
            ->groupBy('accounting_ledger_lines.account_id')
            ->get();

        $accountsById = $accounts->keyBy(fn (AccountingAccount $account) => (int) $account->getKey());
        foreach ($movements as $movement) {
            $accountId = (int) $movement->account_id;
            $visited = [];
            $currentId = $accountId;
            while (isset($totalsByAccount[$currentId]) && ! isset($visited[$currentId])) {
                $visited[$currentId] = true;
                $totalsByAccount[$currentId] += (int) $movement->net_minor;
                $parentId = $accountsById[$currentId]->parent_account_id;
                $currentId = $parentId === null ? null : (int) $parentId;
            }
        }

        $revenueMinor = 0;
        $expenseMinor = 0;
        $sections = ['revenue' => [], 'expense' => []];
        foreach ($accounts as $account) {
            $netMinor = $totalsByAccount[(int) $account->getKey()] ?? 0;
            $displayMinor = $account->category === 'revenue' ? -$netMinor : $netMinor;
            if ($account->category === 'revenue') {
                $revenueMinor += $account->is_group ? 0 : $displayMinor;
            } else {
                $expenseMinor += $account->is_group ? 0 : $displayMinor;
            }
            $sections[$account->category][] = [
                'id' => $account->getKey(),
                'code' => $account->code,
                'name_ar' => $account->name_ar,
                'is_group' => $account->is_group,
                'is_active' => $account->is_active,
                'level' => $this->accountLevel($account, $accountsById),
                'amount' => $this->formatMinor($displayMinor),
            ];
        }

        $netIncomeMinor = $revenueMinor - $expenseMinor;

        return response()->json([
            'from_date' => $data['from_date'],
            'to_date' => $data['to_date'],
            'header' => $this->reportHeader($companyId),
            'sections' => $sections,
            'totals' => [
                'revenue' => $this->formatMinor($revenueMinor),
                'expense' => $this->formatMinor($expenseMinor),
                'net_income' => $this->formatMinor($netIncomeMinor),
                'is_profit' => $netIncomeMinor >= 0,
            ],
            'notice' => 'قائمة أولية حسب فئات دليل الحسابات؛ التسويات والإغلاقات ودليل الربط المحدد بالإطار لم تُنشأ بعد.',
        ]);
    }

    public function generalLedger(Request $request)
    {
        $membership = $this->viewer($request);
        $companyId = $membership->company_id;
        $data = $request->validate([
            'account_id' => [
                'required',
                'integer',
                Rule::exists('accounting_accounts', 'id')->where(fn ($query) => $query
                    ->where('company_id', $companyId)
                    ->where('is_group', false)),
            ],
            'from_date' => ['required', 'date_format:Y-m-d'],
            'to_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:from_date'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $page = (int) ($data['page'] ?? 1);
        $perPage = (int) ($data['per_page'] ?? 50);
        $account = AccountingAccount::query()
            ->where('company_id', $companyId)
            ->findOrFail($data['account_id']);

        $baseQuery = AccountingLedgerLine::query()
            ->where('company_id', $companyId)
            ->where('account_id', $account->id)
            ->whereHas('journalEntry', fn ($query) => $query->where('status', 'posted'));

        $hasOpeningSource = Schema::hasColumn('accounting_journal_entries', 'source_type');
        $openingQuery = clone $baseQuery;
        if ($hasOpeningSource) {
            $openingQuery->where(function ($query) use ($data) {
                $query->where('entry_date', '<', $data['from_date'])
                    ->orWhere(function ($openingOnStart) use ($data) {
                        $openingOnStart->where('entry_date', $data['from_date'])
                            ->whereHas('journalEntry', fn ($entry) => $entry->where('source_type', 'opening_balance'));
                    });
            });
        } else {
            $openingQuery->where('entry_date', '<', $data['from_date']);
        }
        $openingMinor = (int) $openingQuery
            ->selectRaw("COALESCE(SUM(CASE WHEN side = 'debit' THEN amount_minor ELSE -amount_minor END), 0) AS balance_minor")
            ->value('balance_minor');

        $periodQuery = (clone $baseQuery)
            ->whereBetween('entry_date', [$data['from_date'], $data['to_date']]);
        if ($hasOpeningSource) {
            $periodQuery->where(function ($query) use ($data) {
                $query->where('entry_date', '!=', $data['from_date'])
                    ->orWhereHas('journalEntry', fn ($entry) => $entry->where(function ($source) {
                        $source->whereNull('source_type')->orWhere('source_type', '!=', 'opening_balance');
                    }));
            });
        }
        $total = (clone $periodQuery)->count();
        $lines = (clone $periodQuery)
            ->with(['journalEntry:id,company_id,description,reference,reversal_of_id,posted_reversal_of_id'])
            ->orderBy('entry_date')
            ->orderBy('entry_number')
            ->orderBy('journal_entry_line_id')
            ->forPage($page, $perPage)
            ->get();

        $runningMinor = $openingMinor;
        if ($lines->isNotEmpty()) {
            $first = $lines->first();
            $priorPageMovement = (int) (clone $periodQuery)
                ->where(function ($query) use ($first) {
                    $query->where('entry_date', '<', $first->entry_date)
                        ->orWhere(function ($sameDate) use ($first) {
                            $sameDate->where('entry_date', $first->entry_date)
                                ->where('entry_number', '<', $first->entry_number);
                        })
                        ->orWhere(function ($sameEntry) use ($first) {
                            $sameEntry->where('entry_date', $first->entry_date)
                                ->where('entry_number', $first->entry_number)
                                ->where('journal_entry_line_id', '<', $first->journal_entry_line_id);
                        });
                })
                ->selectRaw("COALESCE(SUM(CASE WHEN side = 'debit' THEN amount_minor ELSE -amount_minor END), 0) AS balance_minor")
                ->value('balance_minor');
            $runningMinor += $priorPageMovement;
        } else {
            $runningMinor += (int) (clone $periodQuery)
                ->selectRaw("COALESCE(SUM(CASE WHEN side = 'debit' THEN amount_minor ELSE -amount_minor END), 0) AS balance_minor")
                ->value('balance_minor');
        }

        $rows = $lines->map(function (AccountingLedgerLine $line) use (&$runningMinor) {
            $amountMinor = (int) $line->amount_minor;
            $runningMinor += $line->side === 'debit' ? $amountMinor : -$amountMinor;
            $entry = $line->journalEntry;

            return [
                'id' => $line->id,
                'entry_date' => $line->entry_date->format('Y-m-d'),
                'entry_number' => $line->entry_number,
                'journal_entry_id' => $line->journal_entry_id,
                'reference' => $entry?->reference,
                'description' => $line->description ?: $entry?->description,
                'side' => $line->side,
                'debit' => $line->side === 'debit' ? $this->formatMinor($amountMinor) : '0.00',
                'credit' => $line->side === 'credit' ? $this->formatMinor($amountMinor) : '0.00',
                'balance_debit' => $this->formatMinor(max(0, $runningMinor)),
                'balance_credit' => $this->formatMinor(max(0, -$runningMinor)),
                'is_reversal' => $entry?->reversal_of_id !== null,
                'is_reversed_entry' => $entry?->posted_reversal_of_id !== null,
            ];
        })->values();

        $periodDebitMinor = (int) (clone $periodQuery)->where('side', 'debit')->sum('amount_minor');
        $periodCreditMinor = (int) (clone $periodQuery)->where('side', 'credit')->sum('amount_minor');
        $closingMinor = $openingMinor + $periodDebitMinor - $periodCreditMinor;

        return response()->json([
            'account' => [
                'id' => $account->id,
                'code' => $account->code,
                'name_ar' => $account->name_ar,
                'category' => $account->category,
            ],
            'header' => $this->reportHeader($companyId),
            'from_date' => $data['from_date'],
            'to_date' => $data['to_date'],
            'opening_debit' => $this->formatMinor(max(0, $openingMinor)),
            'opening_credit' => $this->formatMinor(max(0, -$openingMinor)),
            'period_debit' => $this->formatMinor($periodDebitMinor),
            'period_credit' => $this->formatMinor($periodCreditMinor),
            'closing_debit' => $this->formatMinor(max(0, $closingMinor)),
            'closing_credit' => $this->formatMinor(max(0, -$closingMinor)),
            'lines' => $rows,
            'pagination' => [
                'page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'last_page' => max(1, (int) ceil($total / $perPage)),
            ],
        ]);
    }

    public function trialBalance(Request $request)
    {
        $membership = $this->viewer($request);
        $data = $request->validate([
            'from_date' => ['required', 'date_format:Y-m-d'],
            'to_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:from_date'],
        ]);
        $companyId = $membership->company_id;

        $accounts = AccountingAccount::query()
            ->where('company_id', $companyId)
            ->orderBy('code')
            ->get(['id', 'code', 'name_ar', 'category', 'parent_account_id', 'is_group', 'is_active']);
        $accountsById = $accounts->keyBy(fn (AccountingAccount $account) => (int) $account->getKey());
        $accountTotals = [];
        foreach ($accounts as $account) {
            $accountTotals[(int) $account->getKey()] = [
                'opening_minor' => 0,
                'debit_minor' => 0,
                'credit_minor' => 0,
            ];
        }

        $hasOpeningSource = Schema::hasColumn('accounting_journal_entries', 'source_type');
        $movementQuery = AccountingLedgerLine::query();
        if ($hasOpeningSource) {
            $movementQuery->join('accounting_journal_entries as report_entries', function ($join) {
                $join->on('report_entries.id', '=', 'accounting_ledger_lines.journal_entry_id')
                    ->on('report_entries.company_id', '=', 'accounting_ledger_lines.company_id');
            })
                ->where('accounting_ledger_lines.company_id', $companyId)
                ->where('report_entries.status', 'posted')
                ->where('accounting_ledger_lines.entry_date', '<=', $data['to_date'])
                ->select('accounting_ledger_lines.account_id')
                ->selectRaw(
                    "SUM(CASE WHEN (accounting_ledger_lines.entry_date < ? OR (accounting_ledger_lines.entry_date = ? AND report_entries.source_type = 'opening_balance')) AND accounting_ledger_lines.side = ? THEN accounting_ledger_lines.amount_minor ELSE 0 END) AS opening_debit_minor",
                    [$data['from_date'], $data['from_date'], 'debit']
                )
                ->selectRaw(
                    "SUM(CASE WHEN (accounting_ledger_lines.entry_date < ? OR (accounting_ledger_lines.entry_date = ? AND report_entries.source_type = 'opening_balance')) AND accounting_ledger_lines.side = ? THEN accounting_ledger_lines.amount_minor ELSE 0 END) AS opening_credit_minor",
                    [$data['from_date'], $data['from_date'], 'credit']
                )
                ->selectRaw(
                    "SUM(CASE WHEN accounting_ledger_lines.entry_date >= ? AND (accounting_ledger_lines.entry_date != ? OR report_entries.source_type IS NULL OR report_entries.source_type != 'opening_balance') AND accounting_ledger_lines.side = ? THEN accounting_ledger_lines.amount_minor ELSE 0 END) AS period_debit_minor",
                    [$data['from_date'], $data['from_date'], 'debit']
                )
                ->selectRaw(
                    "SUM(CASE WHEN accounting_ledger_lines.entry_date >= ? AND (accounting_ledger_lines.entry_date != ? OR report_entries.source_type IS NULL OR report_entries.source_type != 'opening_balance') AND accounting_ledger_lines.side = ? THEN accounting_ledger_lines.amount_minor ELSE 0 END) AS period_credit_minor",
                    [$data['from_date'], $data['from_date'], 'credit']
                )
                ->groupBy('accounting_ledger_lines.account_id');
        } else {
            $movementQuery->where('company_id', $companyId)
                ->where('entry_date', '<=', $data['to_date'])
                ->select('account_id')
                ->selectRaw('SUM(CASE WHEN entry_date < ? AND side = ? THEN amount_minor ELSE 0 END) AS opening_debit_minor', [$data['from_date'], 'debit'])
                ->selectRaw('SUM(CASE WHEN entry_date < ? AND side = ? THEN amount_minor ELSE 0 END) AS opening_credit_minor', [$data['from_date'], 'credit'])
                ->selectRaw('SUM(CASE WHEN entry_date >= ? AND side = ? THEN amount_minor ELSE 0 END) AS period_debit_minor', [$data['from_date'], 'debit'])
                ->selectRaw('SUM(CASE WHEN entry_date >= ? AND side = ? THEN amount_minor ELSE 0 END) AS period_credit_minor', [$data['from_date'], 'credit'])
                ->groupBy('account_id');
        }

        $movements = $movementQuery
            ->get();

        $grandOpeningDebitMinor = 0;
        $grandOpeningCreditMinor = 0;
        $grandDebitMinor = 0;
        $grandCreditMinor = 0;
        $grandClosingDebitMinor = 0;
        $grandClosingCreditMinor = 0;
        foreach ($movements as $movement) {
            $accountId = (int) $movement->account_id;
            $directTotals = [
                'opening_minor' => (int) $movement->opening_debit_minor - (int) $movement->opening_credit_minor,
                'debit_minor' => (int) $movement->period_debit_minor,
                'credit_minor' => (int) $movement->period_credit_minor,
            ];
            $closingMinor = $directTotals['opening_minor'] + $directTotals['debit_minor'] - $directTotals['credit_minor'];
            $grandOpeningDebitMinor += max(0, $directTotals['opening_minor']);
            $grandOpeningCreditMinor += max(0, -$directTotals['opening_minor']);
            $grandDebitMinor += $directTotals['debit_minor'];
            $grandCreditMinor += $directTotals['credit_minor'];
            $grandClosingDebitMinor += max(0, $closingMinor);
            $grandClosingCreditMinor += max(0, -$closingMinor);

            $visited = [];
            $currentId = $accountId;
            while (isset($accountTotals[$currentId]) && ! isset($visited[$currentId])) {
                $visited[$currentId] = true;
                foreach ($directTotals as $key => $value) {
                    $accountTotals[$currentId][$key] += $value;
                }
                $parentId = $accountsById[$currentId]->parent_account_id;
                $currentId = $parentId === null ? null : (int) $parentId;
                if ($currentId === null) {
                    break;
                }
            }
        }

        $rows = $accounts->map(function (AccountingAccount $account) use ($accountsById, $accountTotals) {
            $totals = $accountTotals[(int) $account->getKey()];
            $closingMinor = $totals['opening_minor'] + $totals['debit_minor'] - $totals['credit_minor'];

            return [
                'id' => $account->getKey(),
                'code' => $account->code,
                'name_ar' => $account->name_ar,
                'category' => $account->category,
                'parent_account_id' => $account->parent_account_id,
                'is_group' => $account->is_group,
                'is_active' => $account->is_active,
                'level' => $this->accountLevel($account, $accountsById),
                'opening_debit' => $this->formatMinor(max(0, $totals['opening_minor'])),
                'opening_credit' => $this->formatMinor(max(0, -$totals['opening_minor'])),
                'period_debit' => $this->formatMinor($totals['debit_minor']),
                'period_credit' => $this->formatMinor($totals['credit_minor']),
                'closing_debit' => $this->formatMinor(max(0, $closingMinor)),
                'closing_credit' => $this->formatMinor(max(0, -$closingMinor)),
            ];
        })->values();
        return response()->json([
            'from_date' => $data['from_date'],
            'to_date' => $data['to_date'],
            'header' => $this->reportHeader($companyId),
            'accounts' => $rows,
            'totals' => [
                'opening_debit' => $this->formatMinor($grandOpeningDebitMinor),
                'opening_credit' => $this->formatMinor($grandOpeningCreditMinor),
                'period_debit' => $this->formatMinor($grandDebitMinor),
                'period_credit' => $this->formatMinor($grandCreditMinor),
                'closing_debit' => $this->formatMinor($grandClosingDebitMinor),
                'closing_credit' => $this->formatMinor($grandClosingCreditMinor),
                'is_balanced' => $grandClosingDebitMinor === $grandClosingCreditMinor,
            ],
        ]);
    }

    private function assertFormat(string $format): void
    {
        abort_unless(in_array($format, ['xlsx', 'pdf'], true), 404);
    }

    private function reportHeader(string $companyId): array
    {
        $company = Company::query()->find($companyId);
        $settings = app(SystemSettingsService::class)->reportBranding();
        $logoPath = $settings['logo_path'] ?? null;
        $logoId = $settings['settings']['branding.print_logo'] ?? ($settings['settings']['branding.logo'] ?? null);

        return [
            'company' => $company ? [
                'legal_name' => $company->legal_name ?: null,
                'trade_name' => $company->trade_name ?: null,
                'commercial_registration_number' => $company->commercial_registration_number ?: null,
                'phone' => $company->phone ?: null,
                'contact_email' => $company->contact_email ?: null,
                'address' => $company->address ?: null,
            ] : [],
            'logo_path' => $logoPath,
            'logo_url' => $logoPath && $logoId ? '/api/system/branding/'.$logoId : null,
            'footer' => $settings['settings']['reports.footer'] ?? '',
        ];
    }

    private function downloadReport(
        string $format,
        string $title,
        string $slug,
        array $header,
        array $period,
        array $columns,
        array $rows,
        array $totals = [],
        array $moneyKeys = [],
        ?array $status = null,
        ?string $notice = null
    ) {
        $filename = $slug.'-'.now()->format('Ymd-His').'.'.$format;
        if ($format === 'xlsx') {
            $contents = (new AccountingReportSpreadsheet(
                $title,
                $header,
                $period,
                $columns,
                $rows,
                $totals,
                array_map(fn ($key) => array_search($key, array_column($columns, 'key'), true) + 1, $moneyKeys)
            ))->contents();

            return response($contents, 200, [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'Content-Disposition' => 'attachment; filename="'.$filename.'"',
                'X-Content-Type-Options' => 'nosniff',
            ]);
        }

        $html = view('exports.accounting-report-pdf', compact(
            'title',
            'header',
            'period',
            'columns',
            'rows',
            'totals',
            'moneyKeys',
            'status',
            'notice'
        ))->render();
        $settings = app(SystemSettingsService::class);
        $mpdf = new Mpdf([
            'mode' => 'utf-8',
            'format' => $settings->get('reports.paper'),
            'orientation' => 'L',
            'default_font' => 'dejavusans',
            'autoScriptToLang' => true,
            'autoLangToFont' => true,
            'useOTL' => 0xFF,
            'useKashida' => 75,
            'tempDir' => storage_path('framework/cache/mpdf'),
        ]);
        $mpdf->SetDirectionality('rtl');
        $mpdf->SetTitle($title);
        $mpdf->WriteHTML($html);
        $contents = $mpdf->Output('', Destination::STRING_RETURN);

        return response($contents, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function accountLevel(AccountingAccount $account, Collection $accountsById): int
    {
        $level = 0;
        $visited = [(int) $account->getKey() => true];
        $parentId = $account->parent_account_id === null ? null : (int) $account->parent_account_id;

        while ($parentId !== null && isset($accountsById[$parentId]) && ! isset($visited[$parentId])) {
            $visited[$parentId] = true;
            $level++;
            $parentId = $accountsById[$parentId]->parent_account_id === null
                ? null
                : (int) $accountsById[$parentId]->parent_account_id;
        }

        return $level;
    }

    private function formatMinor(int $minor): string
    {
        $absolute = abs($minor);

        return intdiv($absolute, 100).'.'.str_pad((string) ($absolute % 100), 2, '0', STR_PAD_LEFT);
    }

    private function viewer(Request $request): CompanyMembership
    {
        $membership = $request->attributes->get('company_membership');
        abort_unless(
            $membership instanceof CompanyMembership
                && ($membership->hasPermission('view_accounting_journals')
                    || $membership->hasPermission('manage_accounting_journals')),
            403
        );

        return $membership;
    }
}
