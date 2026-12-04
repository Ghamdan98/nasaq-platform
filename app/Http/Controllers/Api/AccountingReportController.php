<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AccountingAccount;
use App\Models\AccountingLedgerLine;
use App\Models\CompanyMembership;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;

class AccountingReportController extends Controller
{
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
