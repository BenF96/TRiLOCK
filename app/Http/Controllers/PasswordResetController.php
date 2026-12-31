<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Notifications\PasswordChangedNotification;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Support\Timebox;
use Illuminate\Validation\Rules\Password as PasswordRule;
use Throwable;

/**
 * Forgot-password flow for the web accounts: admins (console) and faculty (faculty
 * dashboard). Only active admins and faculty can sign in, so only they get reset
 * links - a faculty registration still awaiting approval gets nothing. Everyone else
 * gets the same generic reply so the form can't be used to discover which emails are
 * registered - that includes "already sent one recently" (which only happens for real
 * accounts), mail-server failures (which only happen when there is mail to send), and the
 * time taken to send (padded to a fixed minimum).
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

        // Sent, throttled, no eligible user or mail failure: answer identically, and no
        // sooner than the configured minimum, so the reply leaks nothing about the email.
        app(Timebox::class)->call(function () use ($request) {
            try {
                Password::sendResetLink($request->only('email') + self::ELIGIBLE);
            } catch (Throwable $e) {
                report($e);
            }
        }, config('auth.passwords.users.min_response_ms', 0) * 1000);

        return back()->with('status', self::GENERIC_SENT);
    }

    /**
     * A dead link says so straight away instead of after a new password is typed. The page is
     * the same for a wrong token and an unknown email, and padded like the form above.
     */
    public function showResetForm(Request $request, string $token)
    {
        $email = $request->query('email');
        $email = is_string($email) ? $email : '';

        $works = app(Timebox::class)->call(function () use ($email, $token) {
            $user = $email === '' ? null : Password::getUser(['email' => $email] + self::ELIGIBLE);

            return $user !== null && Password::tokenExists($user, $token);
        }, min(1000, config('auth.passwords.users.min_response_ms', 0)) * 1000);

        return $works
            ? view('auth.reset-password', compact('token', 'email'))
            : view('auth.reset-link-invalid');
    }

    public function reset(Request $request)
    {
        $request->validate([
            'token' => ['required'],
            'email' => ['required', 'email'],
            'password' => ['required', 'confirmed', PasswordRule::min(8)],
        ]);

        $resetUser = null;

        $status = Password::reset(
            $request->only('email', 'password', 'password_confirmation', 'token') + self::ELIGIBLE,
            function (User $user, string $password) use (&$resetUser) {
                $user->forceFill([
                    'password' => Hash::make($password),
                    // Kill any "remember me" cookie an attacker may hold.
                    'remember_token' => Str::random(60),
                ])->save();

                // Other sessions still holding the old password hash are logged out by
                // the AuthenticateSession middleware (see bootstrap/app.php).
                event(new PasswordReset($user));
                $resetUser = $user;
            }
        );

        if ($status === Password::PASSWORD_RESET) {
            $this->notifyPasswordChanged($resetUser, $request);

            return redirect()->route('login')
                ->with('status', 'Your password has been reset. You can sign in with your new password.');
        }

        return back()->withErrors([
            'email' => 'This password reset link is invalid or has expired. Please request a new one.',
        ])->onlyInput('email');
    }

    /** Tell the owner about the reset; a mail failure must not undo or hide the reset. */
    private function notifyPasswordChanged(User $user, Request $request): void
    {
        try {
            $user->notify(new PasswordChangedNotification(
                $request->ip() ?? 'unknown',
                now()->format('M j, Y g:i A T'),
            ));
        } catch (Throwable $e) {
            report($e);
        }
    }
}
