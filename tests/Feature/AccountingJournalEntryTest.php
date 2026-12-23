<?php

namespace Tests\Feature;

use App\Models\AccountingAccount;
use App\Models\AccountingFiscalYear;
use App\Models\AccountingJournalEntry;
use App\Models\AccountingLedgerLine;
use App\Models\AccountingPeriod;
use App\Models\AuditLog;
use App\Models\Company;
use App\Models\CompanyMembership;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\UsesCompanyContext;
use Tests\TestCase;

class AccountingJournalEntryTest extends TestCase
{
    use RefreshDatabase;
    use UsesCompanyContext;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = User::factory()->create(['role' => 'admin', 'status' => 'active']);
        $this->actingAs($this->owner, 'sanctum');
    }

    public function test_unbalanced_journal_draft_can_be_created_updated_and_audited(): void
    {
        $fixture = $this->accountingFixture();
        $payload = $this->draftPayload($fixture, '1250.10', '1000.00');

        $entry = $this->postJson('/api/accounting/journal-entries', $payload)
            ->assertCreated()
            ->assertJsonPath('entry.status', 'draft')
            ->assertJsonPath('entry.totals.debit', '1250.10')
            ->assertJsonPath('entry.totals.credit', '1000.00')
            ->assertJsonPath('entry.totals.difference', '250.10')
            ->assertJsonPath('entry.totals.difference_side', 'debit')
            ->json('entry');

        $this->assertMatchesRegularExpression('/\A[0-9a-f-]{36}\z/i', $entry['id']);
        $this->assertDatabaseHas('accounting_journal_entries', [
            'id' => $entry['id'],
            'company_id' => $fixture['company']->id,
            'status' => AccountingJournalEntry::STATUS_DRAFT,
        ]);
        $this->assertDatabaseHas('accounting_journal_entry_lines', [
            'journal_entry_id' => $entry['id'],
            'side' => 'debit',
            'amount_minor' => 125010,
        ]);
        $createdAudit = AuditLog::query()
            ->where('entity_uuid', $entry['id'])
            ->where('action', 'accounting_journal_draft_created')
            ->firstOrFail();
        $this->assertSame('1250.10', $createdAudit->new_values_json['totals']['debit']);

        $updated = $payload;
        $updated['description'] = 'شراء أثاث بعد التحديث';
        $updated['reference'] = 'فاتورة-17';
        $updated['lines'][0]['debit_amount'] = '2000.00';
        $updated['lines'][1]['credit_amount'] = '1500.00';
        $this->putJson('/api/accounting/journal-entries/'.$entry['id'], $updated)
            ->assertOk()
            ->assertJsonPath('entry.description', 'شراء أثاث بعد التحديث')
            ->assertJsonPath('entry.reference', 'فاتورة-17')
            ->assertJsonPath('entry.totals.debit', '2000.00')
            ->assertJsonPath('entry.totals.credit', '1500.00')
            ->assertJsonPath('entry.totals.difference', '500.00');

        $updatedAudit = AuditLog::query()
            ->where('entity_uuid', $entry['id'])
            ->where('action', 'accounting_journal_draft_updated')
            ->firstOrFail();
        $this->assertSame('1250.10', $updatedAudit->old_values_json['totals']['debit']);
        $this->assertSame('2000.00', $updatedAudit->new_values_json['totals']['debit']);
    }

    public function test_foreign_company_periods_and_accounts_are_rejected_and_entries_are_scoped(): void
    {
        $fixture = $this->accountingFixture();
        $otherCompany = Company::create(['legal_name' => 'منشأة خارجية', 'setup_status' => 'completed']);
        $otherYear = AccountingFiscalYear::create([
            'company_id' => $otherCompany->id,
            'name' => 'سنة خارجية',
            'starts_on' => '2026-01-01',
            'ends_on' => '2026-12-31',
        ]);
        $otherPeriod = AccountingPeriod::create([
            'company_id' => $otherCompany->id,
            'fiscal_year_id' => $otherYear->id,
            'name' => 'فترة خارجية',
            'starts_on' => '2026-01-01',
            'ends_on' => '2026-12-31',
        ]);
        $otherAccount = AccountingAccount::create([
            'company_id' => $otherCompany->id,
            'code' => '9000',
            'name_ar' => 'حساب خارجي',
            'category' => 'asset',
            'is_group' => false,
            'is_active' => true,
        ]);

        $foreignPeriodPayload = $this->draftPayload($fixture);
        $foreignPeriodPayload['period_id'] = $otherPeriod->id;
        $this->postJson('/api/accounting/journal-entries', $foreignPeriodPayload)->assertNotFound();

        $foreignAccountPayload = $this->draftPayload($fixture);
        $foreignAccountPayload['lines'][0]['account_id'] = $otherAccount->id;
        $this->postJson('/api/accounting/journal-entries', $foreignAccountPayload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('lines.0.account_id');

        $outsidePeriodPayload = $this->draftPayload($fixture);
        $outsidePeriodPayload['entry_date'] = '2026-02-01';
        $this->postJson('/api/accounting/journal-entries', $outsidePeriodPayload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('entry_date');

        $entry = $this->postJson('/api/accounting/journal-entries', $this->draftPayload($fixture))
            ->assertCreated()
            ->json('entry');
        $this->getJson('/api/accounting/journal-entries/'.$entry['id'])->assertOk();
        $foreignEntry = AccountingJournalEntry::create([
            'company_id' => $otherCompany->id,
            'period_id' => $otherPeriod->id,
            'entry_date' => '2026-01-15',
            'description' => 'قيد لمنشأة أخرى',
            'status' => AccountingJournalEntry::STATUS_DRAFT,
            'created_by' => $this->owner->id,
            'updated_by' => $this->owner->id,
        ]);
        $this->getJson('/api/accounting/journal-entries/'.$foreignEntry->id)->assertNotFound();
        $this->putJson('/api/accounting/journal-entries/'.$foreignEntry->id, $this->draftPayload($fixture))
            ->assertNotFound();
        $this->postJson('/api/accounting/journal-entries', [
            ...$this->draftPayload($fixture),
            'company_id' => $otherCompany->id,
        ])->assertUnprocessable()->assertJsonValidationErrors('company_id');
    }

    public function test_closed_period_rejects_new_and_updated_drafts_but_cancellation_is_audited(): void
    {
        $fixture = $this->accountingFixture();
        $payload = $this->draftPayload($fixture);
        $entry = $this->postJson('/api/accounting/journal-entries', $payload)
            ->assertCreated()
            ->json('entry');

        $this->putJson('/api/accounting/periods/'.$fixture['period']->id, ['starts_on' => '2026-01-20'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('starts_on');
        $this->putJson('/api/accounting/periods/'.$fixture['period']->id, ['is_open' => false])
            ->assertOk()
            ->assertJsonPath('period.is_open', false);
        $periodAudit = AuditLog::query()
            ->where('entity_type', AccountingPeriod::class)
            ->where('entity_id', $fixture['period']->id)
            ->where('action', 'accounting_period_updated')
            ->firstOrFail();
        $this->assertTrue($periodAudit->old_values_json['is_open']);
        $this->assertFalse($periodAudit->new_values_json['is_open']);
        $this->postJson('/api/accounting/journal-entries', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('period_id');
        $this->putJson('/api/accounting/journal-entries/'.$entry['id'], $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('period_id');

        $this->postJson('/api/accounting/journal-entries/'.$entry['id'].'/cancel')
            ->assertOk()
            ->assertJsonPath('entry.status', 'cancelled');
        $this->assertDatabaseHas('audit_logs', [
            'entity_uuid' => $entry['id'],
            'action' => 'accounting_journal_draft_cancelled',
        ]);
        $this->putJson('/api/accounting/journal-entries/'.$entry['id'], $payload)->assertStatus(409);
    }

    public function test_draft_can_be_deleted_with_audit_and_entries_in_other_states_are_protected(): void
    {
        $fixture = $this->accountingFixture();
        $entry = $this->postJson(
            '/api/accounting/journal-entries',
            $this->draftPayload($fixture)
        )->assertCreated()->json('entry');

        $this->deleteJson('/api/accounting/journal-entries/'.$entry['id'])
            ->assertOk()
            ->assertJsonPath('deleted', true);

        $this->assertDatabaseMissing('accounting_journal_entries', ['id' => $entry['id']]);
        $this->assertDatabaseMissing('accounting_journal_entry_lines', ['journal_entry_id' => $entry['id']]);
        $this->assertDatabaseMissing('accounting_journal_entry_status_history', ['journal_entry_id' => $entry['id']]);
        $deletedAudit = AuditLog::query()
            ->where('entity_uuid', $entry['id'])
            ->where('action', 'accounting_journal_draft_deleted')
            ->firstOrFail();
        $this->assertSame('draft', $deletedAudit->old_values_json['status']);
        $this->assertNotEmpty($deletedAudit->old_values_json['lines']);
        $this->deleteJson('/api/accounting/journal-entries/'.$entry['id'])
            ->assertOk()
            ->assertJsonPath('deleted', true);
        $this->assertSame(1, AuditLog::query()
            ->where('entity_uuid', $entry['id'])
            ->where('action', 'accounting_journal_draft_deleted')
            ->count());

        $protectedEntry = $this->postJson(
            '/api/accounting/journal-entries',
            $this->draftPayload($fixture)
        )->assertCreated()->json('entry');
        AccountingJournalEntry::query()->whereKey($protectedEntry['id'])->update(['status' => 'posted']);

        $this->deleteJson('/api/accounting/journal-entries/'.$protectedEntry['id'])
            ->assertStatus(409);
        $this->assertDatabaseHas('accounting_journal_entries', ['id' => $protectedEntry['id']]);
    }

    public function test_invalid_amounts_and_nonpostable_accounts_are_rejected(): void
    {
        $fixture = $this->accountingFixture();
        $valid = $this->draftPayload($fixture);
        $invalidLines = [
            [['debit_amount' => '0.00', 'credit_amount' => null], ['debit_amount' => null, 'credit_amount' => '1.00']],
            [['debit_amount' => '-1.00', 'credit_amount' => null], ['debit_amount' => null, 'credit_amount' => '1.00']],
            [['debit_amount' => '1.001', 'credit_amount' => null], ['debit_amount' => null, 'credit_amount' => '1.00']],
            [['debit_amount' => '1.00', 'credit_amount' => '1.00'], ['debit_amount' => null, 'credit_amount' => '1.00']],
            [['debit_amount' => null, 'credit_amount' => null], ['debit_amount' => null, 'credit_amount' => '1.00']],
            [['debit_amount' => 1.25, 'credit_amount' => null], ['debit_amount' => null, 'credit_amount' => '1.00']],
        ];
        foreach ($invalidLines as $lines) {
            $payload = $valid;
            foreach ($lines as $index => $amounts) {
                $payload['lines'][$index] = [...$payload['lines'][$index], ...$amounts];
            }
            $this->postJson('/api/accounting/journal-entries', $payload)->assertUnprocessable();
        }

        $oneLine = $valid;
        $oneLine['lines'] = [$valid['lines'][0]];
        $this->postJson('/api/accounting/journal-entries', $oneLine)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('lines');

        $inactive = AccountingAccount::create([
            'company_id' => $fixture['company']->id,
            'code' => '1300',
            'name_ar' => 'حساب غير فعال',
            'category' => 'asset',
            'is_group' => false,
            'is_active' => false,
        ]);
        $group = AccountingAccount::create([
            'company_id' => $fixture['company']->id,
            'code' => '1400',
            'name_ar' => 'حساب تجميعي',
            'category' => 'asset',
            'is_group' => true,
            'is_active' => true,
        ]);
        $leafWithChild = AccountingAccount::create([
            'company_id' => $fixture['company']->id,
            'code' => '1500',
            'name_ar' => 'حساب له فرع',
            'category' => 'asset',
            'is_group' => false,
            'is_active' => true,
        ]);
        AccountingAccount::create([
            'company_id' => $fixture['company']->id,
            'code' => '1510',
            'name_ar' => 'فرع الحساب',
            'category' => 'asset',
            'parent_account_id' => $leafWithChild->id,
            'is_group' => false,
            'is_active' => true,
        ]);
        foreach ([$inactive, $group, $leafWithChild] as $account) {
            $payload = $valid;
            $payload['lines'][0]['account_id'] = $account->id;
            $this->postJson('/api/accounting/journal-entries', $payload)
                ->assertUnprocessable()
                ->assertJsonValidationErrors('lines.0.account_id');
        }
    }

    public function test_journal_permissions_allow_review_but_restrict_mutations(): void
    {
        $fixture = $this->accountingFixture();
        $reviewer = User::factory()->create(['role' => 'reviewer', 'status' => 'active']);
        $this->actingAs($reviewer, 'sanctum');
        $this->getJson('/api/accounting/journal-entries')->assertOk();
        $this->postJson('/api/accounting/journal-entries', $this->draftPayload($fixture))->assertForbidden();
    }

    public function test_unbalanced_entries_cannot_be_submitted_and_return_reason_is_recorded(): void
    {
        $fixture = $this->accountingFixture();
        $payload = $this->draftPayload($fixture);
        $entry = $this->postJson('/api/accounting/journal-entries', $payload)
            ->assertCreated()
            ->json('entry');

        $this->postJson('/api/accounting/journal-entries/'.$entry['id'].'/submit-review')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('lines');
        $this->putJson('/api/accounting/journal-entries/'.$entry['id'], [
            ...$this->draftPayload($fixture, '1000.00', '1000.00'),
            'status' => 'posted',
        ])->assertOk()->assertJsonPath('entry.status', 'draft');
        $this->postJson('/api/accounting/journal-entries/'.$entry['id'].'/submit-review')
            ->assertOk()
            ->assertJsonPath('entry.status', 'pending_review');

        $reviewer = User::factory()->create(['role' => 'reviewer', 'status' => 'active']);
        $this->actingAs($reviewer, 'sanctum');
        $reason = 'يرجى إرفاق تفسير واضح لبند المصروف.';
        $returned = $this->postJson('/api/accounting/journal-entries/'.$entry['id'].'/return', ['reason' => $reason])
            ->assertOk()
            ->assertJsonPath('entry.status', 'returned')
            ->assertJsonPath('entry.status_history.2.reason', $reason)
            ->assertJsonPath('entry.status_history.2.changed_by', $reviewer->name)
            ->json('entry');

        $this->assertSame('returned', $returned['status']);
        $this->assertDatabaseHas('audit_logs', [
            'entity_uuid' => $entry['id'],
            'action' => 'accounting_journal_returned',
        ]);
        $this->assertDatabaseHas('accounting_journal_entry_status_history', [
            'company_id' => $fixture['company']->id,
            'journal_entry_id' => $entry['id'],
            'from_status' => 'pending_review',
            'to_status' => 'returned',
            'reason' => $reason,
            'changed_by' => $reviewer->id,
        ]);

        CompanyMembership::query()
            ->where('company_id', $fixture['company']->id)
            ->where('user_id', $reviewer->id)
            ->firstOrFail()
            ->update(['permissions_json' => ['manage_accounting_journals', 'submit_accounting_journals']]);
        $balancedPayload = $this->draftPayload($fixture, '1000.00', '1000.00');
        $this->putJson('/api/accounting/journal-entries/'.$entry['id'], $balancedPayload)->assertForbidden();
        $this->postJson('/api/accounting/journal-entries/'.$entry['id'].'/submit-review')->assertForbidden();

        $this->actingAs($this->owner, 'sanctum');
        $this->putJson('/api/accounting/journal-entries/'.$entry['id'], $balancedPayload)
            ->assertOk()
            ->assertJsonPath('entry.status', 'returned');
        $this->postJson('/api/accounting/journal-entries/'.$entry['id'].'/submit-review')
            ->assertOk()
            ->assertJsonPath('entry.status', 'pending_review');
    }

    public function test_rejection_requires_a_reason_and_is_terminal(): void
    {
        $fixture = $this->accountingFixture();
        $entry = $this->postJson('/api/accounting/journal-entries', $this->draftPayload($fixture, '25.00', '25.00'))
            ->assertCreated()
            ->json('entry');
        $this->postJson('/api/accounting/journal-entries/'.$entry['id'].'/submit-review')->assertOk();

        $reviewer = User::factory()->create(['role' => 'reviewer', 'status' => 'active']);
        $this->actingAs($reviewer, 'sanctum');
        $this->postJson('/api/accounting/journal-entries/'.$entry['id'].'/reject', ['reason' => 'غير مناسب'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('reason');
        $reason = 'القيد لا يطابق المستند المالي المعتمد.';
        $this->postJson('/api/accounting/journal-entries/'.$entry['id'].'/reject', ['reason' => $reason])
            ->assertOk()
            ->assertJsonPath('entry.status', 'rejected')
            ->assertJsonPath('entry.status_history.2.reason', $reason);

        $this->actingAs($this->owner, 'sanctum');
        $this->putJson('/api/accounting/journal-entries/'.$entry['id'], $this->draftPayload($fixture, '25.00', '25.00'))
            ->assertStatus(409);
        $this->postJson('/api/accounting/journal-entries/'.$entry['id'].'/submit-review')
            ->assertStatus(409);
    }

    public function test_creator_cannot_approve_and_entries_are_locked_after_submission_and_posting(): void
    {
        $fixture = $this->accountingFixture();
        $payload = $this->draftPayload($fixture, '1000.00', '1000.00');
        $entry = $this->postJson('/api/accounting/journal-entries', $payload)->assertCreated()->json('entry');
        $this->postJson('/api/accounting/journal-entries/'.$entry['id'].'/submit-review')
            ->assertOk()
            ->assertJsonPath('entry.status', 'pending_review');
        $this->putJson('/api/accounting/journal-entries/'.$entry['id'], $payload)->assertStatus(409);
        $this->postJson('/api/accounting/journal-entries/'.$entry['id'].'/approve')->assertForbidden();

        $reviewer = User::factory()->create(['role' => 'reviewer', 'status' => 'active']);
        $this->actingAs($reviewer, 'sanctum');
        $this->postJson('/api/accounting/journal-entries/'.$entry['id'].'/approve')
            ->assertOk()
            ->assertJsonPath('entry.status', 'approved');

        $this->actingAs($this->owner, 'sanctum');
        $posted = $this->postJson('/api/accounting/journal-entries/'.$entry['id'].'/post', [
            'idempotency_key' => 'POST-LOCKED-1',
        ])->assertOk()->assertJsonPath('entry.status', 'posted')->json('entry');
        $this->assertSame(1, $posted['entry_number']);
        $this->putJson('/api/accounting/journal-entries/'.$entry['id'], $payload)->assertStatus(409);
        $this->assertDatabaseCount('accounting_ledger_lines', 2);
    }

    public function test_posting_rechecks_open_period_and_requires_independent_permission(): void
    {
        $fixture = $this->accountingFixture();
        $payload = $this->draftPayload($fixture, '1000.00', '1000.00');
        $entry = $this->postJson('/api/accounting/journal-entries', $payload)->assertCreated()->json('entry');
        $this->putJson('/api/accounting/periods/'.$fixture['period']->id, ['is_open' => false])->assertOk();
        $this->postJson('/api/accounting/journal-entries/'.$entry['id'].'/submit-review')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('period_id');
        $this->putJson('/api/accounting/periods/'.$fixture['period']->id, ['is_open' => true])->assertOk();
        $this->postJson('/api/accounting/journal-entries/'.$entry['id'].'/submit-review')->assertOk();

        $reviewer = User::factory()->create(['role' => 'reviewer', 'status' => 'active']);
        $this->actingAs($reviewer, 'sanctum');
        $this->postJson('/api/accounting/journal-entries/'.$entry['id'].'/approve')->assertOk();

        $this->actingAs($this->owner, 'sanctum');
        $fixture['debitAccount']->update(['is_active' => false]);
        $this->postJson('/api/accounting/journal-entries/'.$entry['id'].'/post', [
            'idempotency_key' => 'INACTIVE-ACCOUNT',
        ])->assertUnprocessable()->assertJsonValidationErrors('lines.0.account_id');
        $fixture['debitAccount']->update(['is_active' => true]);
        $this->putJson('/api/accounting/periods/'.$fixture['period']->id, ['is_open' => false])
            ->assertOk();
        $this->postJson('/api/accounting/journal-entries/'.$entry['id'].'/post', [
            'idempotency_key' => 'CLOSED-POST',
        ])->assertUnprocessable()->assertJsonValidationErrors('period_id');

        $member = User::factory()->create(['role' => 'member', 'status' => 'active']);
        $this->actingAs($member, 'sanctum');
        $this->postJson('/api/accounting/journal-entries/'.$entry['id'].'/post', [
            'idempotency_key' => 'NO-POST-PERMISSION',
        ])->assertForbidden();

        $this->actingAs($this->owner, 'sanctum');
        $this->putJson('/api/accounting/periods/'.$fixture['period']->id, ['is_open' => true])->assertOk();
        $this->postJson('/api/accounting/journal-entries/'.$entry['id'].'/post', [
            'idempotency_key' => 'OPEN-POST',
        ])->assertOk()->assertJsonPath('entry.status', 'posted');
    }

    public function test_posting_is_idempotent_numbers_are_unique_and_ledger_write_is_atomic(): void
    {
        $fixture = $this->accountingFixture();
        $payload = $this->draftPayload($fixture, '1000.00', '1000.00');
        $first = $this->postJson('/api/accounting/journal-entries', $payload)->assertCreated()->json('entry');
        $second = $this->postJson('/api/accounting/journal-entries', $payload)->assertCreated()->json('entry');
        foreach ([$first, $second] as $entry) {
            $this->postJson('/api/accounting/journal-entries/'.$entry['id'].'/submit-review')->assertOk();
        }

        $reviewer = User::factory()->create(['role' => 'reviewer', 'status' => 'active']);
        $this->actingAs($reviewer, 'sanctum');
        foreach ([$first, $second] as $entry) {
            $this->postJson('/api/accounting/journal-entries/'.$entry['id'].'/approve')->assertOk();
        }
        $this->actingAs($this->owner, 'sanctum');

        $this->installLedgerFailureTrigger();
        $this->postJson('/api/accounting/journal-entries/'.$first['id'].'/post', [
            'idempotency_key' => 'ATOMIC-POST-1',
        ])->assertServerError();
        $this->removeLedgerFailureTrigger();
        $this->assertDatabaseHas('accounting_journal_entries', [
            'id' => $first['id'],
            'status' => 'approved',
            'entry_number' => null,
            'posted_at' => null,
        ]);
        $this->assertDatabaseMissing('audit_logs', [
            'entity_uuid' => $first['id'],
            'action' => 'accounting_journal_posted',
        ]);
        $this->assertSame(0, AccountingLedgerLine::count());

        $post = ['idempotency_key' => 'ATOMIC-POST-1'];
        $posted = $this->postJson('/api/accounting/journal-entries/'.$first['id'].'/post', $post)
            ->assertOk()
            ->assertJsonPath('entry.entry_number', 1)
            ->json('entry');
        $this->postJson('/api/accounting/journal-entries/'.$first['id'].'/post', $post)
            ->assertOk()
            ->assertJsonPath('entry.entry_number', 1);
        $this->postJson('/api/accounting/journal-entries/'.$first['id'].'/post', [
            'idempotency_key' => 'DIFFERENT-POST-KEY',
        ])->assertStatus(409);
        $secondPosted = $this->postJson('/api/accounting/journal-entries/'.$second['id'].'/post', [
            'idempotency_key' => 'ATOMIC-POST-2',
        ])->assertOk()->json('entry');

        $this->assertSame(1, $posted['entry_number']);
        $this->assertSame(2, $secondPosted['entry_number']);
        $this->assertSame(4, AccountingLedgerLine::count());
        $this->assertDatabaseCount('accounting_journal_entry_status_history', 8);

        try {
            DB::transaction(function () use ($second): void {
                AccountingJournalEntry::query()->whereKey($second['id'])->update(['entry_number' => 1]);
            });
            $this->fail('The database must reject duplicate final numbers in one period.');
        } catch (QueryException) {
            $this->assertDatabaseHas('accounting_journal_entries', [
                'id' => $second['id'],
                'entry_number' => 2,
            ]);
        }
    }

    public function test_reversal_is_linked_and_posted_without_mutating_original(): void
    {
        $fixture = $this->accountingFixture();
        $payload = $this->draftPayload($fixture, '150.25', '150.25');
        $entry = $this->postJson('/api/accounting/journal-entries', $payload)->assertCreated()->json('entry');
        $this->postJson('/api/accounting/journal-entries/'.$entry['id'].'/submit-review')->assertOk();
        $reviewer = User::factory()->create(['role' => 'reviewer', 'status' => 'active']);
        $this->actingAs($reviewer, 'sanctum');
        $this->postJson('/api/accounting/journal-entries/'.$entry['id'].'/approve')->assertOk();
        $this->actingAs($this->owner, 'sanctum');
        $original = $this->postJson('/api/accounting/journal-entries/'.$entry['id'].'/post', [
            'idempotency_key' => 'ORIGINAL-POST',
        ])->assertOk()->json('entry');
        $originalLines = $original['lines'];

        $reversalPayload = [
            'period_id' => $fixture['period']->id,
            'entry_date' => '2026-01-20',
            'reason' => 'تصحيح القيد بسبب إدخال العملية مرتين.',
            'idempotency_key' => 'REVERSAL-REQUEST-1',
        ];
        $reversal = $this->postJson('/api/accounting/journal-entries/'.$entry['id'].'/reverse', $reversalPayload)
            ->assertCreated()
            ->assertJsonPath('entry.status', 'draft')
            ->assertJsonPath('entry.reversal_of.id', $entry['id'])
            ->assertJsonPath('entry.lines.0.credit_amount', '150.25')
            ->assertJsonPath('entry.lines.1.debit_amount', '150.25')
            ->json('entry');
        $this->postJson('/api/accounting/journal-entries/'.$entry['id'].'/reverse', $reversalPayload)
            ->assertOk()
            ->assertJsonPath('created', false)
            ->assertJsonPath('entry.id', $reversal['id']);
        $this->assertSame($originalLines, $this->getJson('/api/accounting/journal-entries/'.$entry['id'])->json('entry.lines'));
        $this->assertDatabaseHas('accounting_journal_entries', [
            'id' => $entry['id'],
            'status' => 'posted',
            'entry_number' => 1,
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'entity_uuid' => $entry['id'],
            'action' => 'accounting_journal_reversal_requested',
        ]);

        $this->postJson('/api/accounting/journal-entries/'.$reversal['id'].'/submit-review')->assertOk();
        $this->actingAs($reviewer, 'sanctum');
        $this->postJson('/api/accounting/journal-entries/'.$reversal['id'].'/approve')->assertOk();
        $this->actingAs($this->owner, 'sanctum');
        $this->postJson('/api/accounting/journal-entries/'.$reversal['id'].'/post', [
            'idempotency_key' => 'REVERSAL-POST',
        ])->assertOk()->assertJsonPath('entry.status', 'posted')->assertJsonPath('entry.entry_number', 2);

        $originalAfter = $this->getJson('/api/accounting/journal-entries/'.$entry['id'])
            ->assertOk()
            ->assertJsonPath('entry.posted_reversal.id', $reversal['id'])
            ->json('entry');
        $this->assertSame($originalLines, $originalAfter['lines']);
        $this->assertSame('posted', $originalAfter['status']);
        $this->assertSame(1, $originalAfter['entry_number']);
        $this->assertSame(4, AccountingLedgerLine::count());
    }

    public function test_workflow_actions_are_scoped_to_company_and_transition_history_is_audited(): void
    {
        $fixture = $this->accountingFixture();
        $entry = $this->postJson('/api/accounting/journal-entries', $this->draftPayload($fixture, '10.00', '10.00'))
            ->assertCreated()
            ->json('entry');
        $otherCompany = Company::create(['legal_name' => 'منشأة عزل القيود', 'setup_status' => 'completed']);
        $otherYear = AccountingFiscalYear::create([
            'company_id' => $otherCompany->id,
            'name' => 'سنة منشأة العزل',
            'starts_on' => '2026-01-01',
            'ends_on' => '2026-12-31',
        ]);
        $otherPeriod = AccountingPeriod::create([
            'company_id' => $otherCompany->id,
            'fiscal_year_id' => $otherYear->id,
            'name' => 'فترة منشأة العزل',
            'starts_on' => '2026-01-01',
            'ends_on' => '2026-01-31',
        ]);
        $otherEntry = AccountingJournalEntry::create([
            'company_id' => $otherCompany->id,
            'period_id' => $otherPeriod->id,
            'entry_date' => '2026-01-15',
            'description' => 'قيد خارجي',
            'status' => 'draft',
            'created_by' => $this->owner->id,
        ]);
        $this->postJson('/api/accounting/journal-entries/'.$otherEntry->id.'/submit-review')->assertNotFound();

        $this->postJson('/api/accounting/journal-entries/'.$entry['id'].'/submit-review')->assertOk();
        $this->assertDatabaseHas('accounting_journal_entry_status_history', [
            'company_id' => $fixture['company']->id,
            'journal_entry_id' => $entry['id'],
            'from_status' => 'draft',
            'to_status' => 'pending_review',
            'changed_by' => $this->owner->id,
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'company_id' => $fixture['company']->id,
            'entity_uuid' => $entry['id'],
            'action' => 'accounting_journal_submitted',
        ]);
    }

    public function test_journal_pdf_export_is_company_scoped_and_has_pdf_signature(): void
    {
        $fixture = $this->accountingFixture();
        $entry = $this->postJson('/api/accounting/journal-entries', $this->draftPayload($fixture, '1000.00', '1000.00'))
            ->assertCreated()
            ->json('entry');

        $pdf = $this->get('/api/accounting/journal-entries/'.$entry['id'].'/export/pdf')
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF', $pdf->getContent());

        $other = User::factory()->create(['role' => 'hr', 'status' => 'active']);
        \App\Models\CompanyMembership::create([
            'company_id' => $fixture['company']->id,
            'user_id' => $other->id,
            'role' => 'member',
            'permissions_json' => [],
            'status' => 'active',
        ]);
        $this->actingAs($other, 'sanctum');
        $this->get('/api/accounting/journal-entries/'.$entry['id'].'/export/pdf')
            ->assertForbidden();
    }

    private function accountingFixture(): array
    {
        $company = $this->testCompany();
        $debitAccount = AccountingAccount::create([
            'company_id' => $company->id,
            'code' => '1000',
            'name_ar' => 'النقدية',
            'category' => 'asset',
            'is_group' => false,
            'is_active' => true,
        ]);
        $creditAccount = AccountingAccount::create([
            'company_id' => $company->id,
            'code' => '2000',
            'name_ar' => 'الموردون',
            'category' => 'liability',
            'is_group' => false,
            'is_active' => true,
        ]);
        $year = AccountingFiscalYear::create([
            'company_id' => $company->id,
            'name' => 'السنة 2026',
            'starts_on' => '2026-01-01',
            'ends_on' => '2026-12-31',
        ]);
        $period = AccountingPeriod::create([
            'company_id' => $company->id,
            'fiscal_year_id' => $year->id,
            'name' => 'يناير',
            'starts_on' => '2026-01-01',
            'ends_on' => '2026-01-31',
            'is_open' => true,
        ]);

        return compact('company', 'debitAccount', 'creditAccount', 'year', 'period');
    }

    private function draftPayload(array $fixture, string $debit = '1250.10', string $credit = '1000.00'): array
    {
        return [
            'period_id' => $fixture['period']->id,
            'entry_date' => '2026-01-15',
            'description' => 'شراء معدات',
            'reference' => null,
            'lines' => [
                [
                    'account_id' => $fixture['debitAccount']->id,
                    'description' => null,
                    'debit_amount' => $debit,
                    'credit_amount' => null,
                ],
                [
                    'account_id' => $fixture['creditAccount']->id,
                    'description' => 'مقابل العملية',
                    'debit_amount' => null,
                    'credit_amount' => $credit,
                ],
            ],
        ];
    }

    private function installLedgerFailureTrigger(): void
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
                CREATE OR REPLACE FUNCTION accounting_test_fail_ledger_fn()
                RETURNS trigger
                LANGUAGE plpgsql
                AS $$
                BEGIN
                    RAISE EXCEPTION 'forced ledger failure';
                    RETURN NEW;
                END;
                $$
                SQL);
            DB::unprepared('CREATE TRIGGER accounting_test_fail_ledger BEFORE INSERT ON accounting_ledger_lines FOR EACH ROW EXECUTE FUNCTION accounting_test_fail_ledger_fn()');

            return;
        }

        DB::unprepared("CREATE TRIGGER accounting_test_fail_ledger BEFORE INSERT ON accounting_ledger_lines BEGIN SELECT RAISE(ABORT, 'forced ledger failure'); END");
    }

    private function removeLedgerFailureTrigger(): void
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::unprepared('DROP TRIGGER accounting_test_fail_ledger ON accounting_ledger_lines');
            DB::unprepared('DROP FUNCTION accounting_test_fail_ledger_fn()');

            return;
        }

        DB::unprepared('DROP TRIGGER accounting_test_fail_ledger');
    }
}
