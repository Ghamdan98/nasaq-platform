<?php

namespace Tests\Feature;

use App\Models\AccountingAccount;
use App\Models\AccountingFiscalYear;
use App\Models\AccountingJournalEntry;
use App\Models\AccountingJournalEntryLine;
use App\Models\AccountingLedgerLine;
use App\Models\AccountingPeriod;
use App\Models\Company;
use App\Models\CompanyMembership;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Tests\Support\UsesCompanyContext;
use Tests\TestCase;

class AccountingSetupTest extends TestCase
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

    public function test_account_setup_is_empty_by_default_and_accounts_are_scoped_and_hierarchical(): void
    {
        $this->getJson('/api/accounting/setup')
            ->assertOk()
            ->assertJsonPath('posting_available', false)
            ->assertJsonCount(0, 'accounts')
            ->assertJsonCount(0, 'fiscal_years');

        $companyId = $this->testCompany()->id;
        $group = $this->postJson('/api/accounting/accounts', [
            'code' => '1000',
            'name_ar' => 'الأصول',
            'category' => 'asset',
            'is_group' => true,
        ])->assertCreated()->json('account');

        $this->postJson('/api/accounting/accounts', [
            'code' => '1010',
            'name_ar' => 'النقدية',
            'category' => 'asset',
            'parent_account_id' => $group['id'],
            'is_group' => false,
        ])->assertCreated();

        $this->assertDatabaseHas('accounting_accounts', [
            'company_id' => $companyId,
            'code' => '1010',
            'parent_account_id' => $group['id'],
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'company_id' => $companyId,
            'action' => 'accounting_account_created',
            'entity_id' => $group['id'],
        ]);

        $this->putJson('/api/accounting/accounts/'.$group['id'], ['is_group' => false])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('is_group');
    }

    public function test_account_hierarchy_rejects_inactive_or_postable_parents_duplicate_codes_and_cycles(): void
    {
        $root = $this->postJson('/api/accounting/accounts', [
            'code' => 'TREE-1',
            'name_ar' => 'الأصول',
            'category' => 'asset',
            'is_group' => true,
        ])->assertCreated()->json('account');

        $branch = $this->postJson('/api/accounting/accounts', [
            'code' => 'TREE-11',
            'name_ar' => 'الأصول المتداولة',
            'category' => 'asset',
            'parent_account_id' => $root['id'],
            'is_group' => true,
        ])->assertCreated()->json('account');

        $leaf = $this->postJson('/api/accounting/accounts', [
            'code' => 'TREE-111',
            'name_ar' => 'النقدية',
            'category' => 'asset',
            'parent_account_id' => $branch['id'],
            'is_group' => false,
        ])->assertCreated()->json('account');

        $inactiveParent = $this->postJson('/api/accounting/accounts', [
            'code' => 'TREE-12',
            'name_ar' => 'أصول أخرى',
            'category' => 'asset',
            'is_group' => true,
        ])->assertCreated()->json('account');
        $this->putJson('/api/accounting/accounts/'.$inactiveParent['id'], ['is_active' => false])->assertOk();

        $this->postJson('/api/accounting/accounts', [
            'code' => 'TREE-1111',
            'name_ar' => 'صندوق فرعي',
            'category' => 'asset',
            'parent_account_id' => $leaf['id'],
            'is_group' => false,
        ])->assertUnprocessable()->assertJsonValidationErrors('parent_account_id');

        $this->postJson('/api/accounting/accounts', [
            'code' => 'TREE-121',
            'name_ar' => 'حساب فرعي',
            'category' => 'asset',
            'parent_account_id' => $inactiveParent['id'],
            'is_group' => false,
        ])->assertUnprocessable()->assertJsonValidationErrors('parent_account_id');

        $this->postJson('/api/accounting/accounts', [
            'code' => 'TREE-1',
            'name_ar' => 'رمز مكرر',
            'category' => 'asset',
            'is_group' => false,
        ])->assertUnprocessable()->assertJsonValidationErrors('code');

        $this->putJson('/api/accounting/accounts/'.$root['id'], [
            'parent_account_id' => $branch['id'],
        ])->assertUnprocessable()->assertJsonValidationErrors('parent_account_id');
    }

    public function test_posted_account_activity_prevents_hierarchy_changes_and_parenting(): void
    {
        $company = $this->testCompany();
        $root = AccountingAccount::create([
            'company_id' => $company->id,
            'code' => 'SAFE-1',
            'name_ar' => 'الأصول',
            'category' => 'asset',
            'is_group' => true,
            'is_active' => true,
        ]);
        $leaf = AccountingAccount::create([
            'company_id' => $company->id,
            'code' => 'SAFE-11',
            'name_ar' => 'النقدية',
            'category' => 'asset',
            'parent_account_id' => $root->id,
            'is_group' => false,
            'is_active' => true,
        ]);
        $otherGroup = AccountingAccount::create([
            'company_id' => $company->id,
            'code' => 'SAFE-2',
            'name_ar' => 'أصول أخرى',
            'category' => 'asset',
            'is_group' => true,
            'is_active' => true,
        ]);

        $this->recordPostedMovement($leaf);

        $this->putJson('/api/accounting/accounts/'.$leaf->id, ['is_group' => true])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('is_group');
        $this->putJson('/api/accounting/accounts/'.$leaf->id, ['parent_account_id' => $otherGroup->id])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('parent_account_id');

        $this->assertDatabaseHas('accounting_accounts', [
            'id' => $leaf->id,
            'parent_account_id' => $root->id,
            'is_group' => false,
        ]);

        $this->recordPostedMovement($otherGroup);
        $this->postJson('/api/accounting/accounts', [
            'code' => 'SAFE-21',
            'name_ar' => 'حساب فرعي',
            'category' => 'asset',
            'parent_account_id' => $otherGroup->id,
            'is_group' => false,
        ])->assertUnprocessable()->assertJsonValidationErrors('parent_account_id');
    }

    public function test_fiscal_years_and_periods_reject_overlaps_and_keep_periods_inside_year(): void
    {
        $year = $this->postJson('/api/accounting/fiscal-years', [
            'name' => 'السنة التجريبية',
            'starts_on' => '2026-04-01',
            'ends_on' => '2027-03-31',
        ])->assertCreated()->json('fiscal_year');

        $period = $this->postJson('/api/accounting/fiscal-years/'.$year['id'].'/periods', [
            'name' => 'الفترة الأولى',
            'starts_on' => '2026-04-01',
            'ends_on' => '2026-06-30',
        ])->assertCreated()->json('period');

        $this->postJson('/api/accounting/fiscal-years/'.$year['id'].'/periods', [
            'name' => 'فترة متداخلة',
            'starts_on' => '2026-06-30',
            'ends_on' => '2026-09-30',
        ])->assertUnprocessable()->assertJsonValidationErrors('starts_on');

        $this->postJson('/api/accounting/fiscal-years', [
            'name' => 'سنة متداخلة',
            'starts_on' => '2027-01-01',
            'ends_on' => '2027-12-31',
        ])->assertUnprocessable()->assertJsonValidationErrors('starts_on');

        $this->putJson('/api/accounting/periods/'.$period['id'], [
            'ends_on' => '2027-04-01',
        ])->assertUnprocessable()->assertJsonValidationErrors('starts_on');

        $this->assertDatabaseHas('accounting_periods', ['id' => $period['id']]);
    }

    public function test_commercial_chart_template_is_scoped_audited_and_cannot_be_applied_twice(): void
    {
        $companyId = $this->testCompany()->id;
        $otherCompany = Company::create([
            'legal_name' => 'منشأة أخرى',
            'setup_status' => 'completed',
        ]);
        AccountingAccount::create([
            'company_id' => $otherCompany->id,
            'code' => 'FOREIGN',
            'name_ar' => 'حساب المنشأة الأخرى',
            'category' => 'asset',
            'is_group' => false,
        ]);

        $response = $this->postJson('/api/accounting/accounts/apply-commercial-template')
            ->assertCreated()
            ->assertJsonPath('template', 'commercial-sme')
            ->assertJsonPath('version', 1);
        $count = $response->json('accounts_created');

        $this->assertGreaterThan(50, $count);
        $this->assertSame($count, AccountingAccount::query()->where('company_id', $companyId)->count());
        $this->assertDatabaseHas('accounting_accounts', [
            'company_id' => $otherCompany->id,
            'code' => 'FOREIGN',
        ]);
        $this->assertDatabaseHas('accounting_accounts', [
            'company_id' => $companyId,
            'code' => '1',
            'parent_account_id' => null,
            'is_group' => true,
        ]);
        $assets = AccountingAccount::query()->where('company_id', $companyId)->where('code', '1')->firstOrFail();
        $currentAssets = AccountingAccount::query()->where('company_id', $companyId)->where('code', '11')->firstOrFail();
        $this->assertSame($assets->getKey(), $currentAssets->parent_account_id);
        $accounts = AccountingAccount::query()->where('company_id', $companyId)->get()->keyBy('id');
        foreach ($accounts as $account) {
            if ($account->parent_account_id !== null) {
                $this->assertSame($account->category, $accounts[$account->parent_account_id]->category);
            }
        }
        $this->assertDatabaseHas('accounting_accounts', [
            'company_id' => $companyId,
            'code' => '110501',
            'is_active' => false,
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'company_id' => $companyId,
            'action' => 'accounting_chart_template_applied',
            'entity_id' => $assets->getKey(),
        ]);

        $this->postJson('/api/accounting/accounts/apply-commercial-template')
            ->assertStatus(409);
        $this->assertSame($count + 1, AccountingAccount::query()->count());
    }

    public function test_commercial_chart_template_does_not_merge_with_existing_accounts(): void
    {
        $companyId = $this->testCompany()->id;
        AccountingAccount::create([
            'company_id' => $companyId,
            'code' => 'CUSTOM',
            'name_ar' => 'حساب مخصص',
            'category' => 'asset',
            'is_group' => false,
        ]);

        $this->postJson('/api/accounting/accounts/apply-commercial-template')
            ->assertStatus(409);

        $this->assertDatabaseCount('accounting_accounts', 1);
        $this->assertDatabaseHas('accounting_accounts', [
            'company_id' => $companyId,
            'code' => 'CUSTOM',
        ]);
    }

    public function test_accounting_setup_requires_scoped_permission_and_rejects_client_company_ids(): void
    {
        $otherCompany = Company::create(['legal_name' => 'منشأة أخرى', 'setup_status' => 'completed']);
        $this->postJson('/api/accounting/accounts', [
            'company_id' => $otherCompany->id,
            'code' => '2000',
            'name_ar' => 'التزامات',
            'category' => 'liability',
            'is_group' => true,
        ])->assertUnprocessable()->assertJsonValidationErrors('company_id');

        $foreignAccount = AccountingAccount::create([
            'company_id' => $otherCompany->id,
            'code' => '2000',
            'name_ar' => 'حساب خارج السياق',
            'category' => 'liability',
            'is_group' => true,
        ]);
        $this->putJson('/api/accounting/accounts/'.$foreignAccount->id, ['name_ar' => 'محاولة تعديل'])
            ->assertNotFound();

        $member = User::factory()->create(['role' => 'hr', 'status' => 'active']);
        $companyId = $this->testCompany()->id;
        CompanyMembership::create([
            'company_id' => $companyId,
            'user_id' => $member->id,
            'role' => 'member',
            'status' => 'active',
        ]);
        $token = $member->createToken('accounting-setup-read-denied');
        $token->accessToken->forceFill(['company_id' => $companyId])->save();
        Auth::forgetGuards();

        $this->withToken($token->plainTextToken)
            ->getJson('/api/accounting/setup')
            ->assertForbidden();

        $this->withToken($token->plainTextToken)
            ->postJson('/api/accounting/accounts/apply-commercial-template')
            ->assertForbidden();
    }

    private function recordPostedMovement(AccountingAccount $account): void
    {
        $year = AccountingFiscalYear::create([
            'company_id' => $account->company_id,
            'name' => 'سنة اختبار '.$account->getKey(),
            'starts_on' => '2026-01-01',
            'ends_on' => '2026-12-31',
        ]);
        $period = AccountingPeriod::create([
            'company_id' => $account->company_id,
            'fiscal_year_id' => $year->id,
            'name' => 'فترة الاختبار',
            'starts_on' => '2026-01-01',
            'ends_on' => '2026-01-31',
        ]);
        $counterAccount = AccountingAccount::create([
            'company_id' => $account->company_id,
            'code' => 'COUNTER-'.$account->getKey(),
            'name_ar' => 'حساب مقابل للاختبار',
            'category' => $account->category,
            'is_group' => false,
            'is_active' => true,
        ]);
        $entry = AccountingJournalEntry::create([
            'company_id' => $account->company_id,
            'period_id' => $period->id,
            'entry_date' => '2026-01-15',
            'description' => 'قيد مرحلة للاختبار',
            'status' => AccountingJournalEntry::STATUS_POSTED,
            'entry_number' => 1,
            'posted_at' => now(),
            'posted_by' => $this->owner->id,
            'created_by' => $this->owner->id,
            'updated_by' => $this->owner->id,
        ]);

        foreach ([$account, $counterAccount] as $index => $lineAccount) {
            $line = AccountingJournalEntryLine::create([
                'company_id' => $account->company_id,
                'journal_entry_id' => $entry->id,
                'line_number' => $index + 1,
                'account_id' => $lineAccount->id,
                'side' => $index === 0 ? 'debit' : 'credit',
                'amount_minor' => 100,
            ]);
            AccountingLedgerLine::create([
                'company_id' => $account->company_id,
                'journal_entry_id' => $entry->id,
                'journal_entry_line_id' => $line->id,
                'period_id' => $period->id,
                'entry_number' => 1,
                'entry_date' => '2026-01-15',
                'account_id' => $lineAccount->id,
                'side' => $index === 0 ? 'debit' : 'credit',
                'amount_minor' => 100,
            ]);
        }
    }
}
