<?php

namespace Tests\Feature;

use App\Models\AccountingAccount;
use App\Models\AccountingFiscalYear;
use App\Models\AccountingOpeningBalanceBatch;
use App\Models\AccountingPeriod;
use App\Models\CompanyFinancialSetupVersion;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\UsesCompanyContext;
use Tests\TestCase;

class AccountingOpeningBalanceTest extends TestCase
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

    public function test_balanced_opening_balance_creates_draft_journal_once_and_is_audited(): void
    {
        $fixture = $this->fixture();

        $response = $this->postJson('/api/accounting/opening-balances', [
            'fiscal_year_id' => $fixture['year']->id,
            'lines' => [
                ['account_id' => $fixture['cash']->id, 'debit_amount' => '1000.00', 'credit_amount' => null],
                ['account_id' => $fixture['capital']->id, 'debit_amount' => null, 'credit_amount' => '1000.00'],
            ],
        ])
            ->assertCreated()
            ->assertJsonPath('batch.opening_date', '2026-01-01')
            ->assertJsonPath('batch.currency_code', 'SAR')
            ->assertJsonPath('batch.journal_status', 'draft');

        $batchId = $response->json('batch.id');
        $entryId = $response->json('batch.journal_entry_id');

        $this->assertDatabaseHas('accounting_opening_balance_batches', [
            'id' => $batchId,
            'company_id' => $fixture['company']->id,
            'fiscal_year_id' => $fixture['year']->id,
            'journal_entry_id' => $entryId,
        ]);
        $batch = AccountingOpeningBalanceBatch::query()->findOrFail($batchId);
        $entry = \App\Models\AccountingJournalEntry::query()->findOrFail($entryId);
        $this->assertSame($batch->getKey(), $entry->source_id);
        $this->assertSame('opening_balance', $entry->source_type);
        $this->assertSame('draft', $entry->status);
        $this->assertDatabaseCount('accounting_journal_entry_lines', 2);
        $this->assertDatabaseHas('audit_logs', [
            'company_id' => $fixture['company']->id,
            'action' => 'accounting_opening_balance_draft_created',
            'entity_uuid' => $batchId,
        ]);

        $this->postJson('/api/accounting/opening-balances', [
            'fiscal_year_id' => $fixture['year']->id,
            'lines' => [
                ['account_id' => $fixture['cash']->id, 'debit_amount' => '1000.00', 'credit_amount' => null],
                ['account_id' => $fixture['capital']->id, 'debit_amount' => null, 'credit_amount' => '1000.00'],
            ],
        ])->assertStatus(409);

        $this->assertSame(1, AccountingOpeningBalanceBatch::count());
    }

    public function test_opening_balance_without_approved_financial_setup_returns_actionable_conflict(): void
    {
        $fixture = $this->fixture();
        CompanyFinancialSetupVersion::query()
            ->where('company_id', $fixture['company']->id)
            ->delete();

        $this->postJson('/api/accounting/opening-balances', [
            'fiscal_year_id' => $fixture['year']->id,
            'lines' => [
                ['account_id' => $fixture['cash']->id, 'debit_amount' => '1000.00', 'credit_amount' => null],
                ['account_id' => $fixture['capital']->id, 'debit_amount' => null, 'credit_amount' => '1000.00'],
            ],
        ])
            ->assertStatus(409)
            ->assertJsonPath('message', 'لا يوجد إعداد مالي معتمد لهذه المنشأة. احفظ الإعداد المالي وراجعه ثم اعتمده، واختر أسلوب ميزان مراجعة افتتاحي قبل إنشاء الدفعة.');

        $this->assertDatabaseCount('accounting_opening_balance_batches', 0);
        $this->assertDatabaseCount('accounting_journal_entries', 0);
    }

    public function test_unbalanced_foreign_or_unpostable_opening_lines_are_rejected(): void
    {
        $fixture = $this->fixture();

        $this->postJson('/api/accounting/opening-balances', [
            'fiscal_year_id' => $fixture['year']->id,
            'lines' => [
                ['account_id' => $fixture['cash']->id, 'debit_amount' => '100.00', 'credit_amount' => null],
                ['account_id' => $fixture['capital']->id, 'debit_amount' => null, 'credit_amount' => '99.00'],
            ],
        ])->assertUnprocessable()->assertJsonValidationErrors('lines');

        $foreignAccount = AccountingAccount::create([
            'company_id' => $fixture['otherCompany']->id,
            'code' => '9001',
            'name_ar' => 'حساب خارجي',
            'category' => 'asset',
            'is_group' => false,
            'is_active' => true,
        ]);
        $this->postJson('/api/accounting/opening-balances', [
            'fiscal_year_id' => $fixture['year']->id,
            'lines' => [
                ['account_id' => $fixture['cash']->id, 'debit_amount' => '100.00', 'credit_amount' => null],
                ['account_id' => $foreignAccount->id, 'debit_amount' => null, 'credit_amount' => '100.00'],
            ],
        ])->assertUnprocessable()->assertJsonValidationErrors('lines.1.account_id');

        $this->assertDatabaseCount('accounting_opening_balance_batches', 0);
        $this->assertDatabaseCount('accounting_journal_entries', 0);
    }

    public function test_opening_draft_uses_normal_review_approval_and_posting_workflow(): void
    {
        $fixture = $this->fixture();
        $entryId = $this->postJson('/api/accounting/opening-balances', [
            'fiscal_year_id' => $fixture['year']->id,
            'lines' => [
                ['account_id' => $fixture['cash']->id, 'debit_amount' => '250.25', 'credit_amount' => null],
                ['account_id' => $fixture['capital']->id, 'debit_amount' => null, 'credit_amount' => '250.25'],
            ],
        ])->assertCreated()->json('batch.journal_entry_id');

        $this->postJson('/api/accounting/journal-entries/'.$entryId.'/submit-review')
            ->assertOk()
            ->assertJsonPath('entry.status', 'pending_review');

        $reviewer = User::factory()->create(['role' => 'reviewer', 'status' => 'active']);
        $this->actingAs($reviewer, 'sanctum');
        $this->postJson('/api/accounting/journal-entries/'.$entryId.'/approve')
            ->assertOk()
            ->assertJsonPath('entry.status', 'approved');

        $this->actingAs($this->owner, 'sanctum');
        $this->postJson('/api/accounting/journal-entries/'.$entryId.'/post', [
            'idempotency_key' => 'opening-post-1',
        ])
            ->assertOk()
            ->assertJsonPath('entry.status', 'posted');

        $this->assertDatabaseCount('accounting_ledger_lines', 2);
        $this->assertDatabaseHas('accounting_journal_entries', [
            'id' => $entryId,
            'source_type' => 'opening_balance',
            'status' => 'posted',
        ]);
    }

    private function fixture(): array
    {
        $company = $this->testCompany();
        $otherCompany = \App\Models\Company::create([
            'legal_name' => 'منشأة خارجية للأرصدة',
            'setup_status' => 'completed',
        ]);

        CompanyFinancialSetupVersion::create([
            'company_id' => $company->id,
            'version' => 1,
            'revision' => 1,
            'status' => 'approved',
            'base_currency' => 'SAR',
            'fiscal_year_start' => '2026-01-01',
            'fiscal_year_end' => '2026-12-31',
            'opening_balance_approach' => 'trial_balance',
            'created_by' => $this->owner->id,
        ]);

        $cash = AccountingAccount::create([
            'company_id' => $company->id,
            'code' => '1000',
            'name_ar' => 'النقدية',
            'category' => 'asset',
            'is_group' => false,
            'is_active' => true,
        ]);
        $capital = AccountingAccount::create([
            'company_id' => $company->id,
            'code' => '3000',
            'name_ar' => 'رأس المال',
            'category' => 'equity',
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

        return compact('company', 'otherCompany', 'cash', 'capital', 'year', 'period');
    }
}
