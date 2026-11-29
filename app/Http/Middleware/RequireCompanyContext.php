<?php

namespace App\Http\Middleware;

use App\Services\CompanyContextService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

class RequireCompanyContext
{
    public function handle(Request $request, Closure $next): Response
    {
        $body = $request->json()->all() + $request->request->all();
        if (
            array_key_exists('company_id', $body)
            || $request->query->has('company_id')
            || $request->headers->has('X-Company-ID')
        ) {
            throw ValidationException::withMessages([
                'company_id' => 'يحدد الخادم المنشأة من سياق العضوية، ولا يقبل معرف المنشأة في هذا الطلب.',
            ]);
        }

        $membership = app(CompanyContextService::class)->activeMembership($request);
        abort_unless($membership, 403, 'يلزم سياق منشأة وعضوية نشطة للوصول إلى هذا المورد.');

        $request->attributes->set('company_membership', $membership);

        return $next($request);
    }
}
