<?php

namespace App\Services\Accounting;

use App\Models\AccountingAccount;
use App\Models\AccountingJournalEntry;
use App\Models\AccountingJournalEntryLine;
use App\Models\AccountingPeriod;
use Illuminate\Validation\ValidationException;

class AccountingJournalEntryValidator
{
    public function openPeriod(string $companyId, int $periodId, string $entryDate): AccountingPeriod
    {
        $period = AccountingPeriod::query()
            ->where('company_id', $companyId)
            ->whereKey($periodId)
            ->lockForUpdate()
            ->firstOrFail();

        if (! $period->is_open) {
            throw ValidationException::withMessages(['period_id' => 'لا يمكن حفظ أو ترحيل قيد في فترة مقفلة.']);
        }
        if ($entryDate < $period->starts_on->toDateString() || $entryDate > $period->ends_on->toDateString()) {
            throw ValidationException::withMessages(['entry_date' => 'يجب أن يقع تاريخ القيد ضمن الفترة المالية المختارة.']);
        }

        return $period;
    }

    public function assertAvailableAccounts(string $companyId, array $lines): void
    {
        $ids = array_values(array_unique(array_map(
            fn (array|AccountingJournalEntryLine $line) => (int) (is_array($line) ? $line['account_id'] : $line->account_id),
            $lines
        )));
        $available = AccountingAccount::query()
            ->where('company_id', $companyId)
            ->whereIn('id', $ids)
            ->where('is_active', true)
            ->where('is_group', false)
            ->whereDoesntHave('children')
            ->lockForUpdate()
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
        $availableIds = array_fill_keys($available, true);
        $errors = [];

        foreach ($lines as $index => $line) {
            $accountId = (int) (is_array($line) ? $line['account_id'] : $line->account_id);
            if (! isset($availableIds[$accountId])) {
                $errors["lines.$index.account_id"] = 'الحساب غير متاح لهذه المنشأة أو غير فعال أو غير قابل للترحيل.';
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    public function assertBalancedAndValid(AccountingJournalEntry $entry): array
    {
        $this->openPeriod(
            $entry->company_id,
            (int) $entry->period_id,
            $entry->entry_date->toDateString()
        );

        $lines = $entry->lines()->orderBy('line_number')->get();
        if ($lines->count() < 2) {
            throw ValidationException::withMessages(['lines' => 'يجب أن يحتوي القيد على بندين صالحين على الأقل.']);
        }

        $this->assertAvailableAccounts($entry->company_id, $lines->all());

        $debit = 0;
        $credit = 0;
        foreach ($lines as $index => $line) {
            if (! in_array($line->side, ['debit', 'credit'], true) || $line->amount_minor < 1) {
                throw ValidationException::withMessages(["lines.$index" => 'يحتوي القيد على بند بمبلغ أو جهة غير صالحة.']);
            }
            if ($line->side === 'debit') {
                $debit += $line->amount_minor;
            } else {
                $credit += $line->amount_minor;
            }
        }

        if ($debit !== $credit) {
            throw ValidationException::withMessages(['lines' => 'لا يمكن إرسال القيد أو اعتماده أو ترحيله قبل تساوي المدين والدائن.']);
        }

        return $lines->all();
    }
}
