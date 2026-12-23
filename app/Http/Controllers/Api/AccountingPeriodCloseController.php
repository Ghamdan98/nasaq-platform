<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AccountingPeriod;
use App\Models\AccountingPeriodCloseRequest;
use App\Models\CompanyMembership;
use App\Services\Accounting\AccountingPeriodCloseChecklist;
use App\Services\Accounting\AccountingPeriodCloseService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Period close/reopen governance. See docs/ACCOUNTING_PERIOD_CLOSE_DESIGN.md.
 */
class AccountingPeriodCloseController extends Controller
{
    private const ACTIONS = [AccountingPeriodCloseRequest::ACTION_CLOSE, AccountingPeriodCloseRequest::ACTION_REOPEN];

    public function __construct(
        private readonly AccountingPeriodCloseChecklist $checklist,
        private readonly AccountingPeriodCloseService $service,
    ) {}

    public function checklist(Request $request, string $periodId)
    {
        $membership = $this->viewer($request);
        $data = $request->validate([
            'action' => ['sometimes', Rule::in(self::ACTIONS)],
        ]);

        $period = AccountingPeriod::query()
            ->where('company_id', $membership->company_id)
            ->findOrFail($periodId);

        return response()->json([
            'period' => $this->periodPayload($period),
            'checklist' => $this->checklist->evaluate(
                $period,
                $data['action'] ?? AccountingPeriodCloseRequest::ACTION_CLOSE
            ),
        ]);
    }

    public function index(Request $request)
    {
        $membership = $this->viewer($request);
        $data = $request->validate([
            'status' => ['sometimes', Rule::in([
                AccountingPeriodCloseRequest::STATUS_PENDING,
                AccountingPeriodCloseRequest::STATUS_APPROVED,
                AccountingPeriodCloseRequest::STATUS_REJECTED,
                AccountingPeriodCloseRequest::STATUS_CANCELLED,
            ])],
            'period_id' => ['sometimes', 'integer'],
        ]);

        $requests = AccountingPeriodCloseRequest::query()
            ->with(['period', 'requester:id,name', 'decider:id,name'])
            ->where('company_id', $membership->company_id)
            ->when($data['status'] ?? null, fn ($query, $status) => $query->where('status', $status))
            ->when($data['period_id'] ?? null, fn ($query, $periodId) => $query->where('period_id', $periodId))
            ->orderByDesc('requested_at')
            ->orderByDesc('id')
            ->limit(200)
            ->get();

        return response()->json([
            'requests' => $requests->map(fn ($closeRequest) => $this->requestPayload($closeRequest))->values(),
            'permissions' => [
                'can_request' => $membership->hasPermission('request_accounting_period_close'),
                'can_approve' => $membership->hasPermission('approve_accounting_period_close'),
                'can_self_approve' => $membership->hasPermission('self_approve_accounting_period_close'),
            ],
        ]);
    }

    public function store(Request $request, string $periodId)
    {
        $membership = $this->membership($request);
        abort_unless($membership->hasPermission('request_accounting_period_close'), 403);
        $data = $request->validate([
            'action' => ['required', Rule::in(self::ACTIONS)],
            'reason' => [
                Rule::requiredIf($request->input('action') === AccountingPeriodCloseRequest::ACTION_REOPEN),
                'nullable',
                'string',
                'min:5',
                'max:2000',
            ],
            'request_key' => ['required', 'string', 'max:150'],
        ], [
            'reason.required' => 'سبب إعادة فتح الفترة إلزامي.',
            'reason.min' => 'أدخل سببًا واضحًا من خمسة أحرف على الأقل.',
        ]);

        $closeRequest = $this->service->request(
            $membership->company_id,
            (int) $periodId,
            $data['action'],
            $data['reason'] ?? null,
            $data['request_key'],
            $request->user(),
            $request->ip(),
        );

        return response()->json(['request' => $this->requestPayload($closeRequest->fresh(['period', 'requester:id,name', 'decider:id,name']))], 201);
    }

    public function approve(Request $request, string $requestId)
    {
        $membership = $this->membership($request);
        abort_unless($membership->hasPermission('approve_accounting_period_close'), 403);
        $data = $request->validate(['note' => ['nullable', 'string', 'max:2000']]);

        $closeRequest = $this->service->approve(
            $membership->company_id,
            (int) $requestId,
            $request->user(),
            $membership->hasPermission('self_approve_accounting_period_close'),
            $data['note'] ?? null,
            $request->ip(),
        );

        return response()->json(['request' => $this->requestPayload($closeRequest->fresh(['period', 'requester:id,name', 'decider:id,name']))]);
    }

    public function reject(Request $request, string $requestId)
    {
        $membership = $this->membership($request);
        abort_unless($membership->hasPermission('approve_accounting_period_close'), 403);
        $data = $request->validate(
            ['reason' => ['required', 'string', 'min:5', 'max:2000']],
            ['reason.required' => 'سبب الرفض إلزامي.', 'reason.min' => 'أدخل سببًا واضحًا من خمسة أحرف على الأقل.']
        );

        $closeRequest = $this->service->reject($membership->company_id, (int) $requestId, $request->user(), $data['reason'], $request->ip());

        return response()->json(['request' => $this->requestPayload($closeRequest->fresh(['period', 'requester:id,name', 'decider:id,name']))]);
    }

    public function cancel(Request $request, string $requestId)
    {
        $membership = $this->membership($request);
        abort_unless($membership->hasPermission('request_accounting_period_close'), 403);

        $closeRequest = $this->service->cancel($membership->company_id, (int) $requestId, $request->user(), $request->ip());

        return response()->json(['request' => $this->requestPayload($closeRequest->fresh(['period', 'requester:id,name', 'decider:id,name']))]);
    }

    private function viewer(Request $request): CompanyMembership
    {
        $membership = $this->membership($request);
        abort_unless(
            $membership->hasPermission('view_accounting_setup')
                || $membership->hasPermission('manage_accounting_setup')
                || $membership->hasPermission('request_accounting_period_close')
                || $membership->hasPermission('approve_accounting_period_close'),
            403
        );

        return $membership;
    }

    private function periodPayload(AccountingPeriod $period): array
    {
        return [
            'id' => $period->getKey(),
            'fiscal_year_id' => $period->fiscal_year_id,
            'name' => $period->name,
            'starts_on' => $period->starts_on->toDateString(),
            'ends_on' => $period->ends_on->toDateString(),
            'status' => $period->status,
            'is_open' => $period->is_open,
            'closed_at' => $period->closed_at?->toIso8601String(),
        ];
    }

    private function requestPayload(AccountingPeriodCloseRequest $closeRequest): array
    {
        return [
            'id' => $closeRequest->getKey(),
            'period' => $closeRequest->period ? $this->periodPayload($closeRequest->period) : null,
            'action' => $closeRequest->action,
            'status' => $closeRequest->status,
            'reason' => $closeRequest->reason,
            'checklist' => $closeRequest->checklist,
            'approval_checklist' => $closeRequest->approval_checklist,
            'requested_by' => $closeRequest->requester?->only(['id', 'name']),
            'requested_at' => $closeRequest->requested_at?->toIso8601String(),
            'decided_by' => $closeRequest->decider?->only(['id', 'name']),
            'decided_at' => $closeRequest->decided_at?->toIso8601String(),
            'decision_note' => $closeRequest->decision_note,
            'self_approved' => $closeRequest->self_approved,
        ];
    }

    private function membership(Request $request): CompanyMembership
    {
        return $request->attributes->get('company_membership');
    }
}
