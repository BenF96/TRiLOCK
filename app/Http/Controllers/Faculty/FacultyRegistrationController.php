<?php

namespace App\Http\Controllers\Faculty;

use App\Http\Controllers\AuthController;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Notifications\FacultyRegisteredNotification;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\Rules\Password;
use Throwable;

/**
 * Self-service sign-up for faculty members.
 *
 * A faculty account can unlock the door from the web, so a new registration is created
 * 'pending': it can't sign in until an administrator checks the details and approves it
 * on the Manage Faculty page. Active admins are emailed about each registration. The form never sets role or status.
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
        ], [
            // Usually someone an admin already enrolled at the door: they have an account
            'employee_student_id.unique' => 'This employee ID already has an account. If an administrator enrolled you, use "Set your password" below instead of registering.',
            'email.unique'               => 'This email already has an account. If an administrator enrolled you, use "Set your password" below instead of registering.',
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
            'status'              => User::STATUS_PENDING, // until an admin approves it
        ]);

        // A mail failure mustn't lose the registration: the pending count shows on Manage
        // Faculty regardless.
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
            'Registration received. An administrator will review your account. You will be emailed once it is reviewed, and can sign in once it is approved.'
        );
    }
}
