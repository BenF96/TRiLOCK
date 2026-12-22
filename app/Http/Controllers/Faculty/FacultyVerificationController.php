<?php

namespace App\Http\Controllers\Faculty;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Notifications\VerifyFacultyEmailNotification;
use Illuminate\Http\Request;
use Illuminate\Support\Timebox;
use Throwable;

/**
 * Email verification for faculty self-registrations. The registrant can't sign in yet
 * (their account is pending), so the link is authorised by its signature, not a session.
 */
class FacultyVerificationController extends Controller
{
    /** GET (signed): marks the email verified - an admin can then approve the account. */
    public function verify(Request $request, User $user, string $hash)
    {
        // The signature covers the hash, but the email may have changed since it was sent
        if (!hash_equals(sha1($user->email), $hash)) {
            return redirect()->route('login')->withErrors([
                'email' => 'This verification link is no longer valid. Request a new one from the sign-in page.',
            ]);
        }

        if (!$user->email_verified_at) {
            $user->forceFill(['email_verified_at' => now()])->save();
        }

        $message = $user->status === User::STATUS_PENDING
            ? 'Email verified. An administrator will now review your registration - you can sign in once it is approved.'
            : 'Email verified.';

        return redirect()->route('login')->with('status', $message);
    }

    /**
     * POST: emails a fresh link to a pending, unverified registration. The reply is the
     * same whatever the email is, and padded in time, so it reveals nothing about which
     * addresses have registered.
     */
    public function resend(Request $request)
    {
        $request->validate(['email' => ['required', 'email']]);

        app(Timebox::class)->call(function () use ($request) {
            $user = User::pendingFaculty()->whereNull('email_verified_at')
                ->where('email', $request->input('email'))->first();
            if ($user) {
                try {
                    $user->notify(new VerifyFacultyEmailNotification);
                } catch (Throwable $e) {
                    report($e);
                }
            }
        }, config('auth.passwords.users.min_response_ms', 0) * 1000);

        return redirect()->route('login')->with('status',
            'If that email belongs to a registration awaiting verification, a new verification link has been sent to it.');
    }
}
