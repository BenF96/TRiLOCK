<?php

namespace App\Http\Controllers\Faculty;

use App\Http\Controllers\AuthController;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rules\Password;

/**
 * Self-service sign-up for faculty members.
 *
 * A faculty account can unlock the door from the web, so a new registration is created
 * inactive: it can't sign in until an administrator reviews it and sets it to active on
 * the Users page. The registration form never sets the role or status from user input.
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
        ], [], [
            'employee_student_id' => 'employee ID',
        ]);

        User::create([
            'employee_student_id' => $validated['employee_student_id'],
            'first_name'          => $validated['first_name'],
            'middle_name'         => $validated['middle_name'] ?? null,
            'last_name'           => $validated['last_name'],
            'name'                => "{$validated['first_name']} {$validated['last_name']}",
            'email'               => $validated['email'],
            'password'            => $validated['password'], // hashed by the model cast
            'role'                => 'faculty',
            'status'              => 'inactive', // pending admin approval
        ]);

        return redirect()->route('login')->with(
            'status',
            'Registration received. An administrator must approve your account before you can sign in.'
        );
    }
}
