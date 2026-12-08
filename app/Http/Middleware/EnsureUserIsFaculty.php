<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Faculty dashboard access: an active account with the faculty role.
 *
 * Admins are sent to their own console (which already has the full door controls);
 * anyone else, including a faculty account an admin has deactivated mid-session, is
 * signed out.
 */
class EnsureUserIsFaculty
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user && $user->role === 'faculty' && $user->status === 'active') {
            return $next($request);
        }

        if ($user && $user->role === 'admin' && $user->status === 'active') {
            return $request->expectsJson()
                ? response()->json(['status' => 'error', 'message' => 'Use the admin console.'], 403)
                : redirect()->route('dashboard');
        }

        if ($user) {
            Auth::logout();
            if ($request->hasSession()) {
                $request->session()->invalidate();
                $request->session()->regenerateToken();
            }
        }

        if ($request->expectsJson()) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Unauthorized. Faculty access only.',
            ], 403);
        }

        return redirect()->route('login')->withErrors([
            'email' => 'Access Denied: Your account is inactive or not a faculty account.',
        ]);
    }
}
