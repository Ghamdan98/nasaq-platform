<?php

namespace Tests\Feature;

use App\Models\AccountingAccount;
use App\Models\AccountingFiscalYear;
use App\Models\AccountingJournalEntry;
use App\Models\AccountingJournalEntryLine;
use App\Models\AccountingJournalEntryStatusHistory;
use App\Models\AccountingLedgerLine;
use App\Models\AccountingPeriod;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Support\UsesCompanyContext;
use Tests\TestCase;

class AccountingChartResetTest extends TestCase
{
    use RefreshDatabase;
    use UsesCompanyContext;

    public function test_reset_archives_company_chart_and_journals_and_the_archive_restores_them(): void
    {
        $user = User::factory()->create(['role' => 'admin', 'status' => 'active']);
        $this->actingAs($user, 'sanctum');
        $company = $this->testCompany();
        $year = AccountingFiscalYear::create([
            'company_id' => $company->id,
            'name' => 'السنة المالية',
            'starts_on' => '2026-01-01',
            'ends_on' => '2026-12-31',
        ]);
        $period = AccountingPeriod::create([
            'company_id' => $company->id,
            'fiscal_year_id' => $year->id,
            'name' => 'يناير',
            'starts_on' => '2026-01-01',
            'ends_on' => '2026-01-31',
        ]);
        $parent = AccountingAccount::create([
            'company_id' => $company->id,
            'code' => '1000',
            'name_ar' => 'الأصول',
            'category' => 'asset',
            'is_group' => true,
            'is_active' => true,
        ]);
        $cash = AccountingAccount::create([
            'company_id' => $company->id,
            'code' => '1001',
            'name_ar' => 'الصندوق',
            'category' => 'asset',
            'parent_account_id' => $parent->id,
            'is_group' => false,
            'is_active' => true,
        ]);
        $expense = AccountingAccount::create([
            'company_id' => $company->id,
            'code' => '5001',
            'name_ar' => 'المصروفات',
            'category' => 'expense',
            'is_group' => false,
            'is_active' => true,
        ]);
        $entry = AccountingJournalEntry::create([
            'company_id' => $company->id,
            'period_id' => $period->id,
            'entry_date' => '2026-01-15',
            'description' => 'قيد اختبار',
            'status' => AccountingJournalEntry::STATUS_POSTED,
            'entry_number' => 1,
            'created_by' => $user->id,
            'updated_by' => $user->id,
            'posted_by' => $user->id,
            'posted_at' => now(),
        ]);
        AccountingJournalEntryStatusHistory::create([
            'company_id' => $company->id,
            'journal_entry_id' => $entry->id,
            'from_status' => null,
            'to_status' => AccountingJournalEntry::STATUS_POSTED,
            'changed_by' => $user->id,
            'created_at' => now(),
        ]);
        foreach ([$cash, $expense] as $index => $account) {
            $line = AccountingJournalEntryLine::create([
                'company_id' => $company->id,
                'journal_entry_id' => $entry->id,
                'line_number' => $index + 1,
                'account_id' => $account->id,
                'description' => 'بند اختبار',
                'side' => $index === 0 ? 'debit' : 'credit',
                'amount_minor' => 100,
            ]);
            AccountingLedgerLine::create([
                'company_id' => $company->id,
                'journal_entry_id' => $entry->id,
                'journal_entry_line_id' => $line->id,
                'period_id' => $period->id,
                'entry_number' => $entry->entry_number,
                'entry_date' => $entry->entry_date,
                'account_id' => $account->id,
                'description' => 'بند اختبار',
                'side' => $line->side,
                'amount_minor' => 100,
            ]);
        }
        Storage::fake('local');

        $this->artisan('accounting:chart:reset', ['company' => $company->id, '--no-interaction' => true])
            ->assertExitCode(1);
        $this->assertDatabaseCount('accounting_accounts', 3);
        $this->assertDatabaseCount('accounting_journal_entries', 1);

        config(['app.env' => 'production']);
        $this->artisan('accounting:chart:reset', [
            'company' => $company->id,
            '--confirm' => 'RESET-ACCOUNTING-CHART',
            '--no-interaction' => true,
        ])->assertExitCode(1);
        $this->assertDatabaseCount('accounting_accounts', 3);

        config(['app.env' => 'testing']);
        $this->artisan('accounting:chart:reset', [
            'company' => $company->id,
            '--confirm' => 'RESET-ACCOUNTING-CHART',
            '--no-interaction' => true,
        ])->assertExitCode(0);

        foreach ([
            'accounting_accounts',
            'accounting_journal_entries',
            'accounting_journal_entry_lines',
            'accounting_ledger_lines',
            'accounting_journal_entry_status_history',
            'accounting_opening_balance_batches',
        ] as $table) {
            $this->assertDatabaseCount($table, 0);
        }
        $this->assertDatabaseHas('accounting_periods', ['id' => $period->id]);
        $this->assertDatabaseHas('accounting_fiscal_years', ['id' => $year->id]);
        $this->assertDatabaseHas('companies', ['id' => $company->id]);
        $this->assertDatabaseHas('users', ['id' => $user->id]);

        $archives = Storage::disk('local')->files('accounting-chart-reset');
        $this->assertCount(1, $archives);
        $this->artisan('accounting:chart:restore', [
            'archive' => basename($archives[0]),
            '--confirm' => 'RESTORE-ACCOUNTING-CHART',
            '--no-interaction' => true,
        ])->assertExitCode(0);

        $this->assertDatabaseCount('accounting_accounts', 3);
        $this->assertDatabaseCount('accounting_journal_entries', 1);
        $this->assertDatabaseCount('accounting_journal_entry_lines', 2);
        $this->assertDatabaseCount('accounting_ledger_lines', 2);
        $this->assertDatabaseCount('accounting_journal_entry_status_history', 1);
        $this->assertDatabaseHas('accounting_accounts', [
            'id' => $cash->id,
            'parent_account_id' => $parent->id,
        ]);
        $this->assertDatabaseHas('accounting_journal_entries', [
            'id' => $entry->id,
            'status' => AccountingJournalEntry::STATUS_POSTED,
        ]);
        Storage::disk('local')->deleteDirectory('accounting-chart-reset');
    }
}
