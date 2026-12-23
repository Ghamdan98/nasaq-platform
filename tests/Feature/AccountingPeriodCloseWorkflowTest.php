<?php

namespace Tests\Feature;

use App\Models\AccountingAccount;
use App\Models\AccountingFiscalYear;
use App\Models\AccountingJournalEntry;
use App\Models\AccountingPeriod;
use App\Models\AccountingPeriodCloseRequest;
use App\Models\AuditLog;
use App\Models\CompanyMembership;
use App\Models\User;
use App\Support\CompanyPermissions;
use App\Support\UserPermissions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Tests\Support\UsesCompanyContext;
use Tests\TestCase;

class AccountingPeriodCloseWorkflowTest extends TestCase
{
    use RefreshDatabase;
    use UsesCompanyContext;

    private User $owner;

    private User $reviewer;

    private array $fx;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = User::factory()->create(['role' => 'admin', 'status' => 'active']);
        $this->reviewer = User::factory()->create(['role' => 'reviewer', 'status' => 'active']);
        $this->attachCompanyContext($this->reviewer);
        $this->as($this->owner);
        $this->fx = $this->fixture();
    }

    public function test_close_request_soft_locks_period_and_independent_approval_closes_it(): void
    {
        $request = $this->requestClose($this->fx['january'], 'CLOSE-JAN')
            ->assertCreated()
            ->assertJsonPath('request.status', 'pending')
            ->assertJsonPath('request.action', 'close')
            ->assertJsonPath('request.period.status', 'closing_review')
            ->json('request');
        $this->assertTrue($request['checklist']['can_proceed']);

        // Decision 1: no new entries while the close is under review.
        $this->postJson('/api/accounting/journal-entries', $this->draftPayload())
            ->assertUnprocessable()
            ->assertJsonValidationErrors('period_id');

        // Requester cannot approve own request by default, even as owner.
        $this->postJson("/api/accounting/period-close-requests/{$request['id']}/approve")->assertForbidden();

        $this->as($this->reviewer);
        $this->postJson("/api/accounting/period-close-requests/{$request['id']}/approve", ['note' => 'تمت المراجعة'])
            ->assertOk()
            ->assertJsonPath('request.status', 'approved')
            ->assertJsonPath('request.self_approved', false)
            ->assertJsonPath('request.decided_by.id', $this->reviewer->id)
            ->assertJsonPath('request.period.status', 'closed')
            ->assertJsonPath('request.approval_checklist.can_proceed', true);

        $period = $this->fx['january']->refresh();
        $this->assertSame(AccountingPeriod::STATUS_CLOSED, $period->status);
        $this->assertFalse($period->is_open);
        $this->assertSame($this->reviewer->id, $period->closed_by);
        $this->assertNotNull($period->closed_at);

        $this->assertAudit('accounting_period_close_requested', 'closing_review');
        $approved = $this->assertAudit('accounting_period_close_approved', 'closed');
        $this->assertFalse($approved->new_values_json['self_approved']);

        $this->postJson("/api/accounting/period-close-requests/{$request['id']}/approve")->assertStatus(409);
    }

    public function test_reject_and_cancel_return_period_to_open(): void
    {
        $first = $this->requestClose($this->fx['january'], 'CLOSE-1')->assertCreated()->json('request');

        $this->as($this->reviewer);
        $this->postJson("/api/accounting/period-close-requests/{$first['id']}/reject", [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('reason');
        // Reviewer has no request permission, so cannot withdraw someone else's request.
        $this->postJson("/api/accounting/period-close-requests/{$first['id']}/cancel")->assertForbidden();
        $this->postJson("/api/accounting/period-close-requests/{$first['id']}/reject", ['reason' => 'توجد تسويات ناقصة'])
            ->assertOk()
            ->assertJsonPath('request.status', 'rejected')
            ->assertJsonPath('request.decision_note', 'توجد تسويات ناقصة')
            ->assertJsonPath('request.period.status', 'open');
        $this->assertAudit('accounting_period_close_rejected', 'open');

        $this->as($this->owner);
        $second = $this->requestClose($this->fx['january'], 'CLOSE-2')->assertCreated()->json('request');
        $this->postJson("/api/accounting/period-close-requests/{$second['id']}/cancel")
            ->assertOk()
            ->assertJsonPath('request.status', 'cancelled')
            ->assertJsonPath('request.period.status', 'open');
        $this->assertTrue($this->fx['january']->refresh()->is_open);
        $this->assertAudit('accounting_period_close_cancelled', 'open');
    }

    public function test_blocking_checks_stop_request_and_are_rechecked_at_approval(): void
    {
        $this->entry($this->fx['january'], AccountingJournalEntry::STATUS_PENDING_REVIEW);
        $this->requestClose($this->fx['january'], 'BLOCKED')
            ->assertStatus(409)
            ->assertJsonPath('blocking', ['pending_unposted_entries']);
        $this->assertDatabaseCount('accounting_period_close_requests', 0);
        $this->assertTrue($this->fx['january']->refresh()->is_open);

        // Sequential close: February cannot be closed while January is open.
        $this->requestClose($this->fx['february'], 'FEB-EARLY')
            ->assertStatus(409)
            ->assertJsonPath('blocking', ['previous_periods_closed']);

        AccountingJournalEntry::query()->update(['status' => AccountingJournalEntry::STATUS_REJECTED]);
        $request = $this->requestClose($this->fx['january'], 'CLEAN')->assertCreated()->json('request');

        // A blocking condition appearing after the request is caught under lock at approval.
        $this->entry($this->fx['january'], AccountingJournalEntry::STATUS_APPROVED);
        $this->as($this->reviewer);
        $this->postJson("/api/accounting/period-close-requests/{$request['id']}/approve")
            ->assertStatus(409)
            ->assertJsonPath('blocking', ['pending_unposted_entries']);
        $this->assertSame('pending', AccountingPeriodCloseRequest::find($request['id'])->status);
        $this->assertSame(AccountingPeriod::STATUS_CLOSING_REVIEW, $this->fx['january']->refresh()->status);
    }

    public function test_request_key_is_idempotent_and_one_pending_request_per_period(): void
    {
        $first = $this->requestClose($this->fx['january'], 'KEY-1')->assertCreated()->json('request');
        $again = $this->requestClose($this->fx['january'], 'KEY-1')->assertCreated()->json('request');
        $this->assertSame($first['id'], $again['id']);
        $this->assertDatabaseCount('accounting_period_close_requests', 1);

        $this->requestClose($this->fx['january'], 'KEY-2')->assertStatus(409);
        $this->requestClose($this->fx['february'], 'KEY-1')->assertStatus(409);
        $this->assertDatabaseCount('accounting_period_close_requests', 1);
    }

    public function test_reopen_requires_reason_only_latest_closed_period_and_approval(): void
    {
        $this->closeWithApproval($this->fx['january'], 'J');
        $this->closeWithApproval($this->fx['february'], 'F');

        $this->postJson("/api/accounting/periods/{$this->fx['february']->id}/close-requests", [
            'action' => 'reopen', 'request_key' => 'REOPEN-NO-REASON',
        ])->assertUnprocessable()->assertJsonValidationErrors('reason');

        $this->postJson("/api/accounting/periods/{$this->fx['january']->id}/close-requests", [
            'action' => 'reopen', 'reason' => 'تصحيح قيد شهر يناير', 'request_key' => 'REOPEN-JAN',
        ])->assertStatus(409)->assertJsonPath('blocking', ['latest_closed_period']);

        $reopen = $this->postJson("/api/accounting/periods/{$this->fx['february']->id}/close-requests", [
            'action' => 'reopen', 'reason' => 'إضافة فاتورة متأخرة', 'request_key' => 'REOPEN-FEB',
        ])->assertCreated()
            ->assertJsonPath('request.period.status', 'closed')
            ->json('request');

        $this->as($this->reviewer);
        $this->postJson("/api/accounting/period-close-requests/{$reopen['id']}/approve")
            ->assertOk()
            ->assertJsonPath('request.period.status', 'open');
        $february = $this->fx['february']->refresh();
        $this->assertTrue($february->is_open);
        $this->assertNull($february->closed_at);
        $this->assertAudit('accounting_period_reopen_approved', 'open');
    }

    public function test_self_approval_requires_explicit_opt_in_permission_granted_from_user_management(): void
    {
        $this->assertNotContains('self_approve_accounting_period_close', UserPermissions::defaults('admin'));
        $this->assertNotContains('self_approve_accounting_period_close', CompanyPermissions::forRole('owner'));
        $this->assertFalse($this->owner->fresh()->hasPermission('self_approve_accounting_period_close'));

        $solo = User::factory()->create(['role' => 'admin', 'status' => 'active']);
        $this->attachCompanyContext($solo);
        $this->putJson('/api/users/'.$solo->id, array_merge(
            $solo->only(['name', 'email', 'role', 'status', 'phone']),
            ['reason' => 'منشأة بمستخدم واحد', 'permissions' => ['self_approve_accounting_period_close']]
        ))->assertOk()->assertJsonFragment(['self_approve_accounting_period_close']);
        $membership = CompanyMembership::query()->where('user_id', $solo->id)->firstOrFail();
        $this->assertTrue($membership->hasPermission('self_approve_accounting_period_close'));
        $this->assertTrue($membership->hasPermission('manage_accounting_setup'));

        $this->as($solo);
        $request = $this->requestClose($this->fx['january'], 'SOLO')->assertCreated()->json('request');
        $this->postJson("/api/accounting/period-close-requests/{$request['id']}/approve")
            ->assertOk()
            ->assertJsonPath('request.self_approved', true)
            ->assertJsonPath('request.period.status', 'closed');
        $audit = $this->assertAudit('accounting_period_close_approved', 'closed');
        $this->assertTrue($audit->new_values_json['self_approved']);

        $this->getJson('/api/accounting/period-close-requests?status=approved')
            ->assertOk()
            ->assertJsonPath('requests.0.id', $request['id'])
            ->assertJsonPath('permissions.can_self_approve', true);
    }

    public function test_permissions_and_legacy_period_edits(): void
    {
        $hr = User::factory()->create(['role' => 'hr', 'status' => 'active']);
        $this->as($hr);
        $this->requestClose($this->fx['january'], 'HR')->assertForbidden();
        $this->getJson('/api/accounting/period-close-requests')->assertForbidden();

        $this->as($this->reviewer);
        $this->requestClose($this->fx['january'], 'REVIEWER')->assertForbidden();
        $this->getJson('/api/accounting/period-close-requests')
            ->assertOk()
            ->assertJsonPath('permissions.can_request', false)
            ->assertJsonPath('permissions.can_approve', true)
            ->assertJsonPath('permissions.can_self_approve', false);

        $this->as($this->owner);
        $this->closeWithApproval($this->fx['january'], 'EDIT');
        $this->putJson("/api/accounting/periods/{$this->fx['january']->id}", ['name' => 'يناير معدل'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('period');
        $this->putJson("/api/accounting/periods/{$this->fx['february']->id}", ['is_open' => false])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('is_open');
    }

    private function closeWithApproval(AccountingPeriod $period, string $key): void
    {
        $this->as($this->owner);
        $request = $this->requestClose($period, 'CLOSE-'.$key)->assertCreated()->json('request');
        $this->as($this->reviewer);
        $this->postJson("/api/accounting/period-close-requests/{$request['id']}/approve")->assertOk();
        $this->as($this->owner);
    }

    private function requestClose(AccountingPeriod $period, string $key)
    {
        return $this->postJson("/api/accounting/periods/{$period->id}/close-requests", [
            'action' => 'close',
            'request_key' => $key,
        ]);
    }

    private function as(User $user): void
    {
        Auth::forgetGuards();
        $this->actingAs($user, 'sanctum');
    }

    private function assertAudit(string $action, string $status): AuditLog
    {
        $audit = AuditLog::query()->where('action', $action)->latest('id')->firstOrFail();
        $this->assertSame(AccountingPeriod::class, $audit->entity_type);
        $this->assertSame($status, $audit->new_values_json['status']);
        $this->assertArrayHasKey('request_id', $audit->new_values_json);

        return $audit;
    }

    private function fixture(): array
    {
        $company = $this->testCompany();
        $cash = AccountingAccount::create([
            'company_id' => $company->id, 'code' => '1000', 'name_ar' => 'النقدية',
            'category' => 'asset', 'is_group' => false, 'is_active' => true,
        ]);
        $payable = AccountingAccount::create([
            'company_id' => $company->id, 'code' => '2000', 'name_ar' => 'الموردون',
            'category' => 'liability', 'is_group' => false, 'is_active' => true,
        ]);
        $year = AccountingFiscalYear::create([
            'company_id' => $company->id, 'name' => 'السنة 2026', 'starts_on' => '2026-01-01', 'ends_on' => '2026-12-31',
        ]);
        $january = AccountingPeriod::create([
            'company_id' => $company->id, 'fiscal_year_id' => $year->id, 'name' => 'يناير',
            'starts_on' => '2026-01-01', 'ends_on' => '2026-01-31',
        ]);
        $february = AccountingPeriod::create([
            'company_id' => $company->id, 'fiscal_year_id' => $year->id, 'name' => 'فبراير',
            'starts_on' => '2026-02-01', 'ends_on' => '2026-02-28',
        ]);

        return compact('company', 'cash', 'payable', 'year', 'january', 'february');
    }

    private function entry(AccountingPeriod $period, string $status): void
    {
        AccountingJournalEntry::query()->forceCreate([
            'company_id' => $period->company_id,
            'period_id' => $period->id,
            'entry_date' => $period->starts_on->toDateString(),
            'description' => 'قيد اختبار',
            'status' => $status,
            'created_by' => $this->owner->id,
        ]);
    }

    private function draftPayload(): array
    {
        return [
            'period_id' => $this->fx['january']->id,
            'entry_date' => '2026-01-15',
            'description' => 'قيد أثناء مراجعة الإقفال',
            'reference' => null,
            'lines' => [
                ['account_id' => $this->fx['cash']->id, 'description' => null, 'debit_amount' => '100.00', 'credit_amount' => null],
                ['account_id' => $this->fx['payable']->id, 'description' => null, 'debit_amount' => null, 'credit_amount' => '100.00'],
            ],
        ];
    }
}
