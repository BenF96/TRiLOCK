<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password as PasswordRule;

/**
 * Forgot-password flow for the web accounts: admins (console) and faculty (faculty
 * dashboard). Only active admins and faculty can sign in, so only they get reset
 * links - a faculty registration still awaiting approval gets nothing. Everyone else
 * gets the same generic reply so the form can't be used to discover which emails are
 * registered.
 */
class PasswordResetController extends Controller
{
    /** Extra conditions the broker adds when it looks up the user. */
    // An array value becomes whereIn() in the user provider.
    private const ELIGIBLE = ['role' => ['admin', 'faculty'], 'status' => 'active'];

    private const GENERIC_SENT = 'If that email belongs to an active administrator or faculty account, a password reset link has been sent to it.';

    public function showRequestForm()
    {
        if (Auth::check()) {
            return redirect()->route(AuthController::homeRouteFor(Auth::user()));
        }

        return view('auth.forgot-password');
    }

    public function sendResetLink(Request $request)
    {
        $request->validate(['email' => ['required', 'email']]);

        $status = Password::sendResetLink($request->only('email') + self::ELIGIBLE);

        if ($status === Password::RESET_THROTTLED) {
            return back()->withErrors([
                'email' => 'A reset link was requested recently. Please wait a minute before trying again.',
            ])->onlyInput('email');
        }

        // Sent, or no eligible user: answer identically either way.
        return back()->with('status', self::GENERIC_SENT);
    }

    public function showResetForm(Request $request, string $token)
    {
        return view('auth.reset-password', [
            'token' => $token,
            'email' => $request->query('email', ''),
        ]);
    }

    public function reset(Request $request)
    {
        $request->validate([
            'token' => ['required'],
            'email' => ['required', 'email'],
            'password' => ['required', 'confirmed', PasswordRule::min(8)],
        ]);

        $status = Password::reset(
            $request->only('email', 'password', 'password_confirmation', 'token') + self::ELIGIBLE,
            function (User $user, string $password) {
                $user->forceFill([
                    'password' => Hash::make($password),
                    // Kill any "remember me" cookie an attacker may hold.
                    'remember_token' => Str::random(60),
                ])->save();

                event(new PasswordReset($user));
            }
        );

        if ($status === Password::PASSWORD_RESET) {
            return redirect()->route('login')
                ->with('status', 'Your password has been reset. You can sign in with your new password.');
        }

        return back()->withErrors([
            'email' => 'This password reset link is invalid or has expired. Please request a new one.',
        ])->onlyInput('email');
    }
}
