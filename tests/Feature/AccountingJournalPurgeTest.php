<?php

namespace Tests\Feature;

use App\Models\AccountingAccount;
use App\Models\AccountingFiscalYear;
use App\Models\AccountingJournalEntry;
use App\Models\AccountingJournalEntryLine;
use App\Models\AccountingJournalEntryStatusHistory;
use App\Models\AccountingLedgerLine;
use App\Models\AccountingPeriod;
use App\Models\CompanyFinancialSetupVersion;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\UsesCompanyContext;
use Tests\TestCase;

class AccountingJournalPurgeTest extends TestCase
{
    use RefreshDatabase;
    use UsesCompanyContext;

    public function test_purge_requires_explicit_confirmation_and_archive_can_restore_all_dependent_records(): void
    {
        $owner = User::factory()->create(['role' => 'admin', 'status' => 'active']);
        $this->actingAs($owner, 'sanctum');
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
        $account = AccountingAccount::create([
            'company_id' => $company->id,
            'code' => '1000',
            'name_ar' => 'الصندوق',
            'category' => 'asset',
            'is_group' => false,
            'is_active' => true,
        ]);
        $original = $this->createEntry($company->id, $period->id, $owner->id, 1, 'draft');
        $reversal = $this->createEntry($company->id, $period->id, $owner->id, 2, 'posted');
        $original->update(['posted_reversal_of_id' => $reversal->id]);
        $reversal->update(['reversal_of_id' => $original->id]);
        $this->createLineAndLedger($company->id, $period->id, $account->id, $original, $owner->id);
        $this->createLineAndLedger($company->id, $period->id, $account->id, $reversal, $owner->id);
        $financialSetupVersion = CompanyFinancialSetupVersion::create([
            'company_id' => $company->id,
            'version' => 1,
        ]);
        DB::table('accounting_opening_balance_batches')->insert([
            'id' => (string) Str::uuid(),
            'company_id' => $company->id,
            'fiscal_year_id' => $year->id,
            'financial_setup_version_id' => $financialSetupVersion->id,
            'journal_entry_id' => $original->id,
            'opening_date' => '2026-01-01',
            'currency_code' => 'SAR',
            'created_by' => $owner->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        Storage::fake('local');

        $this->artisan('accounting:journals:purge', ['--no-interaction' => true])
            ->assertExitCode(1);
        $this->assertDatabaseCount('accounting_journal_entries', 2);
        config(['app.env' => 'production']);
        $this->artisan('accounting:journals:purge', [
            '--confirm' => 'PURGE-ALL-ACCOUNTING-JOURNALS',
        ])->assertExitCode(1);
        $this->artisan('accounting:journals:purge', [
            '--confirm' => 'PURGE-ALL-ACCOUNTING-JOURNALS',
            '--allow-production' => true,
            '--no-interaction' => true,
        ])->assertExitCode(1);
        $this->assertDatabaseCount('accounting_journal_entries', 2);

        config(['app.env' => 'testing']);
        $this->artisan('accounting:journals:purge', [
            '--confirm' => 'PURGE-ALL-ACCOUNTING-JOURNALS',
        ])->assertExitCode(0);

        $this->assertDatabaseCount('accounting_journal_entries', 0);
        $this->assertDatabaseCount('accounting_journal_entry_lines', 0);
        $this->assertDatabaseCount('accounting_ledger_lines', 0);
        $this->assertDatabaseCount('accounting_journal_entry_status_history', 0);
        $this->assertDatabaseCount('accounting_opening_balance_batches', 0);
        $this->assertDatabaseHas('accounting_accounts', ['id' => $account->id]);
        $this->assertDatabaseHas('accounting_fiscal_years', ['id' => $year->id]);
        $this->assertDatabaseHas('accounting_periods', ['id' => $period->id]);
        $this->assertDatabaseHas('company_financial_setup_versions', ['id' => $financialSetupVersion->id]);
        $this->assertDatabaseHas('users', ['id' => $owner->id]);

        $archives = Storage::disk('local')->files('accounting-journal-purge');
        $this->assertCount(1, $archives);
        $this->artisan('accounting:journals:restore', [
            'archive' => basename($archives[0]),
            '--confirm' => 'RESTORE-ACCOUNTING-JOURNALS',
        ])->assertExitCode(0);

        $this->assertDatabaseCount('accounting_journal_entries', 2);
        $this->assertDatabaseCount('accounting_journal_entry_lines', 2);
        $this->assertDatabaseCount('accounting_ledger_lines', 2);
        $this->assertDatabaseCount('accounting_journal_entry_status_history', 2);
        $this->assertDatabaseCount('accounting_opening_balance_batches', 1);
        $this->assertDatabaseHas('accounting_journal_entries', [
            'id' => $reversal->id,
            'reversal_of_id' => $original->id,
        ]);
        $this->assertDatabaseHas('accounting_journal_entries', [
            'id' => $original->id,
            'posted_reversal_of_id' => $reversal->id,
        ]);
        Storage::disk('local')->deleteDirectory('accounting-journal-purge');
    }

    private function createEntry(string $companyId, int $periodId, int $userId, int $number, string $status): AccountingJournalEntry
    {
        $entry = AccountingJournalEntry::create([
            'company_id' => $companyId,
            'period_id' => $periodId,
            'entry_date' => '2026-01-15',
            'description' => 'قيد اختبار '.$number,
            'status' => $status,
            'entry_number' => $number,
            'created_by' => $userId,
            'updated_by' => $userId,
            'posted_by' => $status === 'posted' ? $userId : null,
            'posted_at' => $status === 'posted' ? now() : null,
        ]);
        AccountingJournalEntryStatusHistory::create([
            'company_id' => $companyId,
            'journal_entry_id' => $entry->id,
            'from_status' => null,
            'to_status' => $status,
            'changed_by' => $userId,
            'created_at' => now(),
        ]);

        return $entry;
    }

    private function createLineAndLedger(string $companyId, int $periodId, int $accountId, AccountingJournalEntry $entry, int $userId): void
    {
        $line = AccountingJournalEntryLine::create([
            'company_id' => $companyId,
            'journal_entry_id' => $entry->id,
            'line_number' => 1,
            'account_id' => $accountId,
            'description' => 'بند اختبار',
            'side' => 'debit',
            'amount_minor' => 100,
        ]);
        AccountingLedgerLine::create([
            'company_id' => $companyId,
            'journal_entry_id' => $entry->id,
            'journal_entry_line_id' => $line->id,
            'period_id' => $periodId,
            'entry_number' => $entry->entry_number,
            'entry_date' => $entry->entry_date,
            'account_id' => $accountId,
            'description' => 'بند اختبار',
            'side' => 'debit',
            'amount_minor' => 100,
        ]);
    }
}
