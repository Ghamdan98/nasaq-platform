<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AccountingAccount;
use App\Models\AccountingLedgerLine;
use App\Models\CompanyMembership;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

class AccountingReportController extends Controller
{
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

        $movements = AccountingLedgerLine::query()
            ->where('company_id', $companyId)
            ->where('entry_date', '<=', $data['to_date'])
            ->select('account_id')
            ->selectRaw(
                'SUM(CASE WHEN entry_date < ? AND side = ? THEN amount_minor ELSE 0 END) AS opening_debit_minor',
                [$data['from_date'], 'debit']
            )
            ->selectRaw(
                'SUM(CASE WHEN entry_date < ? AND side = ? THEN amount_minor ELSE 0 END) AS opening_credit_minor',
                [$data['from_date'], 'credit']
            )
            ->selectRaw(
                'SUM(CASE WHEN entry_date >= ? AND side = ? THEN amount_minor ELSE 0 END) AS period_debit_minor',
                [$data['from_date'], 'debit']
            )
            ->selectRaw(
                'SUM(CASE WHEN entry_date >= ? AND side = ? THEN amount_minor ELSE 0 END) AS period_credit_minor',
                [$data['from_date'], 'credit']
            )
            ->groupBy('account_id')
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
