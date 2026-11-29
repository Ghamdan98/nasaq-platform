<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\SalaryComponent;
use App\Support\CompanyScope;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class SalaryComponentController extends Controller
{
    public function index(Request $request)
    {
        abort_unless(\App\Services\Employees\EmployeeData::canReadSensitive($request->user()), 403);

        return response()->json(CompanyScope::query(SalaryComponent::query(), $request)->with('employee')->latest()->get());
    }

    public function store(Request $request)
    {
        abort_unless(\App\Services\Employees\EmployeeData::canManage($request->user()), 403);
        $companyId = CompanyScope::id($request);
        $validated = $request->validate([
            'employee_id' => ['required', Rule::exists('employees', 'id')->where('company_id', $companyId)],
            'name' => ['required', 'string'],
            'type' => ['required', 'string'],
            'amount' => ['required', 'numeric', 'min:0'],
            'include_in_settlement' => ['required', 'boolean'],
            'include_in_end_of_service' => ['required', 'boolean'],
        ]);

        return response()->json(SalaryComponent::create(array_merge($validated, ['company_id' => $companyId])), 201);
    }
}
