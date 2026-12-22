<?php

namespace App\Http\Controllers\Faculty;

use App\Http\Controllers\AuthController;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Notifications\FacultyRegisteredNotification;
use App\Notifications\VerifyFacultyEmailNotification;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\Rules\Password;
use Throwable;

/**
 * Self-service sign-up for faculty members.
 *
 * A faculty account can unlock the door from the web, so a new registration is created
 * 'pending': it can't sign in until the registrant verifies their email (signed link) AND
 * an administrator checks the details and approves it on the Manage Faculty page. Active
 * admins are emailed about each registration. The form never sets role or status.
 */
class FacultyRegistrationController extends Controller
{
    public function show()
    {
        if (Auth::check()) {
            return redirect()->route(AuthController::homeRouteFor(Auth::user()));
        }

        return view('faculty.register');
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'employee_student_id' => 'required|string|max:100|unique:users,employee_student_id',
            'first_name'          => 'required|string|max:255',
            'middle_name'         => 'nullable|string|max:255',
            'last_name'           => 'required|string|max:255',
            'email'               => 'required|email|max:255|unique:users,email',
            'password'            => ['required', 'confirmed', Password::min(8)->letters()->numbers()],
            'accept_terms'        => 'accepted',
        ], [
            'accept_terms.accepted' => 'You must agree to the Terms & Conditions and Privacy Policy to register.',
        ], [
            'employee_student_id' => 'employee ID',
        ]);

        $user = User::create([
            'employee_student_id' => $validated['employee_student_id'],
            'first_name'          => $validated['first_name'],
            'middle_name'         => $validated['middle_name'] ?? null,
            'last_name'           => $validated['last_name'],
            'name'                => "{$validated['first_name']} {$validated['last_name']}",
            'email'               => $validated['email'],
            'password'            => $validated['password'], // hashed by the model cast
            'role'                => 'faculty',
            'status'              => User::STATUS_PENDING, // email verification + admin approval
        ]);
        // Record of consent to the Terms and Privacy Policy (not mass-assignable)
        $user->forceFill(['terms_accepted_at' => now()])->save();

        // Mail failures mustn't lose the registration: the admin can resend verification
        // from Manage Faculty, and the pending count shows there regardless.
        try {
            $user->notify(new VerifyFacultyEmailNotification);
        } catch (Throwable $e) {
            report($e);
        }
        try {
            Notification::send(
                User::where('role', 'admin')->where('status', User::STATUS_ACTIVE)->get(),
                new FacultyRegisteredNotification($user)
            );
        } catch (Throwable $e) {
            report($e);
        }

        return redirect()->route('login')->with(
            'status',
            'Registration received. Check your email and click the verification link - then an administrator will review your account. You can sign in once it is approved.'
        );
    }
}
