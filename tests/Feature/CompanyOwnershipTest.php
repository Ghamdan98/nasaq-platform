<?php

namespace Tests\Feature;

use App\Models\Company;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class CompanyOwnershipTest extends TestCase
{
    use RefreshDatabase;

    public function test_hr_roots_have_ownership_columns_and_legacy_employees_can_remain_unassigned(): void
    {
        foreach ([
            'employees',
            'contracts',
            'salary_components',
            'settlements',
            'hr_transactions',
            'employee_advances',
            'employee_imports',
        ] as $table) {
            $this->assertTrue(Schema::hasColumn($table, 'company_id'), $table);
        }

        $employeeId = DB::table('employees')->insertGetId([
            'employee_number' => 'LEGACY-001',
            'full_name' => 'موظف قديم',
            'company' => 'اسم منشأة قديم',
            'hire_date' => '2025-01-01',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->assertDatabaseHas('employees', [
            'id' => $employeeId,
            'company_id' => null,
            'company' => 'اسم منشأة قديم',
        ]);
    }

    public function test_contract_cannot_be_linked_to_employee_from_another_company(): void
    {
        $employeeCompany = Company::create(['legal_name' => 'المنشأة الأولى']);
        $contractCompany = Company::create(['legal_name' => 'المنشأة الثانية']);

        $employeeId = DB::table('employees')->insertGetId([
            'employee_number' => 'EMP-001',
            'full_name' => 'موظف اختبار',
            'company' => 'نص قديم',
            'company_id' => $employeeCompany->id,
            'hire_date' => '2025-01-01',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('contracts')->insert([
            'employee_id' => $employeeId,
            'company_id' => $employeeCompany->id,
            'contract_type' => 'test',
            'start_date' => '2025-01-01',
            'basic_salary' => 1000,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->expectException(QueryException::class);
        DB::table('contracts')->insert([
            'employee_id' => $employeeId,
            'company_id' => $contractCompany->id,
            'contract_type' => 'test',
            'start_date' => '2025-01-01',
            'basic_salary' => 1000,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
