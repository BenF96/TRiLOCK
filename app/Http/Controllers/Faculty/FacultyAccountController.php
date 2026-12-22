<?php

namespace App\Http\Controllers\Faculty;

use App\Http\Controllers\Controller;
use App\Support\AccountSecurity;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

/**
 * Faculty can update their own name, email and password. Changing the email or password
 * needs the current password, so an unattended signed-in browser can't take the account
 * over. A new password logs out the account's other sessions (authenticateSessions) and
 * rotates the remember-me token; the owner is emailed about the change (see AccountSecurity).
 */
class FacultyAccountController extends Controller
{
    public function edit()
    {
        return view('faculty.account', ['user' => Auth::user()]);
    }

    public function update(Request $request)
    {
        $user = Auth::user();

        $validated = $request->validate([
            'first_name'       => 'required|string|max:255',
            'middle_name'      => 'nullable|string|max:255',
            'last_name'        => 'required|string|max:255',
            'email'            => ['required', 'email', 'max:255', Rule::unique('users', 'email')->ignore($user->id)],
            'password'         => ['nullable', 'confirmed', Password::min(8)],
            'current_password' => [
                Rule::requiredIf(fn () => $request->filled('password') || $request->input('email') !== $user->email),
                'nullable',
                'current_password',
            ],
        ], [
            'current_password.required'         => 'Enter your current password to change your email or password.',
            'current_password.current_password' => 'Your current password is incorrect.',
        ]);

        $user->first_name  = $validated['first_name'];
        $user->middle_name = $validated['middle_name'] ?? null;
        $user->last_name   = $validated['last_name'];
        $user->name        = "{$validated['first_name']} {$validated['last_name']}";

        // New password rotates the remember-me token; the owner is emailed about a password
        // change, and the OLD address about an email change.
        $sendAlerts = AccountSecurity::applyCredentialChanges(
            $user, $validated['password'] ?? null, $validated['email'], $request
        );
        $user->save();
        $sendAlerts();

        return redirect()->route('faculty.account')->with('success', 'Your account has been updated.');
    }
}
