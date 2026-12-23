<?php

namespace Tests\Feature;

use App\Models\AccountingAccount;
use App\Models\AccountingFiscalYear;
use App\Models\AccountingJournalEntry;
use App\Models\AccountingPeriod;
use App\Models\Company;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Tests\Support\UsesCompanyContext;
use Tests\TestCase;

class AccountingPeriodCloseChecklistTest extends TestCase
{
    use RefreshDatabase;
    use UsesCompanyContext;

    private User $owner;

    private array $fx;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = User::factory()->create(['role' => 'admin', 'status' => 'active']);
        $this->actingAs($this->owner, 'sanctum');
        $this->fx = $this->fixture();
    }

    public function test_clean_first_period_can_be_closed_with_opening_balance_warning(): void
    {
        $checklist = $this->checklist($this->fx['january']);

        $this->assertTrue($checklist['can_proceed']);
        $this->assertCheck($checklist, 'period_state', true, 'blocking');
        $this->assertCheck($checklist, 'pending_unposted_entries', true, 'blocking');
        $this->assertCheck($checklist, 'ledger_balanced', true, 'blocking');
        $this->assertCheck($checklist, 'ledger_matches_posted_entries', true, 'blocking');
        $this->assertCheck($checklist, 'previous_periods_closed', true, 'blocking');
        $this->assertCheck($checklist, 'draft_entries', true, 'warning');
        $this->assertCheck($checklist, 'opening_balance_posted', false, 'warning');
    }

    public function test_pending_or_approved_unposted_entries_block_but_drafts_only_warn(): void
    {
        $this->entry($this->fx['january'], AccountingJournalEntry::STATUS_DRAFT);
        $this->entry($this->fx['january'], AccountingJournalEntry::STATUS_RETURNED);

        $checklist = $this->checklist($this->fx['january']);
        $this->assertTrue($checklist['can_proceed']);
        $this->assertCheck($checklist, 'draft_entries', false, 'warning', 2);

        $this->entry($this->fx['january'], AccountingJournalEntry::STATUS_PENDING_REVIEW);
        $this->entry($this->fx['january'], AccountingJournalEntry::STATUS_APPROVED);

        $checklist = $this->checklist($this->fx['january']);
        $this->assertFalse($checklist['can_proceed']);
        $this->assertCheck($checklist, 'pending_unposted_entries', false, 'blocking', 2);
    }

    public function test_ledger_integrity_problems_block_closing(): void
    {
        $entryId = $this->entry($this->fx['january'], AccountingJournalEntry::STATUS_POSTED, withLines: true);
        // Only the debit line reached the ledger: unbalanced and incomplete.
        $this->ledgerLine($entryId, 1, 'debit', 10000);

        $checklist = $this->checklist($this->fx['january']);
        $this->assertFalse($checklist['can_proceed']);
        $this->assertCheck($checklist, 'ledger_balanced', false, 'blocking');
        $this->assertCheck($checklist, 'ledger_matches_posted_entries', false, 'blocking', 1);

        $this->ledgerLine($entryId, 2, 'credit', 10000);
        $checklist = $this->checklist($this->fx['january']);
        $this->assertTrue($checklist['can_proceed']);
    }

    public function test_periods_close_in_sequence(): void
    {
        $checklist = $this->checklist($this->fx['february']);
        $this->assertFalse($checklist['can_proceed']);
        $this->assertCheck($checklist, 'previous_periods_closed', false, 'blocking', 1);
        $this->assertArrayNotHasKey('opening_balance_posted', $this->keyed($checklist));

        $this->fx['january']->forceFill(['is_open' => false])->save();
        $this->assertSame(AccountingPeriod::STATUS_CLOSED, $this->fx['january']->refresh()->status);

        $this->assertTrue($this->checklist($this->fx['february'])['can_proceed']);
    }

    public function test_only_latest_closed_period_can_be_reopened(): void
    {
        $open = $this->checklist($this->fx['january'], 'reopen');
        $this->assertFalse($open['can_proceed']);
        $this->assertCheck($open, 'period_state', false, 'blocking');

        $this->fx['january']->applyStatus(AccountingPeriod::STATUS_CLOSED);
        $this->fx['january']->save();
        $this->fx['february']->applyStatus(AccountingPeriod::STATUS_CLOSED);
        $this->fx['february']->save();
        $this->assertFalse($this->fx['february']->refresh()->is_open);

        $january = $this->checklist($this->fx['january'], 'reopen');
        $this->assertFalse($january['can_proceed']);
        $this->assertCheck($january, 'latest_closed_period', false, 'blocking', 1);

        $this->assertTrue($this->checklist($this->fx['february'], 'reopen')['can_proceed']);

        $closedAgain = $this->checklist($this->fx['february'], 'close');
        $this->assertFalse($closedAgain['can_proceed']);
        $this->assertCheck($closedAgain, 'period_state', false, 'blocking');
    }

    public function test_checklist_is_company_scoped_permissioned_and_read_only(): void
    {
        $other = Company::create(['legal_name' => 'منشأة أخرى', 'setup_status' => 'completed']);
        $otherYear = AccountingFiscalYear::create([
            'company_id' => $other->id, 'name' => '2026', 'starts_on' => '2026-01-01', 'ends_on' => '2026-12-31',
        ]);
        $otherPeriod = AccountingPeriod::create([
            'company_id' => $other->id, 'fiscal_year_id' => $otherYear->id, 'name' => 'يناير',
            'starts_on' => '2026-01-01', 'ends_on' => '2026-01-31',
        ]);
        $this->getJson("/api/accounting/periods/{$otherPeriod->id}/close-checklist")->assertNotFound();
        $this->getJson("/api/accounting/periods/{$this->fx['january']->id}/close-checklist?action=other")
            ->assertUnprocessable();

        $auditCount = DB::table('audit_logs')->count();
        $this->getJson("/api/accounting/periods/{$this->fx['january']->id}/close-checklist")
            ->assertOk()
            ->assertJsonPath('period.status', 'open');
        $this->assertSame($auditCount, DB::table('audit_logs')->count());
        $this->assertDatabaseCount('accounting_period_close_requests', 0);

        Auth::forgetGuards();
        $reviewer = User::factory()->create(['role' => 'reviewer', 'status' => 'active']);
        $this->actingAs($reviewer, 'sanctum');
        $this->getJson("/api/accounting/periods/{$this->fx['january']->id}/close-checklist")->assertOk();

        Auth::forgetGuards();
        $hr = User::factory()->create(['role' => 'hr', 'status' => 'active']);
        $this->actingAs($hr, 'sanctum');
        $this->getJson("/api/accounting/periods/{$this->fx['january']->id}/close-checklist")->assertForbidden();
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
            'starts_on' => '2026-01-01', 'ends_on' => '2026-01-31', 'is_open' => true,
        ]);
        $february = AccountingPeriod::create([
            'company_id' => $company->id, 'fiscal_year_id' => $year->id, 'name' => 'فبراير',
            'starts_on' => '2026-02-01', 'ends_on' => '2026-02-28', 'is_open' => true,
        ]);

        return compact('company', 'cash', 'payable', 'year', 'january', 'february');
    }

    private function entry(AccountingPeriod $period, string $status, bool $withLines = false): string
    {
        $entry = AccountingJournalEntry::query()->forceCreate([
            'company_id' => $period->company_id,
            'period_id' => $period->id,
            'entry_date' => $period->starts_on->toDateString(),
            'description' => 'قيد اختبار',
            'status' => $status,
            'created_by' => $this->owner->id,
        ]);
        if ($withLines) {
            foreach ([[1, $this->fx['cash']->id, 'debit'], [2, $this->fx['payable']->id, 'credit']] as [$number, $account, $side]) {
                DB::table('accounting_journal_entry_lines')->insert([
                    'company_id' => $period->company_id,
                    'journal_entry_id' => $entry->id,
                    'line_number' => $number,
                    'account_id' => $account,
                    'side' => $side,
                    'amount_minor' => 10000,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }

        return $entry->id;
    }

    private function ledgerLine(string $entryId, int $lineNumber, string $side, int $amount): void
    {
        $line = DB::table('accounting_journal_entry_lines')
            ->where('journal_entry_id', $entryId)
            ->where('line_number', $lineNumber)
            ->first();
        DB::table('accounting_ledger_lines')->insert([
            'company_id' => $line->company_id,
            'journal_entry_id' => $entryId,
            'journal_entry_line_id' => $line->id,
            'period_id' => $this->fx['january']->id,
            'entry_number' => 1,
            'entry_date' => '2026-01-01',
            'account_id' => $line->account_id,
            'side' => $side,
            'amount_minor' => $amount,
        ]);
    }

    private function checklist(AccountingPeriod $period, string $action = 'close'): array
    {
        return $this->getJson("/api/accounting/periods/{$period->id}/close-checklist?action={$action}")
            ->assertOk()
            ->assertJsonPath('checklist.action', $action)
            ->json('checklist');
    }

    private function keyed(array $checklist): array
    {
        return collect($checklist['checks'])->keyBy('key')->all();
    }

    private function assertCheck(array $checklist, string $key, bool $passed, string $severity, ?int $count = null): void
    {
        $check = $this->keyed($checklist)[$key] ?? null;
        $this->assertNotNull($check, "Missing check {$key}");
        $this->assertSame($passed, $check['passed'], "Check {$key} passed state");
        $this->assertSame($severity, $check['severity'], "Check {$key} severity");
        if ($count !== null) {
            $this->assertSame($count, $check['count'], "Check {$key} count");
        }
    }
}
