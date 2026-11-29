<?php

namespace App\Services\Accounting;

use App\Models\AccountingJournalEntry;
use App\Models\AccountingJournalEntryLine;
use App\Models\AccountingLedgerLine;
use App\Models\AuditLog;
use App\Models\Company;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class AccountingJournalWorkflowService
{
    public function __construct(private readonly AccountingJournalEntryValidator $validator) {}

    public function submit(string $companyId, string $entryId, User $user, ?string $ipAddress): AccountingJournalEntry
    {
        return DB::transaction(function () use ($companyId, $entryId, $user, $ipAddress) {
            $this->lockCompany($companyId);
            $entry = $this->lockEntry($companyId, $entryId);
            abort_unless(
                in_array($entry->status, [AccountingJournalEntry::STATUS_DRAFT, AccountingJournalEntry::STATUS_RETURNED], true),
                409,
                'لا يمكن إرسال القيد من حالته الحالية.'
            );
            abort_if(
                $entry->status === AccountingJournalEntry::STATUS_RETURNED
                    && (int) $entry->created_by !== (int) $user->getKey(),
                403,
                'يمكن لمنشئ القيد فقط إعادة إرساله بعد تعديله.'
            );
            $this->validator->assertBalancedAndValid($entry);

            $this->transition(
                $entry,
                AccountingJournalEntry::STATUS_PENDING_REVIEW,
                null,
                $user,
                $ipAddress,
                'accounting_journal_submitted'
            );

            return $this->loadEntry($entry);
        }, 3);
    }

    public function returnForEdits(string $companyId, string $entryId, User $user, string $reason, ?string $ipAddress): AccountingJournalEntry
    {
        return DB::transaction(function () use ($companyId, $entryId, $user, $reason, $ipAddress) {
            $this->lockCompany($companyId);
            $entry = $this->lockEntry($companyId, $entryId);
            abort_unless($entry->status === AccountingJournalEntry::STATUS_PENDING_REVIEW, 409, 'القيد ليس مرسلًا للمراجعة.');

            $this->transition(
                $entry,
                AccountingJournalEntry::STATUS_RETURNED,
                $reason,
                $user,
                $ipAddress,
                'accounting_journal_returned'
            );

            return $this->loadEntry($entry);
        }, 3);
    }

    public function reject(string $companyId, string $entryId, User $user, string $reason, ?string $ipAddress): AccountingJournalEntry
    {
        return DB::transaction(function () use ($companyId, $entryId, $user, $reason, $ipAddress) {
            $this->lockCompany($companyId);
            $entry = $this->lockEntry($companyId, $entryId);
            abort_unless($entry->status === AccountingJournalEntry::STATUS_PENDING_REVIEW, 409, 'القيد ليس مرسلًا للمراجعة.');

            $this->transition(
                $entry,
                AccountingJournalEntry::STATUS_REJECTED,
                $reason,
                $user,
                $ipAddress,
                'accounting_journal_rejected'
            );

            return $this->loadEntry($entry);
        }, 3);
    }

    public function approve(string $companyId, string $entryId, User $user, ?string $ipAddress): AccountingJournalEntry
    {
        return DB::transaction(function () use ($companyId, $entryId, $user, $ipAddress) {
            $this->lockCompany($companyId);
            $entry = $this->lockEntry($companyId, $entryId);
            abort_unless($entry->status === AccountingJournalEntry::STATUS_PENDING_REVIEW, 409, 'القيد ليس مرسلًا للمراجعة.');
            abort_if(
                (int) $entry->created_by === (int) $user->getKey(),
                403,
                'لا يمكنك اعتماد قيد أنشأته.'
            );
            $this->validator->assertBalancedAndValid($entry);

            $this->transition(
                $entry,
                AccountingJournalEntry::STATUS_APPROVED,
                null,
                $user,
                $ipAddress,
                'accounting_journal_approved'
            );

            return $this->loadEntry($entry);
        }, 3);
    }

    public function post(
        string $companyId,
        string $entryId,
        User $user,
        string $idempotencyKey,
        ?string $ipAddress
    ): AccountingJournalEntry {
        return DB::transaction(function () use ($companyId, $entryId, $user, $idempotencyKey, $ipAddress) {
            $this->lockCompany($companyId);
            $entry = $this->lockEntry($companyId, $entryId);

            if ($entry->status === AccountingJournalEntry::STATUS_POSTED) {
                abort_unless(
                    hash_equals((string) $entry->posting_idempotency_key, $idempotencyKey),
                    409,
                    'سبق ترحيل القيد بمفتاح عملية مختلف.'
                );

                return $this->loadEntry($entry);
            }

            abort_unless($entry->status === AccountingJournalEntry::STATUS_APPROVED, 409, 'يجب اعتماد القيد قبل ترحيله.');
            $existingKey = AccountingJournalEntry::query()
                ->where('company_id', $companyId)
                ->where('posting_idempotency_key', $idempotencyKey)
                ->first();
            abort_if($existingKey && $existingKey->getKey() !== $entry->getKey(), 409, 'مفتاح العملية مستخدم لقيد آخر.');

            $lines = $this->validator->assertBalancedAndValid($entry);
            if ($entry->reversal_of_id) {
                $original = $this->lockEntry($companyId, $entry->reversal_of_id);
                abort_unless($original->status === AccountingJournalEntry::STATUS_POSTED, 409, 'القيد الأصلي لم يعد مرحّلًا.');
                $existingReversal = AccountingJournalEntry::query()
                    ->where('company_id', $companyId)
                    ->where('posted_reversal_of_id', $original->getKey())
                    ->first();
                abort_if($existingReversal, 409, 'سبق ترحيل قيد عكسي لهذا القيد.');
                $entry->posted_reversal_of_id = $original->getKey();
            }

            $entry->entry_number = ((int) AccountingJournalEntry::query()
                ->where('company_id', $companyId)
                ->where('period_id', $entry->period_id)
                ->max('entry_number')) + 1;
            $entry->posted_at = now();
            $entry->posted_by = $user->getKey();
            $entry->posting_idempotency_key = $idempotencyKey;

            $this->transition(
                $entry,
                AccountingJournalEntry::STATUS_POSTED,
                null,
                $user,
                $ipAddress,
                'accounting_journal_posted',
                ['entry_number' => $entry->entry_number]
            );

            foreach ($lines as $line) {
                AccountingLedgerLine::create([
                    'company_id' => $companyId,
                    'journal_entry_id' => $entry->getKey(),
                    'journal_entry_line_id' => $line->getKey(),
                    'period_id' => $entry->period_id,
                    'entry_number' => $entry->entry_number,
                    'entry_date' => $entry->entry_date->toDateString(),
                    'account_id' => $line->account_id,
                    'description' => $line->description,
                    'side' => $line->side,
                    'amount_minor' => $line->amount_minor,
                ]);
            }

            return $this->loadEntry($entry);
        }, 3);
    }

    public function requestReversal(
        string $companyId,
        string $entryId,
        User $user,
        array $data,
        ?string $ipAddress
    ): array {
        return DB::transaction(function () use ($companyId, $entryId, $user, $data, $ipAddress) {
            $this->lockCompany($companyId);
            $original = $this->lockEntry($companyId, $entryId);

            $sameKeyEntry = AccountingJournalEntry::query()
                ->where('company_id', $companyId)
                ->where('reversal_request_key', $data['idempotency_key'])
                ->first();
            if ($sameKeyEntry) {
                abort_unless(
                    $sameKeyEntry->reversal_of_id === $original->getKey()
                        && (int) $sameKeyEntry->period_id === (int) $data['period_id']
                        && $sameKeyEntry->entry_date->toDateString() === $data['entry_date']
                        && $sameKeyEntry->reversal_reason === $data['reason'],
                    409,
                    'مفتاح طلب العكس مستخدم ببيانات مختلفة.'
                );

                return ['entry' => $this->loadEntry($sameKeyEntry), 'created' => false];
            }

            abort_unless($original->status === AccountingJournalEntry::STATUS_POSTED, 409, 'لا يمكن عكس قيد غير مرحّل.');
            abort_if($original->reversal_of_id, 409, 'لا يمكن إنشاء عكس لقيد عكسي.');

            $postedReversal = AccountingJournalEntry::query()
                ->where('company_id', $companyId)
                ->where('posted_reversal_of_id', $original->getKey())
                ->first();
            abort_if($postedReversal, 409, 'سبق ترحيل قيد عكسي لهذا القيد.');

            $activeReversal = AccountingJournalEntry::query()
                ->where('company_id', $companyId)
                ->where('reversal_of_id', $original->getKey())
                ->whereIn('status', [
                    AccountingJournalEntry::STATUS_DRAFT,
                    AccountingJournalEntry::STATUS_RETURNED,
                    AccountingJournalEntry::STATUS_PENDING_REVIEW,
                    AccountingJournalEntry::STATUS_APPROVED,
                ])
                ->first();
            abort_if($activeReversal, 409, 'يوجد طلب عكس غير مكتمل لهذا القيد.');

            $period = $this->validator->openPeriod($companyId, (int) $data['period_id'], $data['entry_date']);
            $originalLines = $original->lines()->orderBy('line_number')->get();
            abort_if($originalLines->count() < 2, 409, 'لا يحتوي القيد المرحّل على بنود كافية لعكسه.');
            $this->validator->assertAvailableAccounts($companyId, $originalLines->all());

            foreach ($originalLines as $line) {
                abort_unless(
                    in_array($line->side, ['debit', 'credit'], true) && $line->amount_minor > 0,
                    409,
                    'توجد بيانات غير صالحة في بنود القيد الأصلي.'
                );
            }

            $entry = AccountingJournalEntry::create([
                'company_id' => $companyId,
                'period_id' => $period->getKey(),
                'entry_date' => $data['entry_date'],
                'description' => 'عكس القيد رقم '.$original->entry_number,
                'reference' => $original->reference,
                'status' => AccountingJournalEntry::STATUS_DRAFT,
                'reversal_of_id' => $original->getKey(),
                'reversal_reason' => $data['reason'],
                'reversal_request_key' => $data['idempotency_key'],
                'created_by' => $user->getKey(),
                'updated_by' => $user->getKey(),
            ]);

            foreach ($originalLines as $index => $line) {
                AccountingJournalEntryLine::create([
                    'company_id' => $companyId,
                    'journal_entry_id' => $entry->getKey(),
                    'line_number' => $index + 1,
                    'account_id' => $line->account_id,
                    'description' => $line->description,
                    'side' => $line->side === 'debit' ? 'credit' : 'debit',
                    'amount_minor' => $line->amount_minor,
                ]);
            }

            $this->recordHistory($entry, null, AccountingJournalEntry::STATUS_DRAFT, $data['reason'], $user);
            $this->audit($user, $companyId, 'accounting_journal_reversal_requested', $entry, null, [
                'status' => AccountingJournalEntry::STATUS_DRAFT,
                'reversal_of_id' => $original->getKey(),
                'reason' => $data['reason'],
                'period_id' => $period->getKey(),
                'entry_date' => $data['entry_date'],
            ], $ipAddress);
            $this->audit($user, $companyId, 'accounting_journal_reversal_requested', $original, null, [
                'reversal_entry_id' => $entry->getKey(),
                'reason' => $data['reason'],
                'period_id' => $period->getKey(),
                'entry_date' => $data['entry_date'],
            ], $ipAddress);

            return ['entry' => $this->loadEntry($entry), 'created' => true];
        }, 3);
    }

    private function lockCompany(string $companyId): Company
    {
        $company = Company::query()->lockForUpdate()->findOrFail($companyId);
        abort_unless($company->setup_status === 'completed', 409, 'أكمل ملف المنشأة قبل تنفيذ دورة القيود.');

        return $company;
    }

    private function lockEntry(string $companyId, string $entryId): AccountingJournalEntry
    {
        return AccountingJournalEntry::query()
            ->where('company_id', $companyId)
            ->whereKey($entryId)
            ->lockForUpdate()
            ->firstOrFail();
    }

    private function transition(
        AccountingJournalEntry $entry,
        string $toStatus,
        ?string $reason,
        User $user,
        ?string $ipAddress,
        string $action,
        array $details = []
    ): void {
        $fromStatus = $entry->status;
        $entry->status = $toStatus;
        $entry->updated_by = $user->getKey();
        $entry->save();
        $this->recordHistory($entry, $fromStatus, $toStatus, $reason, $user);

        $newValues = ['status' => $toStatus, ...$details];
        if ($reason !== null) {
            $newValues['reason'] = $reason;
        }
        $this->audit(
            $user,
            $entry->company_id,
            $action,
            $entry,
            ['status' => $fromStatus],
            $newValues,
            $ipAddress
        );
    }

    private function recordHistory(
        AccountingJournalEntry $entry,
        ?string $fromStatus,
        string $toStatus,
        ?string $reason,
        User $user
    ): void {
        $entry->statusHistory()->create([
            'company_id' => $entry->company_id,
            'from_status' => $fromStatus,
            'to_status' => $toStatus,
            'reason' => $reason,
            'changed_by' => $user->getKey(),
        ]);
    }

    private function audit(
        User $user,
        string $companyId,
        string $action,
        AccountingJournalEntry $entry,
        ?array $oldValues,
        array $newValues,
        ?string $ipAddress
    ): void {
        AuditLog::create([
            'company_id' => $companyId,
            'user_id' => $user->getKey(),
            'action' => $action,
            'entity_type' => AccountingJournalEntry::class,
            'entity_uuid' => $entry->getKey(),
            'old_values_json' => $oldValues,
            'new_values_json' => $newValues,
            'ip_address' => $ipAddress,
        ]);
    }

    private function loadEntry(AccountingJournalEntry $entry): AccountingJournalEntry
    {
        return $entry->fresh()->load([
            'period:id,company_id,name,starts_on,ends_on,is_open',
            'lines.account:id,company_id,code,name_ar',
            'statusHistory.changedBy:id,name',
            'reversalOf:id,company_id,entry_number,description,status',
            'postedReversal:id,company_id,posted_reversal_of_id,entry_number,description,status',
            'reversalAttempts:id,company_id,reversal_of_id,entry_number,description,status,reversal_reason,created_at',
            'createdBy:id,name',
            'postedBy:id,name',
        ]);
    }
}
