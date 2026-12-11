<?php

namespace App\Http\Middleware;

use App\Models\AuditLog;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class CheckPermission
{
    public function handle(Request $request, Closure $next, string ...$permissions): Response
    {
        $user = $request->user();

        if (!$user) {
            return redirect()->route('login');
        }

        if ($user->isSuperAdmin()) {
            return $next($request);
        }

        $activeBranchId = $request->attributes->get('active_branch_id');

        foreach ($permissions as $perm) {
            if ($user->hasPermission($perm, $activeBranchId)) {
                return $next($request);
            }
        }

        try {
            AuditLog::log('authorization.denied', null, null, [
                'permissions' => $permissions,
                'path' => $request->path(),
                'method' => $request->method(),
            ], is_numeric($activeBranchId) ? (int) $activeBranchId : null);
        } catch (\Throwable) {
            // Auditing must never turn a denial into a 500.
        }

        abort(403, "Access Denied. You lack the required permission in StayingHotel ERP.");
    }
}
