<?php

namespace Tests;

use App\Models\Company;
use App\Models\CompanyMembership;
use App\Models\User;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected ?Company $testCompany = null;

    protected function testCompany(): Company
    {
        return $this->testCompany ??= Company::create([
            'legal_name' => 'شركة اختبار',
            'setup_status' => 'completed',
        ]);
    }

    protected function attachCompanyContext(User $user, ?Company $company = null): Company
    {
        $company ??= $this->testCompany();

        CompanyMembership::query()->firstOrCreate(
            ['company_id' => $company->id, 'user_id' => $user->id],
            [
                'role' => match ($user->role) {
                    'admin' => 'owner',
                    'hr' => 'hr',
                    'reviewer' => 'reviewer',
                    default => 'member',
                },
                'status' => 'active',
            ],
        );

        $token = $user->createToken('company-feature-test');
        $token->accessToken->forceFill(['company_id' => $company->id])->save();
        $user->withAccessToken($token->accessToken);

        return $company;
    }
}
