<?php

namespace App\Support;

use App\Models\User;
use App\Notifications\EmailChangedNotification;
use App\Notifications\PasswordChangedNotification;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Throwable;

/**
 * Applies a signed-in user's own password / email change with the same protections as a
 * password reset: "remember me" cookies are invalidated, and the owner is emailed so a
 * change made from a hijacked session doesn't go unnoticed. The user's OTHER sessions are
 * logged out by the AuthenticateSession middleware (bootstrap/app.php) once the password
 * hash changes; the session making the change stays signed in, since that middleware
 * re-stores the new hash at the end of this request.
 */
class AccountSecurity
{
    /**
     * Sets the new password (if any) and email on $user without saving. Returns a callback
     * that sends the alerts - call it after $user->save() succeeds, so nobody is told about
     * a change that didn't happen.
     */
    public static function applyCredentialChanges(User $user, ?string $newPassword, string $newEmail, Request $request): callable
    {
        $oldEmail        = $user->email;
        $passwordChanged = !empty($newPassword);

        $user->email = $newEmail;
        $emailChanged = $user->email !== $oldEmail; // compared after the model normalises it

        if ($passwordChanged) {
            $user->password = Hash::make($newPassword);
            // Kill any "remember me" cookie an attacker may hold.
            $user->setRememberToken(Str::random(60));
        }

        return function () use ($user, $oldEmail, $passwordChanged, $emailChanged, $request) {
            $ip   = $request->ip() ?? 'unknown';
            $when = now()->format('M j, Y g:i A T');

            // A mail failure must not undo or hide a change that was already saved.
            if ($passwordChanged) {
                try {
                    // To the current address - after an email change that's the new one;
                    // the old one hears about it from the email-change notice below.
                    $user->notify(new PasswordChangedNotification($ip, $when, PasswordChangedNotification::VIA_PROFILE));
                } catch (Throwable $e) {
                    report($e);
                }
            }

            if ($emailChanged) {
                try {
                    Notification::route('mail', $oldEmail)
                        ->notify(new EmailChangedNotification($user->email, $ip, $when));
                } catch (Throwable $e) {
                    report($e);
                }
            }
        };
    }
}
