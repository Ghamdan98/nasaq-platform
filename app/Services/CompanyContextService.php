<?php

namespace App\Services;

use App\Models\CompanyMembership;
use App\Models\User;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;

class CompanyContextService
{
    public function activeMembership(Request $request): ?CompanyMembership
    {
        $user = $request->user();
        $token = $user?->currentAccessToken();

        if (! $user || $user->role === 'developer' || ! $token instanceof PersonalAccessToken || ! $token->company_id) {
            return null;
        }

        return CompanyMembership::query()
            ->with('company')
            ->where('company_id', $token->company_id)
            ->where('user_id', $user->getKey())
            ->where('status', 'active')
            ->first();
    }

    public function activate(Request $request, string $companyId): CompanyMembership
    {
        $user = $request->user();
        $token = $user?->currentAccessToken();

        abort_unless($user && $user->role !== 'developer' && $token instanceof PersonalAccessToken, 403, 'يتطلب سياق المنشأة جلسة API موثوقة.');

        $membership = CompanyMembership::query()
            ->with('company')
            ->where('company_id', $companyId)
            ->where('user_id', $user->getKey())
            ->where('status', 'active')
            ->first();

        abort_unless($membership, 403, 'لا توجد عضوية نشطة للمستخدم في هذه المنشأة.');

        $token->forceFill(['company_id' => $membership->company_id])->save();

        return $membership;
    }

    public function activateSoleMembership(PersonalAccessToken $token, User $user): void
    {
        if ($user->role === 'developer') {
            return;
        }

        $memberships = CompanyMembership::query()
            ->where('user_id', $user->getKey())
            ->where('status', 'active')
            ->limit(2)
            ->get(['company_id']);

        if ($memberships->count() === 1) {
            $token->forceFill(['company_id' => $memberships->first()->company_id])->save();
        }
    }

    public function clearCompanyFromUserTokens(int $userId, string $companyId): void
    {
        $user = User::query()->findOrFail($userId);
        $user->tokens()->where('company_id', $companyId)->update(['company_id' => null]);
    }
}
