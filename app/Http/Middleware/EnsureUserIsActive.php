<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Re-check is_active on every authenticated request (issue #4).
 *
 * Login already rejects deactivated accounts, but without this a user
 * deactivated mid-session (or via a remember-me cookie) kept working
 * until the session expired. StaffController::toggleActive also deletes
 * the user's session rows and rotates the remember token; this is the
 * backstop for any session that survives (e.g. non-database drivers).
 */
class EnsureUserIsActive
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user && !$user->is_active) {
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect()->route('login')
                ->with('error', 'This account has been deactivated. Please contact your StayingHotel ERP administrator.');
        }

        return $next($request);
    }
}
