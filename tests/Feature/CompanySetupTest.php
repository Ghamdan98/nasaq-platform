<?php

namespace Tests\Feature;

use App\Models\CompanyMembership;
use App\Models\Employee;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\TestCase;

class CompanySetupTest extends TestCase
{
    use RefreshDatabase;

    private function token(User $user): string
    {
        return $user->createToken('company-setup-test')->plainTextToken;
    }

    public function test_only_admin_can_create_one_company_and_bootstrap_assigns_scoped_owner_membership(): void
    {
        $hr = User::factory()->create(['role' => 'hr', 'status' => 'active']);
        $this->withToken($this->token($hr))
            ->postJson('/api/companies/bootstrap', ['legal_name' => 'شركة اختبار'])
            ->assertForbidden();

        Auth::forgetGuards();
        $admin = User::factory()->create(['role' => 'admin', 'status' => 'active']);
        $token = $this->token($admin);
        $this->withToken($token)
            ->postJson('/api/companies/bootstrap', ['company_id' => 'client-selected'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('company_id');

        $this->withToken($token)
            ->postJson('/api/companies/bootstrap', ['legal_name' => 'شركة اختبار'])
            ->assertCreated()
            ->assertJsonPath('setup.profile.legal_name', 'شركة اختبار')
            ->assertJsonPath('context.role', 'owner');

        $companyId = PersonalAccessToken::findToken($token)->company_id;
        $this->assertNotNull($companyId);
        $this->assertDatabaseCount('companies', 1);
        $this->assertDatabaseHas('company_memberships', [
            'company_id' => $companyId,
            'user_id' => $admin->id,
            'role' => 'owner',
            'status' => 'active',
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'company_id' => $companyId,
            'action' => 'company_bootstrapped',
        ]);
        $this->withToken($token)
            ->getJson('/api/company/audit')
            ->assertOk()
            ->assertJsonFragment(['action' => 'company_bootstrapped']);

        $this->withToken($token)
            ->postJson('/api/companies/bootstrap', ['legal_name' => 'شركة ثانية'])
            ->assertStatus(409);
        $this->assertDatabaseCount('companies', 1);
        $this->withToken($token)
            ->getJson('/api/company/bootstrap-status')
            ->assertOk()
            ->assertJsonPath('company_exists', true)
            ->assertJsonPath('can_bootstrap', false);

        $login = $this->postJson('/api/auth/login', ['email' => $admin->email, 'password' => 'password'])->assertOk();
        $this->assertSame($companyId, PersonalAccessToken::findToken($login->json('token'))->company_id);
    }

    public function test_draft_persists_revision_review_and_completion_are_separate_and_completed_setup_is_immutable(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'status' => 'active']);
        $token = $this->token($admin);
        $this->withToken($token)->postJson('/api/companies/bootstrap')->assertCreated();

        $this->withToken($token)
            ->postJson('/api/company/setup/review', ['revision' => 0])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('legal_name');

        $this->withToken($token)
            ->postJson('/api/company/setup/complete', ['revision' => 0, 'confirmation' => true])
            ->assertStatus(409);

        $this->withToken($token)
            ->putJson('/api/company/setup/draft', [
                'revision' => 0,
                'legal_name' => 'شركة أولى',
                'trade_name' => 'الاسم التجاري',
                'contact_email' => 'office@example.test',
            ])
            ->assertOk()
            ->assertJsonPath('setup.revision', 1)
            ->assertJsonPath('setup.status', 'draft');

        $this->withToken($token)
            ->getJson('/api/company/setup')
            ->assertOk()
            ->assertJsonPath('setup.profile.legal_name', 'شركة أولى')
            ->assertJsonPath('setup.profile.trade_name', 'الاسم التجاري');

        $this->withToken($token)
            ->postJson('/api/company/setup/review', ['revision' => 0])
            ->assertStatus(409);
        $this->withToken($token)
            ->postJson('/api/company/setup/review', ['revision' => 1])
            ->assertOk()
            ->assertJsonPath('setup.status', 'reviewed')
            ->assertJsonPath('setup.reviewed_revision', 1);

        $this->withToken($token)
            ->putJson('/api/company/setup/draft', ['revision' => 1, 'trade_name' => 'تعديل'])
            ->assertOk()
            ->assertJsonPath('setup.revision', 2)
            ->assertJsonPath('setup.status', 'draft')
            ->assertJsonPath('setup.reviewed_revision', null);

        $this->withToken($token)
            ->postJson('/api/company/setup/complete', ['revision' => 2, 'confirmation' => true])
            ->assertStatus(409);
        $this->withToken($token)
            ->postJson('/api/company/setup/review', ['revision' => 2])
            ->assertOk();
        $this->withToken($token)
            ->postJson('/api/company/setup/complete', ['revision' => 2, 'confirmation' => true])
            ->assertOk()
            ->assertJsonPath('setup.status', 'completed');
        $this->withToken($token)
            ->putJson('/api/company/setup/draft', ['revision' => 2, 'trade_name' => 'تعديل لاحق'])
            ->assertStatus(409);
    }

    public function test_context_is_required_and_client_company_identifiers_do_not_grant_access(): void
    {
        $owner = User::factory()->create(['role' => 'admin', 'status' => 'active']);
        $ownerToken = $this->token($owner);
        $this->withToken($ownerToken)->postJson('/api/companies/bootstrap')->assertCreated();
        $companyId = PersonalAccessToken::findToken($ownerToken)->company_id;

        Auth::forgetGuards();
        $this->withHeader('Authorization', '')->getJson('/api/company/setup')->assertUnauthorized();
        Auth::forgetGuards();
        $this->withToken($ownerToken)
            ->getJson('/api/company/setup?company_id='.$companyId)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('company_id');
        $this->withToken($ownerToken)
            ->getJson('/api/company/setup')
            ->assertOk();
        $this->withToken($ownerToken)
            ->postJson('/api/company/context', ['company_id' => $companyId])
            ->assertOk();

        $outsider = User::factory()->create(['role' => 'admin', 'status' => 'active']);
        $outsiderToken = $this->token($outsider);
        Auth::forgetGuards();
        $this->withToken($outsiderToken)
            ->postJson('/api/company/context', ['company_id' => $companyId])
            ->assertForbidden();
        $this->withToken($outsiderToken)
            ->getJson('/api/company/setup')
            ->assertForbidden();
        $this->withToken($outsiderToken)
            ->getJson('/api/audit-logs')
            ->assertOk()
            ->assertJsonMissing(['action' => 'company_bootstrapped']);
        Auth::forgetGuards();
        $this->withToken($ownerToken)
            ->withHeader('X-Company-ID', $companyId)
            ->getJson('/api/company/setup')
            ->assertUnprocessable();
    }

    public function test_membership_roles_are_company_scoped_and_inactive_members_lose_token_context(): void
    {
        $owner = User::factory()->create(['role' => 'admin', 'status' => 'active']);
        $ownerToken = $this->token($owner);
        $this->withToken($ownerToken)->postJson('/api/companies/bootstrap', ['legal_name' => 'شركة اختبار'])->assertCreated();
        $companyId = PersonalAccessToken::findToken($ownerToken)->company_id;

        $developer = User::factory()->create(['role' => 'developer', 'status' => 'active']);
        $this->withToken($ownerToken)
            ->postJson('/api/company/members', ['user_id' => $developer->id, 'role' => 'owner'])
            ->assertUnprocessable();
        CompanyMembership::create([
            'company_id' => $companyId,
            'user_id' => $developer->id,
            'role' => 'member',
            'status' => 'active',
            'created_by' => $owner->id,
        ]);
        $developerToken = $this->token($developer);
        Auth::forgetGuards();
        $this->withToken($developerToken)->getJson('/api/company/memberships')->assertForbidden();
        $this->withToken($developerToken)
            ->postJson('/api/company/context', ['company_id' => $companyId])
            ->assertForbidden();
        Auth::forgetGuards();

        $manager = User::factory()->create(['role' => 'hr', 'status' => 'active']);
        $managerResponse = $this->withToken($ownerToken)
            ->postJson('/api/company/members', ['user_id' => $manager->id, 'role' => 'setup_manager'])
            ->assertCreated()
            ->assertJsonPath('member.permissions.0', 'view_company_setup');
        $managerMembershipId = $managerResponse->json('member.id');
        $managerToken = $this->token($manager);
        Auth::forgetGuards();
        $this->withToken($managerToken)
            ->postJson('/api/company/context', ['company_id' => $companyId])
            ->assertOk()
            ->assertJsonPath('context.role', 'setup_manager');
        $this->withToken($managerToken)
            ->putJson('/api/company/setup/draft', ['revision' => 0, 'legal_name' => 'شركة اختبار'])
            ->assertOk();
        $this->withToken($managerToken)
            ->postJson('/api/company/setup/review', ['revision' => 1])
            ->assertForbidden();
        $this->withToken($managerToken)->getJson('/api/company/members')->assertForbidden();

        $reviewer = User::factory()->create(['role' => 'reviewer', 'status' => 'active']);
        Auth::forgetGuards();
        $reviewerResponse = $this->withToken($ownerToken)
            ->postJson('/api/company/members', [
                'user_id' => $reviewer->id,
                'role' => 'reviewer',
                'additional_permissions' => ['approve_legal_review_transaction'],
            ])
            ->assertCreated()
            ->assertJsonPath('member.additional_permissions.0', 'approve_legal_review_transaction')
            ->assertJsonFragment(['approve_legal_review_transaction']);
        $reviewerToken = $this->token($reviewer);
        Auth::forgetGuards();
        $this->withToken($reviewerToken)->postJson('/api/company/context', ['company_id' => $companyId])->assertOk();
        $this->withToken($reviewerToken)
            ->putJson('/api/company/setup/draft', ['revision' => 1, 'trade_name' => 'ممنوع'])
            ->assertForbidden();
        $this->withToken($reviewerToken)
            ->postJson('/api/company/setup/review', ['revision' => 1])
            ->assertOk();
        $this->withToken($reviewerToken)
            ->postJson('/api/company/setup/complete', ['revision' => 1, 'confirmation' => true])
            ->assertOk();

        Auth::forgetGuards();
        $this->withToken($ownerToken)
            ->putJson('/api/company/members/'.$managerMembershipId, ['status' => 'inactive'])
            ->assertOk();
        $this->assertDatabaseHas('personal_access_tokens', [
            'id' => $manager->tokens()->firstOrFail()->id,
            'company_id' => null,
        ]);
        Auth::forgetGuards();
        $this->withToken($managerToken)->getJson('/api/company/setup')->assertForbidden();

        $ownerMembership = CompanyMembership::query()->where('company_id', $companyId)->where('user_id', $owner->id)->firstOrFail();
        Auth::forgetGuards();
        $this->withToken($ownerToken)
            ->putJson('/api/company/members/'.$ownerMembership->id, ['role' => 'member'])
            ->assertUnprocessable();
        $this->assertSame('owner', $ownerMembership->fresh()->role);
        $this->assertNotNull($reviewerResponse->json('member.id'));
    }

    public function test_legacy_company_labels_are_left_unmapped_by_company_setup(): void
    {
        $employee = Employee::create([
            'employee_number' => 'legacy-001',
            'full_name' => 'موظف قديم',
            'company' => 'اسم شركة قديم',
            'hire_date' => '2020-01-01',
            'status' => 'active',
            'national_id_or_iqama' => '1234567890',
            'basic_salary' => '3000.00',
            'housing_allowance' => '1000.00',
            'work_nature_allowance' => '0.00',
            'transportation_allowance' => '500.00',
            'subsistence_allowance' => '0.00',
        ]);

        $admin = User::factory()->create(['role' => 'admin', 'status' => 'active']);
        $this->withToken($this->token($admin))
            ->postJson('/api/companies/bootstrap', ['legal_name' => 'شركة جديدة'])
            ->assertCreated();

        $this->assertTrue(Schema::hasColumn('employees', 'company_id'));
        $this->assertDatabaseHas('employees', [
            'id' => $employee->id,
            'company' => 'اسم شركة قديم',
            'company_id' => null,
        ]);
        $this->assertDatabaseCount('companies', 1);
    }
}
