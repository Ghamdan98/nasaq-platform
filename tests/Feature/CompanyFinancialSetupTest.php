<?php

namespace Tests\Feature;

use App\Models\AccountingAccount;
use App\Models\AccountingPeriod;
use App\Models\AuditLog;
use App\Models\Company;
use App\Models\CompanyFinancialSetupVersion;
use App\Models\CompanyMembership;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class CompanyFinancialSetupTest extends TestCase
{
    use RefreshDatabase;

    private function companyWithMember(string $role = 'owner'): array
    {
        $company = Company::create([
            'legal_name' => 'شركة اختبار مالية',
            'setup_status' => 'completed',
        ]);
        $user = User::factory()->create(['role' => 'admin', 'status' => 'active']);
        CompanyMembership::create([
            'company_id' => $company->id,
            'user_id' => $user->id,
            'role' => $role,
            'status' => 'active',
        ]);
        $token = $user->createToken('financial-setup-test');
        $token->accessToken->forceFill(['company_id' => $company->id])->save();

        return [$company, $user, $token->plainTextToken];
    }

    public function test_financial_setup_is_company_scoped_and_returns_recommendations_without_creating_data(): void
    {
        [$company, , $token] = $this->companyWithMember();

        $this->withToken($token)
            ->getJson('/api/company/financial-setup')
            ->assertOk()
            ->assertJsonPath('setup', null)
            ->assertJsonPath('recommendations.base_currency.value', 'SAR')
            ->assertJsonPath('recommendations.accounting_basis.value', 'accrual')
            ->assertJsonPath('capabilities.can_start_posting', false)
            ->assertJsonPath('capabilities.ledger', 'not_ready');

        $this->assertDatabaseCount('company_financial_setup_versions', 0);

        $this->withToken($token)
            ->putJson('/api/company/financial-setup/draft?company_id='.$company->id, [
                'base_currency' => 'SAR',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('company_id');

        $outsider = User::factory()->create(['role' => 'admin', 'status' => 'active']);
        $outsiderToken = $outsider->createToken('outsider')->plainTextToken;
        Auth::forgetGuards();
        $this->withToken($outsiderToken)
            ->getJson('/api/company/financial-setup')
            ->assertForbidden();

        $member = User::factory()->create(['role' => 'hr', 'status' => 'active']);
        CompanyMembership::create([
            'company_id' => $company->id,
            'user_id' => $member->id,
            'role' => 'member',
            'status' => 'active',
        ]);
        $memberToken = $member->createToken('financial-view-denied');
        $memberToken->accessToken->forceFill(['company_id' => $company->id])->save();
        Auth::forgetGuards();
        $this->withToken($memberToken->plainTextToken)
            ->getJson('/api/company/financial-setup')
            ->assertForbidden();
    }

    public function test_financial_setup_reports_pending_storage_migration_without_exposing_database_details(): void
    {
        [, , $token] = $this->companyWithMember();
        Schema::shouldReceive('hasTable')
            ->once()
            ->with('company_financial_setup_versions')
            ->andReturn(false);

        $this->withToken($token)
            ->getJson('/api/company/financial-setup')
            ->assertStatus(503)
            ->assertJsonPath('message', 'قاعدة البيانات غير مهيأة للتهيئة المالية. يلزم تطبيق ترحيلات قاعدة البيانات المعتمدة.')
            ->assertDontSee('SQLSTATE')
            ->assertDontSee('database.sqlite');
    }

    public function test_draft_uses_product_recommendations_versions_values_and_redacts_tax_number_from_audit(): void
    {
        [$company, $user, $token] = $this->companyWithMember();
        $taxNumber = '310000000000003';

        $response = $this->withToken($token)
            ->putJson('/api/company/financial-setup/draft', [
                'base_currency' => 'SAR',
                'fiscal_year_start' => '2026-01-01',
                'fiscal_year_end' => '2026-12-31',
                'tax_registration_claim' => 'registered_claimed',
                'tax_registration_number' => $taxNumber,
                'tax_effective_from' => '2026-01-01',
            ])
            ->assertOk()
            ->assertJsonPath('setup.version', 1)
            ->assertJsonPath('setup.revision', 1)
            ->assertJsonPath('setup.status', 'draft')
            ->assertJsonPath('setup.tax_registration_number_present', true)
            ->assertJsonMissing(['tax_registration_number' => $taxNumber]);

        $this->assertSame('SAR', $response->json('setup.base_currency'));
        $this->assertDatabaseHas('company_financial_setup_versions', [
            'company_id' => $company->id,
            'version' => 1,
            'revision' => 1,
            'status' => 'draft',
        ]);

        $setup = CompanyFinancialSetupVersion::query()->where('company_id', $company->id)->firstOrFail();
        $this->assertNotSame($taxNumber, $setup->getRawOriginal('tax_registration_number'));
        $this->assertSame($taxNumber, $setup->tax_registration_number);

        $audit = AuditLog::query()
            ->where('company_id', $company->id)
            ->where('action', 'company_financial_setup_draft_saved')
            ->firstOrFail();
        $this->assertStringNotContainsString($taxNumber, json_encode($audit->new_values_json));
        $this->assertSame($user->id, $audit->user_id);
    }

    public function test_review_and_approval_are_separate_and_approved_setup_creates_a_new_version(): void
    {
        [$company, $owner, $ownerToken] = $this->companyWithMember();
        AccountingAccount::create([
            'company_id' => $company->id,
            'code' => '1000',
            'name_ar' => 'الصندوق',
            'category' => 'asset',
            'is_group' => false,
            'is_active' => true,
        ]);
        $reviewer = User::factory()->create(['role' => 'reviewer', 'status' => 'active']);
        CompanyMembership::create([
            'company_id' => $company->id,
            'user_id' => $reviewer->id,
            'role' => 'reviewer',
            'status' => 'active',
        ]);
        $reviewerToken = $reviewer->createToken('financial-review-test');
        $reviewerToken->accessToken->forceFill(['company_id' => $company->id])->save();

        $this->withToken($ownerToken)
            ->putJson('/api/company/financial-setup/draft', [
                'accounting_basis' => 'accrual',
                'opening_balance_approach' => 'trial_balance',
                'period_frequency' => 'monthly',
            ])
            ->assertOk()
            ->assertJsonPath('setup.version', 1);

        Auth::forgetGuards();
        $this->withToken($reviewerToken->plainTextToken)
            ->postJson('/api/company/financial-setup/review', ['version' => 1, 'revision' => 1])
            ->assertOk()
            ->assertJsonPath('setup.status', 'reviewed')
            ->assertJsonPath('setup.readiness.can_start_posting', false);

        Auth::forgetGuards();
        $this->withToken($ownerToken)
            ->postJson('/api/company/financial-setup/approve', [
                'version' => 1,
                'revision' => 1,
                'confirmation' => true,
            ])
            ->assertOk()
            ->assertJsonPath('setup.status', 'approved')
            ->assertJsonPath('setup.readiness.can_start_posting', true);

        $this->assertDatabaseCount('accounting_fiscal_years', 1);
        $this->assertDatabaseCount('accounting_periods', 12);

        $this->withToken($ownerToken)
            ->putJson('/api/company/financial-setup/draft', [
                'version' => 1,
                'revision' => 1,
                'period_frequency' => 'quarterly',
            ])
            ->assertOk()
            ->assertJsonPath('setup.version', 2)
            ->assertJsonPath('setup.revision', 1)
            ->assertJsonPath('setup.status', 'draft');

        $this->assertDatabaseHas('company_financial_setup_versions', [
            'company_id' => $company->id,
            'version' => 1,
            'status' => 'approved',
        ]);
        $this->assertDatabaseHas('company_financial_setup_versions', [
            'company_id' => $company->id,
            'version' => 2,
            'status' => 'draft',
            'period_frequency' => 'quarterly',
        ]);
    }

    public function test_posting_readiness_is_consistent_and_requires_open_period_and_postable_account(): void
    {
        [$company, , $ownerToken] = $this->companyWithMember();
        $groupAccount = AccountingAccount::create([
            'company_id' => $company->id,
            'code' => '1',
            'name_ar' => 'الأصول',
            'category' => 'asset',
            'is_group' => true,
            'is_active' => true,
        ]);
        $reviewer = User::factory()->create(['role' => 'reviewer', 'status' => 'active']);
        CompanyMembership::create([
            'company_id' => $company->id,
            'user_id' => $reviewer->id,
            'role' => 'reviewer',
            'status' => 'active',
        ]);
        $reviewerToken = $reviewer->createToken('readiness-review-test');
        $reviewerToken->accessToken->forceFill(['company_id' => $company->id])->save();

        $this->withToken($ownerToken)
            ->putJson('/api/company/financial-setup/draft', [
                'accounting_basis' => 'accrual',
                'opening_balance_approach' => 'trial_balance',
                'period_frequency' => 'monthly',
            ])
            ->assertOk();
        Auth::forgetGuards();
        $this->withToken($reviewerToken->plainTextToken)
            ->postJson('/api/company/financial-setup/review', ['version' => 1, 'revision' => 1])
            ->assertOk();
        Auth::forgetGuards();
        $this->withToken($ownerToken)
            ->postJson('/api/company/financial-setup/approve', [
                'version' => 1,
                'revision' => 1,
                'confirmation' => true,
            ])
            ->assertOk()
            ->assertJsonPath('setup.status', 'approved');

        // Only a group account exists: nothing can be posted to.
        $this->assertReadiness($ownerToken, false, 'chart_of_accounts_not_available');

        AccountingAccount::create([
            'company_id' => $company->id,
            'code' => '1100',
            'name_ar' => 'الصندوق',
            'category' => 'asset',
            'parent_account_id' => $groupAccount->id,
            'is_group' => false,
            'is_active' => true,
        ]);
        $this->assertReadiness($ownerToken, true);

        AccountingPeriod::query()->where('company_id', $company->id)->update(['is_open' => false]);
        $this->assertReadiness($ownerToken, false, 'no_open_period');
    }

    private function assertReadiness(string $token, bool $canPost, ?string $reason = null): void
    {
        Auth::forgetGuards();
        $response = $this->withToken($token)
            ->getJson('/api/company/financial-setup')
            ->assertOk()
            ->assertJsonPath('capabilities.can_start_posting', $canPost)
            ->assertJsonPath('setup.readiness.can_start_posting', $canPost)
            ->assertJsonPath('capabilities.ledger', $canPost ? 'available' : 'not_ready');

        $reasons = $response->json('setup.readiness.blocking_reasons');
        // Policy items are warnings only (owner decision 23 Dec 2026).
        $this->assertContains('reporting_framework_unknown', $response->json('setup.readiness.warnings'));
        $this->assertNotContains('reporting_framework_unknown', $reasons);
        if ($reason !== null) {
            $this->assertContains($reason, $reasons);
        } else {
            $this->assertNotContains('chart_of_accounts_not_available', $reasons);
            $this->assertNotContains('no_open_period', $reasons);
            $this->assertNotContains('fiscal_periods_not_ready', $reasons);
        }
    }

    public function test_unknown_accounting_basis_can_be_saved_but_not_reviewed_and_posted_settings_are_frozen(): void
    {
        [$company, , $token] = $this->companyWithMember();

        $this->withToken($token)
            ->putJson('/api/company/financial-setup/draft', ['accounting_basis' => 'unknown'])
            ->assertOk()
            ->assertJsonPath('setup.decision_states.accounting_basis', 'unknown');

        $this->withToken($token)
            ->postJson('/api/company/financial-setup/review', ['version' => 1, 'revision' => 1])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('accounting_basis');

        $setup = CompanyFinancialSetupVersion::query()->where('company_id', $company->id)->firstOrFail();
        $setup->forceFill(['posting_started_at' => now()])->save();

        $this->withToken($token)
            ->putJson('/api/company/financial-setup/draft', [
                'version' => 1,
                'revision' => 1,
                'base_currency' => 'USD',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('base_currency');

        $this->assertSame('SAR', $setup->fresh()->base_currency);
    }
}
