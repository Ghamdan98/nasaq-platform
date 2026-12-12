<?php

namespace Tests\Feature;

use App\Models\AccountingAccount;
use App\Models\AccountingFiscalYear;
use App\Models\AccountingJournalEntry;
use App\Models\AccountingJournalEntryLine;
use App\Models\AccountingLedgerLine;
use App\Models\AccountingPeriod;
use App\Models\Company;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\UsesCompanyContext;
use Tests\TestCase;

class AccountingReportTest extends TestCase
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

    public function test_trial_balance_uses_posted_ledger_lines_rolls_up_accounts_and_is_company_scoped(): void
    {
        $company = $this->testCompany();
        $assets = $this->account($company->id, '1000', 'الأصول', true);
        $cash = $this->account($company->id, '1010', 'النقدية', false, $assets->id);
        $equity = $this->account($company->id, '3000', 'حقوق الملكية', true);
        $retainedEarnings = $this->account($company->id, '3100', 'الأرباح المبقاة', false, $equity->id);
        $year = AccountingFiscalYear::create([
            'company_id' => $company->id,
            'name' => 'السنة المالية',
            'starts_on' => '2026-01-01',
            'ends_on' => '2026-12-31',
        ]);
        $period = AccountingPeriod::create([
            'company_id' => $company->id,
            'fiscal_year_id' => $year->id,
            'name' => 'الفترة السنوية',
            'starts_on' => '2026-01-01',
            'ends_on' => '2026-12-31',
        ]);

        $this->entryWithLedger($company->id, $period->id, '2026-01-15', 1, $cash, $retainedEarnings, 10000);
        $this->entryWithLedger($company->id, $period->id, '2026-02-10', 2, $cash, $retainedEarnings, 3000);
        $this->entryWithLedger($company->id, $period->id, '2026-03-05', 3, $cash, $retainedEarnings, 5000);
        $this->entryWithLedger($company->id, $period->id, '2026-02-12', null, $cash, $retainedEarnings, 99000, false);

        $otherCompany = Company::create(['legal_name' => 'منشأة أخرى', 'setup_status' => 'completed']);
        $otherCash = $this->account($otherCompany->id, '1010', 'نقدية أخرى', false);
        $otherEquity = $this->account($otherCompany->id, '3100', 'حقوق ملكية أخرى', false);
        $otherYear = AccountingFiscalYear::create([
            'company_id' => $otherCompany->id,
            'name' => 'سنة أخرى',
            'starts_on' => '2026-01-01',
            'ends_on' => '2026-12-31',
        ]);
        $otherPeriod = AccountingPeriod::create([
            'company_id' => $otherCompany->id,
            'fiscal_year_id' => $otherYear->id,
            'name' => 'فترة أخرى',
            'starts_on' => '2026-01-01',
            'ends_on' => '2026-12-31',
        ]);
        $this->entryWithLedger($otherCompany->id, $otherPeriod->id, '2026-02-10', 1, $otherCash, $otherEquity, 500000);

        $response = $this->getJson('/api/accounting/reports/trial-balance?from_date=2026-02-01&to_date=2026-02-28')
            ->assertOk()
            ->assertJsonPath('totals.opening_debit', '100.00')
            ->assertJsonPath('totals.opening_credit', '100.00')
            ->assertJsonPath('totals.period_debit', '30.00')
            ->assertJsonPath('totals.period_credit', '30.00')
            ->assertJsonPath('totals.closing_debit', '130.00')
            ->assertJsonPath('totals.closing_credit', '130.00')
            ->assertJsonPath('totals.is_balanced', true);

        $accounts = collect($response->json('accounts'))->keyBy('code');
        $this->assertSame('130.00', $accounts['1000']['closing_debit']);
        $this->assertSame('130.00', $accounts['1010']['closing_debit']);
        $this->assertSame('130.00', $accounts['3000']['closing_credit']);
        $this->assertSame('130.00', $accounts['3100']['closing_credit']);
        $this->assertSame(1, $accounts['1010']['level']);
        $this->assertCount(4, $accounts);
    }

    public function test_trial_balance_requires_a_valid_ordered_date_range(): void
    {
        $this->testCompany();

        $this->getJson('/api/accounting/reports/trial-balance?from_date=2026-03-01&to_date=2026-02-28')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('to_date');

        $this->getJson('/api/accounting/reports/trial-balance?from_date=not-a-date&to_date=2026-02-28')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('from_date');
    }

    public function test_financial_position_uses_posted_ledger_and_is_company_scoped(): void
    {
        $company = $this->testCompany();
        $assets = $this->account($company->id, '1000', 'الأصول', true);
        $cash = $this->account($company->id, '1010', 'النقدية', false, $assets->id);
        $equity = $this->account($company->id, '3000', 'حقوق الملكية', true);
        $capital = $this->account($company->id, '3100', 'رأس المال', false, $equity->id);
        $year = AccountingFiscalYear::create([
            'company_id' => $company->id,
            'name' => 'السنة المالية',
            'starts_on' => '2026-01-01',
            'ends_on' => '2026-12-31',
        ]);
        $period = AccountingPeriod::create([
            'company_id' => $company->id,
            'fiscal_year_id' => $year->id,
            'name' => 'الفترة السنوية',
            'starts_on' => '2026-01-01',
            'ends_on' => '2026-12-31',
        ]);
        $this->entryWithLedger($company->id, $period->id, '2026-02-10', 1, $cash, $capital, 100000);

        $otherCompany = Company::create(['legal_name' => 'منشأة أخرى', 'setup_status' => 'completed']);
        $otherCash = $this->account($otherCompany->id, '1010', 'نقدية أخرى', false);
        $otherCapital = $this->account($otherCompany->id, '3100', 'رأس مال آخر', false);
        $otherYear = AccountingFiscalYear::create([
            'company_id' => $otherCompany->id,
            'name' => 'سنة أخرى',
            'starts_on' => '2026-01-01',
            'ends_on' => '2026-12-31',
        ]);
        $otherPeriod = AccountingPeriod::create([
            'company_id' => $otherCompany->id,
            'fiscal_year_id' => $otherYear->id,
            'name' => 'فترة أخرى',
            'starts_on' => '2026-01-01',
            'ends_on' => '2026-12-31',
        ]);
        $this->entryWithLedger($otherCompany->id, $otherPeriod->id, '2026-02-10', 1, $otherCash, $otherCapital, 500000);

        $this->getJson('/api/accounting/reports/financial-position?as_of_date=2026-02-28')
            ->assertOk()
            ->assertJsonPath('totals.assets', '1000.00')
            ->assertJsonPath('totals.liabilities', '0.00')
            ->assertJsonPath('totals.equity', '1000.00')
            ->assertJsonPath('totals.liabilities_and_equity', '1000.00')
            ->assertJsonPath('totals.is_balanced', true);
    }

    public function test_income_statement_uses_period_posted_movements_and_excludes_drafts(): void
    {
        $company = $this->testCompany();
        $cash = $this->account($company->id, '1010', 'النقدية', false);
        $sales = $this->account($company->id, '4101', 'مبيعات محلية', false);
        $sales->category = 'revenue';
        $sales->save();
        $rent = $this->account($company->id, '6201', 'الإيجارات', false);
        $rent->category = 'expense';
        $rent->save();
        $year = AccountingFiscalYear::create([
            'company_id' => $company->id,
            'name' => 'السنة المالية',
            'starts_on' => '2026-01-01',
            'ends_on' => '2026-12-31',
        ]);
        $period = AccountingPeriod::create([
            'company_id' => $company->id,
            'fiscal_year_id' => $year->id,
            'name' => 'الفترة السنوية',
            'starts_on' => '2026-01-01',
            'ends_on' => '2026-12-31',
        ]);
        $this->entryWithLedger($company->id, $period->id, '2026-02-10', 1, $cash, $sales, 100000);
        $this->entryWithLedger($company->id, $period->id, '2026-02-12', 2, $rent, $cash, 50000);
        $this->entryWithLedger($company->id, $period->id, '2026-02-15', null, $cash, $sales, 250000, false);

        $this->getJson('/api/accounting/reports/income-statement?from_date=2026-02-01&to_date=2026-02-28')
            ->assertOk()
            ->assertJsonPath('totals.revenue', '1000.00')
            ->assertJsonPath('totals.expense', '500.00')
            ->assertJsonPath('totals.net_income', '500.00')
            ->assertJsonPath('totals.is_profit', true);
    }

    public function test_trial_balance_exports_excel_and_pdf_with_current_filters(): void
    {
        $company = $this->testCompany();
        $cash = $this->account($company->id, '1010', 'النقدية', false);
        $equity = $this->account($company->id, '3100', 'رأس المال', false);
        $year = AccountingFiscalYear::create([
            'company_id' => $company->id,
            'name' => 'السنة المالية',
            'starts_on' => '2026-01-01',
            'ends_on' => '2026-12-31',
        ]);
        $period = AccountingPeriod::create([
            'company_id' => $company->id,
            'fiscal_year_id' => $year->id,
            'name' => 'الفترة السنوية',
            'starts_on' => '2026-01-01',
            'ends_on' => '2026-12-31',
        ]);
        $this->entryWithLedger($company->id, $period->id, '2026-02-10', 1, $cash, $equity, 10000);

        $xlsx = $this->get('/api/accounting/reports/trial-balance/export/xlsx?from_date=2026-02-01&to_date=2026-02-28')
            ->assertOk()
            ->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $this->assertStringStartsWith('PK', $xlsx->getContent());

        $pdf = $this->get('/api/accounting/reports/trial-balance/export/pdf?from_date=2026-02-01&to_date=2026-02-28')
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF', $pdf->getContent());
    }

    private function account(string $companyId, string $code, string $name, bool $isGroup, ?int $parentId = null): AccountingAccount
    {
        return AccountingAccount::create([
            'company_id' => $companyId,
            'code' => $code,
            'name_ar' => $name,
            'category' => $code[0] === '3' ? 'equity' : 'asset',
            'parent_account_id' => $parentId,
            'is_group' => $isGroup,
            'is_active' => true,
        ]);
    }

    private function entryWithLedger(
        string $companyId,
        int $periodId,
        string $date,
        ?int $entryNumber,
        AccountingAccount $debitAccount,
        AccountingAccount $creditAccount,
        int $amountMinor,
        bool $posted = true
    ): void {
        $entry = AccountingJournalEntry::create([
            'company_id' => $companyId,
            'period_id' => $periodId,
            'entry_date' => $date,
            'description' => 'قيد اختبار',
            'status' => $posted ? AccountingJournalEntry::STATUS_POSTED : AccountingJournalEntry::STATUS_DRAFT,
            'entry_number' => $entryNumber,
            'posted_at' => $posted ? now() : null,
            'posted_by' => $posted ? $this->owner->id : null,
            'created_by' => $this->owner->id,
            'updated_by' => $this->owner->id,
        ]);

        foreach ([$debitAccount, $creditAccount] as $index => $account) {
            $side = $index === 0 ? 'debit' : 'credit';
            $line = AccountingJournalEntryLine::create([
                'company_id' => $companyId,
                'journal_entry_id' => $entry->id,
                'line_number' => $index + 1,
                'account_id' => $account->id,
                'side' => $side,
                'amount_minor' => $amountMinor,
            ]);

            if ($posted) {
                AccountingLedgerLine::create([
                    'company_id' => $companyId,
                    'journal_entry_id' => $entry->id,
                    'journal_entry_line_id' => $line->id,
                    'period_id' => $periodId,
                    'entry_number' => $entryNumber,
                    'entry_date' => $date,
                    'account_id' => $account->id,
                    'side' => $side,
                    'amount_minor' => $amountMinor,
                ]);
            }
        }
    }
}
