<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\CompanyMembership;
use App\Models\Employee;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CompanyContextIsolationTest extends TestCase
{
    use RefreshDatabase;

    public function test_business_api_rejects_an_authenticated_user_without_company_context(): void
    {
        $user = User::factory()->create(['role' => 'admin']);
        $user->createToken('missing-company-context');

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/employees')
            ->assertForbidden();
    }

    public function test_global_admin_role_does_not_override_membership_permissions(): void
    {
        $company = $this->company('شركة العضو');
        $user = User::factory()->create(['role' => 'admin']);
        $this->authenticateInCompany($user, $company, 'member');

        $this->getJson('/api/employees')->assertForbidden();
    }

    public function test_company_membership_scopes_reads_and_server_assigns_company_on_create(): void
    {
        $firstCompany = $this->company('الشركة الأولى');
        $activeCompany = $this->company('الشركة الثانية');
        $firstEmployee = $this->employee($firstCompany, 'SHARED');
        $activeEmployee = $this->employee($activeCompany, 'SHARED');
        $user = User::factory()->create(['role' => 'employee']);
        $this->authenticateInCompany($user, $activeCompany, 'hr');

        $this->getJson('/api/employees')
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.id', $activeEmployee->id);
        $this->getJson('/api/employees/'.$firstEmployee->id)->assertNotFound();

        $this->postJson('/api/employees', [
            'company_id' => $firstCompany->id,
            'employee_number' => 'FORGED',
            'full_name' => 'محاولة تغيير سياق',
            'hire_date' => '2025-01-01',
            'status' => 'active',
        ])->assertUnprocessable()->assertJsonValidationErrors('company_id');

        $created = $this->postJson('/api/employees', [
            'employee_number' => 'ACTIVE-NEW',
            'full_name' => 'موظف الشركة النشطة',
            'hire_date' => '2025-01-01',
            'status' => 'active',
            'basic_salary' => '0',
            'housing_allowance' => '0',
            'transportation_allowance' => '0',
            'work_nature_allowance' => '0',
            'subsistence_allowance' => '0',
        ])->assertCreated();

        $this->assertDatabaseHas('employees', [
            'id' => $created->json('id'),
            'company_id' => $activeCompany->id,
        ]);
    }

    private function company(string $name): Company
    {
        return Company::create([
            'legal_name' => $name,
            'setup_status' => 'completed',
        ]);
    }

    private function employee(Company $company, string $number): Employee
    {
        return Employee::create([
            'company_id' => $company->id,
            'employee_number' => $number,
            'full_name' => 'موظف '.$number,
            'hire_date' => '2020-01-01',
            'status' => 'active',
        ]);
    }

    private function authenticateInCompany(User $user, Company $company, string $role): void
    {
        CompanyMembership::create([
            'company_id' => $company->id,
            'user_id' => $user->id,
            'role' => $role,
            'status' => 'active',
        ]);

        $token = $user->createToken('company-context-test');
        $token->accessToken->forceFill(['company_id' => $company->id])->save();
        $user->withAccessToken($token->accessToken);

        $this->actingAs($user, 'sanctum');
    }
}
