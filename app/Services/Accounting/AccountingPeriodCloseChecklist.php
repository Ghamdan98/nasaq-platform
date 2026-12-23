<?php

namespace App\Services\Accounting;

use App\Models\AccountingJournalEntry;
use App\Models\AccountingJournalEntryLine;
use App\Models\AccountingLedgerLine;
use App\Models\AccountingOpeningBalanceBatch;
use App\Models\AccountingPeriod;
use App\Models\AccountingPeriodCloseRequest;

/**
 * Server-side checks run before a period close or reopen request, and again under lock at approval.
 * See docs/ACCOUNTING_PERIOD_CLOSE_DESIGN.md §5 and §7 for the approved rules.
 */
class AccountingPeriodCloseChecklist
{
    public const BLOCKING = 'blocking';

    public const WARNING = 'warning';

    /**
     * @return array{action: string, period_id: int, can_proceed: bool, checks: list<array{key: string, severity: string, passed: bool, count: int, message: string}>}
     */
    public function evaluate(AccountingPeriod $period, string $action): array
    {
        $checks = $action === AccountingPeriodCloseRequest::ACTION_REOPEN
            ? $this->reopenChecks($period)
            : $this->closeChecks($period);

        return [
            'action' => $action,
            'period_id' => $period->getKey(),
            'evaluated_at' => now()->toIso8601String(),
            'can_proceed' => collect($checks)
                ->every(fn (array $check) => $check['passed'] || $check['severity'] !== self::BLOCKING),
            'checks' => $checks,
        ];
    }

    private function closeChecks(AccountingPeriod $period): array
    {
        $checks = [];

        $stateOk = in_array($period->status, [AccountingPeriod::STATUS_OPEN, AccountingPeriod::STATUS_CLOSING_REVIEW], true);
        $checks[] = $this->check('period_state', self::BLOCKING, $stateOk, $stateOk ? 0 : 1,
            $stateOk ? 'الفترة مفتوحة ويمكن طلب إقفالها.' : 'الفترة مقفلة بالفعل.');

        $pending = $this->entriesInPeriod($period)
            ->whereIn('status', [AccountingJournalEntry::STATUS_PENDING_REVIEW, AccountingJournalEntry::STATUS_APPROVED])
            ->count();
        $checks[] = $this->check('pending_unposted_entries', self::BLOCKING, $pending === 0, $pending,
            $pending === 0
                ? 'لا توجد قيود بانتظار المراجعة أو معتمدة غير مرحّلة.'
                : 'توجد قيود بانتظار المراجعة أو معتمدة غير مرحّلة؛ رحّلها أو أعدها أو ارفضها أولًا.');

        $debit = (int) $this->ledgerInPeriod($period)->where('side', 'debit')->sum('amount_minor');
        $credit = (int) $this->ledgerInPeriod($period)->where('side', 'credit')->sum('amount_minor');
        $checks[] = $this->check('ledger_balanced', self::BLOCKING, $debit === $credit, $debit === $credit ? 0 : 1,
            $debit === $credit
                ? 'مجموع المدين يساوي مجموع الدائن في دفتر الأستاذ للفترة.'
                : 'دفتر الأستاذ للفترة غير متوازن؛ هذا خلل في البيانات ويحتاج فحصًا فنيًا.');

        $postedLines = AccountingJournalEntryLine::query()
            ->where('company_id', $period->company_id)
            ->whereIn('journal_entry_id', $this->entriesInPeriod($period)
                ->where('status', AccountingJournalEntry::STATUS_POSTED)
                ->select('id'))
            ->count();
        $ledgerLines = $this->ledgerInPeriod($period)->count();
        $checks[] = $this->check('ledger_matches_posted_entries', self::BLOCKING, $postedLines === $ledgerLines,
            abs($postedLines - $ledgerLines),
            $postedLines === $ledgerLines
                ? 'بنود دفتر الأستاذ تطابق بنود القيود المرحّلة.'
                : 'عدد بنود دفتر الأستاذ لا يطابق بنود القيود المرحّلة؛ هذا خلل في البيانات ويحتاج فحصًا فنيًا.');

        $earlierOpen = $this->periodsInYear($period)
            ->where('starts_on', '<', $period->starts_on->toDateString())
            ->where('status', '!=', AccountingPeriod::STATUS_CLOSED)
            ->count();
        $checks[] = $this->check('previous_periods_closed', self::BLOCKING, $earlierOpen === 0, $earlierOpen,
            $earlierOpen === 0
                ? 'الفترات السابقة في السنة نفسها مقفلة.'
                : 'أقفل الفترات السابقة في السنة نفسها أولًا؛ الإقفال يتم بالتسلسل.');

        $unfinished = $this->entriesInPeriod($period)
            ->whereIn('status', [AccountingJournalEntry::STATUS_DRAFT, AccountingJournalEntry::STATUS_RETURNED])
            ->count();
        $checks[] = $this->check('draft_entries', self::WARNING, $unfinished === 0, $unfinished,
            $unfinished === 0
                ? 'لا توجد مسودات أو قيود معادة للتعديل.'
                : 'توجد مسودات أو قيود معادة للتعديل ستبقى مجمّدة بعد الإقفال حتى إعادة الفتح أو الإلغاء.');

        $isFirstPeriod = ! $this->periodsInYear($period)
            ->where('starts_on', '<', $period->starts_on->toDateString())
            ->exists();
        if ($isFirstPeriod) {
            $openingPosted = AccountingOpeningBalanceBatch::query()
                ->where('company_id', $period->company_id)
                ->where('fiscal_year_id', $period->fiscal_year_id)
                ->whereHas('journalEntry', fn ($query) => $query->where('status', AccountingJournalEntry::STATUS_POSTED))
                ->exists();
            $checks[] = $this->check('opening_balance_posted', self::WARNING, $openingPosted, $openingPosted ? 0 : 1,
                $openingPosted
                    ? 'قيد الأرصدة الافتتاحية للسنة مرحّل.'
                    : 'لا يوجد قيد أرصدة افتتاحية مرحّل لهذه السنة؛ تأكد أن هذا مقصود.');
        }

        return $checks;
    }

    private function reopenChecks(AccountingPeriod $period): array
    {
        $checks = [];

        $closed = $period->status === AccountingPeriod::STATUS_CLOSED;
        $checks[] = $this->check('period_state', self::BLOCKING, $closed, $closed ? 0 : 1,
            $closed ? 'الفترة مقفلة ويمكن طلب إعادة فتحها.' : 'الفترة ليست مقفلة.');

        $laterClosed = $this->periodsInYear($period)
            ->where('starts_on', '>', $period->starts_on->toDateString())
            ->where('status', AccountingPeriod::STATUS_CLOSED)
            ->count();
        $checks[] = $this->check('latest_closed_period', self::BLOCKING, $laterClosed === 0, $laterClosed,
            $laterClosed === 0
                ? 'هذه آخر فترة مقفلة في السنة.'
                : 'لا يُعاد فتح إلا آخر فترة مقفلة؛ أعد فتح الفترات اللاحقة أولًا.');

        return $checks;
    }

    private function entriesInPeriod(AccountingPeriod $period)
    {
        return AccountingJournalEntry::query()
            ->where('company_id', $period->company_id)
            ->where('period_id', $period->getKey());
    }

    private function ledgerInPeriod(AccountingPeriod $period)
    {
        return AccountingLedgerLine::query()
            ->where('company_id', $period->company_id)
            ->where('period_id', $period->getKey());
    }

    private function periodsInYear(AccountingPeriod $period)
    {
        return AccountingPeriod::query()
            ->where('company_id', $period->company_id)
            ->where('fiscal_year_id', $period->fiscal_year_id)
            ->whereKeyNot($period->getKey());
    }

    private function check(string $key, string $severity, bool $passed, int $count, string $message): array
    {
        return compact('key', 'severity', 'passed', 'count', 'message');
    }
}
