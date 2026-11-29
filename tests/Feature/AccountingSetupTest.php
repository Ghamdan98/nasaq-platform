<?php

namespace Tests\Feature;

use App\Models\AccountingAccount;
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
    }
}
