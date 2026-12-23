<?php

namespace App\Services\Accounting;

use App\Models\AccountingPeriod;
use App\Models\AccountingPeriodCloseRequest;
use App\Models\AuditLog;
use App\Models\Company;
use App\Models\User;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;

/**
 * Period close/reopen workflow: request → checklist → independent approval.
 * Lock order matches posting: company → period → request. See docs/ACCOUNTING_PERIOD_CLOSE_DESIGN.md.
 */
class AccountingPeriodCloseService
{
    public function __construct(private readonly AccountingPeriodCloseChecklist $checklist) {}

    public function request(
        string $companyId,
        int $periodId,
        string $action,
        ?string $reason,
        string $requestKey,
        User $user,
        ?string $ipAddress
    ): AccountingPeriodCloseRequest {
        return DB::transaction(function () use ($companyId, $periodId, $action, $reason, $requestKey, $user, $ipAddress) {
            $this->lockCompany($companyId);
            $period = $this->lockPeriod($companyId, $periodId);

            $existing = AccountingPeriodCloseRequest::query()
                ->where('company_id', $companyId)
                ->where('request_key', $requestKey)
                ->first();
            if ($existing) {
                abort_unless(
                    (int) $existing->period_id === $period->getKey() && $existing->action === $action,
                    409,
                    'مفتاح الطلب مستخدم لطلب آخر.'
                );

                return $existing;
            }

            abort_if(
                $period->closeRequests()->where('status', AccountingPeriodCloseRequest::STATUS_PENDING)->exists(),
                409,
                'يوجد طلب معلّق لهذه الفترة؛ اعتمده أو ارفضه أو اسحبه أولًا.'
            );

            $checklist = $this->checklist->evaluate($period, $action);
            $this->abortIfBlocked($checklist, $action === AccountingPeriodCloseRequest::ACTION_CLOSE
                ? 'لا يمكن طلب إقفال الفترة قبل معالجة الموانع.'
                : 'لا يمكن طلب إعادة فتح الفترة.');

            $closeRequest = AccountingPeriodCloseRequest::create([
                'company_id' => $companyId,
                'period_id' => $period->getKey(),
                'action' => $action,
                'status' => AccountingPeriodCloseRequest::STATUS_PENDING,
                'reason' => $reason,
                'checklist' => $checklist,
                'requested_by' => $user->getKey(),
                'requested_at' => now(),
                'request_key' => $requestKey,
            ]);

            $oldStatus = $period->status;
            if ($action === AccountingPeriodCloseRequest::ACTION_CLOSE) {
                // Soft close: no new entries or posting while the close is under review (decision 1).
                $period->applyStatus(AccountingPeriod::STATUS_CLOSING_REVIEW);
                $period->save();
            }

            $this->audit("accounting_period_{$action}_requested", $closeRequest, $period, $user, $ipAddress, $oldStatus, [
                'reason' => $reason,
                'warnings' => $this->failedKeys($checklist, AccountingPeriodCloseChecklist::WARNING),
            ]);

            return $closeRequest;
        });
    }

    public function approve(
        string $companyId,
        int $requestId,
        User $user,
        bool $canSelfApprove,
        ?string $note,
        ?string $ipAddress
    ): AccountingPeriodCloseRequest {
        return DB::transaction(function () use ($companyId, $requestId, $user, $canSelfApprove, $note, $ipAddress) {
            $this->lockCompany($companyId);
            [$closeRequest, $period] = $this->lockPendingRequest($companyId, $requestId);

            $selfApproval = (int) $closeRequest->requested_by === (int) $user->getKey();
            abort_if(
                $selfApproval && ! $canSelfApprove,
                403,
                'لا يمكنك اعتماد طلب قدّمته بنفسك. يلزم معتمد آخر أو صلاحية الاعتماد الذاتي الممنوحة صراحة.'
            );

            // Re-run the checklist under lock: anything that changed since the request must still pass.
            $checklist = $this->checklist->evaluate($period, $closeRequest->action);
            $this->abortIfBlocked($checklist, 'تغيرت حالة الفترة منذ تقديم الطلب ولم تعد تجتاز قائمة التحقق.');

            $oldStatus = $period->status;
            if ($closeRequest->action === AccountingPeriodCloseRequest::ACTION_CLOSE) {
                $period->applyStatus(AccountingPeriod::STATUS_CLOSED);
                $period->closed_at = now();
                $period->closed_by = $user->getKey();
            } else {
                $period->applyStatus(AccountingPeriod::STATUS_OPEN);
                $period->closed_at = null;
                $period->closed_by = null;
            }
            $period->save();

            $closeRequest->forceFill([
                'status' => AccountingPeriodCloseRequest::STATUS_APPROVED,
                'approval_checklist' => $checklist,
                'decided_by' => $user->getKey(),
                'decided_at' => now(),
                'decision_note' => $note,
                'self_approved' => $selfApproval,
            ])->save();

            $this->audit("accounting_period_{$closeRequest->action}_approved", $closeRequest, $period, $user, $ipAddress, $oldStatus, [
                'note' => $note,
                'self_approved' => $selfApproval,
            ]);

            return $closeRequest;
        });
    }

    public function reject(string $companyId, int $requestId, User $user, string $reason, ?string $ipAddress): AccountingPeriodCloseRequest
    {
        return $this->finishWithoutApproval($companyId, $requestId, $user, $reason, $ipAddress, AccountingPeriodCloseRequest::STATUS_REJECTED);
    }

    public function cancel(string $companyId, int $requestId, User $user, ?string $ipAddress): AccountingPeriodCloseRequest
    {
        return $this->finishWithoutApproval($companyId, $requestId, $user, null, $ipAddress, AccountingPeriodCloseRequest::STATUS_CANCELLED);
    }

    private function finishWithoutApproval(
        string $companyId,
        int $requestId,
        User $user,
        ?string $reason,
        ?string $ipAddress,
        string $status
    ): AccountingPeriodCloseRequest {
        return DB::transaction(function () use ($companyId, $requestId, $user, $reason, $ipAddress, $status) {
            $this->lockCompany($companyId);
            [$closeRequest, $period] = $this->lockPendingRequest($companyId, $requestId);

            if ($status === AccountingPeriodCloseRequest::STATUS_CANCELLED) {
                abort_unless((int) $closeRequest->requested_by === (int) $user->getKey(), 403, 'يسحب الطلب مقدّمه فقط.');
            }

            $oldStatus = $period->status;
            if ($closeRequest->action === AccountingPeriodCloseRequest::ACTION_CLOSE) {
                $period->applyStatus(AccountingPeriod::STATUS_OPEN);
                $period->save();
            }

            $closeRequest->forceFill([
                'status' => $status,
                'decided_by' => $user->getKey(),
                'decided_at' => now(),
                'decision_note' => $reason,
            ])->save();

            $this->audit("accounting_period_{$closeRequest->action}_{$status}", $closeRequest, $period, $user, $ipAddress, $oldStatus, [
                'reason' => $reason,
            ]);

            return $closeRequest;
        });
    }

    private function lockCompany(string $companyId): Company
    {
        $company = Company::query()->lockForUpdate()->findOrFail($companyId);
        abort_unless($company->setup_status === 'completed', 409, 'أكمل ملف المنشأة قبل إدارة إقفال الفترات.');

        return $company;
    }

    private function lockPeriod(string $companyId, int $periodId): AccountingPeriod
    {
        return AccountingPeriod::query()
            ->where('company_id', $companyId)
            ->whereKey($periodId)
            ->lockForUpdate()
            ->firstOrFail();
    }

    /** @return array{0: AccountingPeriodCloseRequest, 1: AccountingPeriod} */
    private function lockPendingRequest(string $companyId, int $requestId): array
    {
        $periodId = AccountingPeriodCloseRequest::query()
            ->where('company_id', $companyId)
            ->whereKey($requestId)
            ->value('period_id');
        abort_if($periodId === null, 404);

        $period = $this->lockPeriod($companyId, (int) $periodId);
        $closeRequest = AccountingPeriodCloseRequest::query()
            ->where('company_id', $companyId)
            ->whereKey($requestId)
            ->lockForUpdate()
            ->firstOrFail();
        abort_unless($closeRequest->status === AccountingPeriodCloseRequest::STATUS_PENDING, 409, 'تم البت في هذا الطلب مسبقًا.');

        return [$closeRequest, $period];
    }

    private function abortIfBlocked(array $checklist, string $message): void
    {
        if ($checklist['can_proceed']) {
            return;
        }

        throw new HttpResponseException(response()->json([
            'message' => $message,
            'blocking' => $this->failedKeys($checklist, AccountingPeriodCloseChecklist::BLOCKING),
            'checklist' => $checklist,
        ], 409));
    }

    private function failedKeys(array $checklist, string $severity): array
    {
        return collect($checklist['checks'])
            ->filter(fn (array $check) => ! $check['passed'] && $check['severity'] === $severity)
            ->pluck('key')
            ->values()
            ->all();
    }

    private function audit(
        string $action,
        AccountingPeriodCloseRequest $closeRequest,
        AccountingPeriod $period,
        User $user,
        ?string $ipAddress,
        string $oldStatus,
        array $details
    ): void {
        AuditLog::create([
            'user_id' => $user->getKey(),
            'company_id' => $period->company_id,
            'action' => $action,
            'entity_type' => AccountingPeriod::class,
            'entity_id' => $period->getKey(),
            'old_values_json' => ['status' => $oldStatus],
            'new_values_json' => array_merge([
                'status' => $period->status,
                'request_id' => $closeRequest->getKey(),
                'request_action' => $closeRequest->action,
                'request_status' => $closeRequest->status,
            ], $details),
            'ip_address' => $ipAddress,
        ]);
    }
}
