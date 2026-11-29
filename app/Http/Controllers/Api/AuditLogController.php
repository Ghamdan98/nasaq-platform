<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use Illuminate\Http\Request;

class AuditLogController extends Controller
{
    public function index()
    {
        abort_unless(request()->user()->isAdmin(), 403);

        return response()->json(AuditLog::with('user')->whereNull('company_id')->latest()->get());
    }

    public function companyIndex(Request $request)
    {
        $membership = $request->attributes->get('company_membership');
        abort_unless($membership?->hasPermission('view_company_audit'), 403);

        return response()->json(
            AuditLog::with('user:id,name')
                ->where('company_id', $membership->company_id)
                ->latest('id')
                ->paginate(25)
        )->header('Cache-Control', 'no-store');
    }
}
