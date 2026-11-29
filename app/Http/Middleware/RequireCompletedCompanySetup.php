<?php

namespace App\Http\Middleware;

use App\Models\CompanyMembership;
use App\Support\CompanyScope;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

class RequireCompletedCompanySetup
{
    public function handle(Request $request, Closure $next)
    {
        $membership = $request->attributes->get('company_membership');
        abort_unless(
            $membership instanceof CompanyMembership
            && $membership->company?->setup_status === 'completed',
            409,
            'أكمل إعداد المنشأة واعتماد ملخصها قبل استخدام موارد الأعمال.'
        );

        foreach ($request->route()->parameters() as $parameter) {
            if ($parameter instanceof Model && array_key_exists('company_id', $parameter->getAttributes())) {
                CompanyScope::assert($parameter, $request);
            }
        }

        return $next($request);
    }
}
