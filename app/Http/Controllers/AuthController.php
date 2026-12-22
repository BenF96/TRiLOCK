<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use App\Models\User;
use App\Support\AccountSecurity;

class AuthController extends Controller
{
    public function showLogin()
    {
        if (Auth::check()) {
            return redirect()->route(self::homeRouteFor(Auth::user()));
        }
        return view('auth.login');
    }

    public function login(Request $request)
    {
        $credentials = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required'],
        ]);

        $throttleKey = Str::transliterate(Str::lower($credentials['email']).'|'.$request->ip());

        if (RateLimiter::tooManyAttempts($throttleKey, 5)) {
            $seconds = RateLimiter::availableIn($throttleKey);

            return back()->withErrors([
                'email' => "Too many login attempts. Please try again in {$seconds} seconds.",
            ])->onlyInput('email');
        }

        if (Auth::attempt($credentials, $request->boolean('remember'))) {
            RateLimiter::clear($throttleKey);
            $user = Auth::user();
            if ($user->status !== 'active') {
                Auth::logout();
                $request->session()->invalidate();
                $request->session()->regenerateToken();
                return back()->withErrors(['email' => self::notActiveMessage($user)])
                    ->with('resend_verification', $user->status === User::STATUS_PENDING && !$user->email_verified_at)
                    ->onlyInput('email');
            }

            if (!in_array($user->role, ['admin', 'faculty'], true)) {
                Auth::logout();
                $request->session()->invalidate();
                $request->session()->regenerateToken();
                return back()->withErrors([
                    'email' => 'Access Denied: Web access is restricted to Administrators and Faculty. Students and staff use their RFID/Fingerprint credentials at the door.',
                ])->onlyInput('email');
            }

            $request->session()->regenerate();

            // Faculty never go to an admin URL they may have been bounced from (intended()).
            if ($user->role === 'faculty') {
                return redirect()->route('faculty.dashboard')
                    ->with('success', 'Welcome back, ' . $user->name . '!');
            }

            return redirect()->intended(route('dashboard'))
                ->with('success', 'Welcome back, ' . $user->name . '!');
        }

        RateLimiter::hit($throttleKey, 60);

        return back()->withErrors([
            'email' => 'The provided credentials do not match our records.',
        ])->onlyInput('email');
    }

    /** Why a correct password still can't sign in - only shown after the password matched. */
    private static function notActiveMessage(User $user): string
    {
        return match ($user->status) {
            User::STATUS_PENDING => $user->email_verified_at
                ? 'Your registration is awaiting administrator approval. You will be emailed once it is reviewed.'
                : 'Please verify your email first - click the link we emailed you. An administrator reviews your registration after that.',
            User::STATUS_REJECTED => 'Your faculty registration was not approved. Contact your system administrator if you think this is a mistake.',
            default => 'Access Denied: Your account is suspended. Contact your system administrator.',
        };
    }

    /**
     * Where a signed-in user belongs: admins get the console, faculty their dashboard.
     */
    public static function homeRouteFor(User $user): string
    {
        return $user->role === 'faculty' ? 'faculty.dashboard' : 'dashboard';
    }

    public function logout(Request $request)
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login')->with('info', 'You have been logged out.');
    }

    public function profile()
    {
        $user = Auth::user()->load(['rfidCards', 'fingerprints']);
        return view('auth.profile', compact('user'));
    }

    public function updateProfile(Request $request)
    {
        /** @var User $user */
        $user = Auth::user();

        $validated = $request->validate([
            'first_name' => 'required|string|max:255',
            'middle_name' => 'nullable|string|max:255',
            'last_name' => 'required|string|max:255',
            'email' => 'required|email|max:255|unique:users,email,' . $user->id,
            'password' => 'nullable|string|min:8|confirmed',
            'photo' => 'nullable|image|max:2048',
            // A hijacked session (unattended browser) must not be able to take over the
            // admin account by changing its password or login email.
            'current_password' => [
                \Illuminate\Validation\Rule::requiredIf(
                    fn () => $request->filled('password') || $request->input('email') !== $user->email
                ),
                'nullable',
                'current_password',
            ],
        ]);

        $user->first_name = $validated['first_name'];
        $user->middle_name = $validated['middle_name'] ?? null;
        $user->last_name = $validated['last_name'];
        $user->name = "{$validated['first_name']} {$validated['last_name']}";

        // New password rotates the remember-me token; the owner is emailed about a password
        // change, and the OLD address about an email change.
        $sendAlerts = AccountSecurity::applyCredentialChanges(
            $user, $validated['password'] ?? null, $validated['email'], $request
        );

        if ($request->hasFile('photo')) {
            $path = $request->file('photo')->store('photos');
            $user->photo = $path;
        }

        $user->save();
        $sendAlerts();

        return back()->with('success', 'Profile updated successfully.');
    }
}
