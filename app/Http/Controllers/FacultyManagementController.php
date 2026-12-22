<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Notifications\FacultyDecisionNotification;
use App\Notifications\VerifyFacultyEmailNotification;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Throwable;

/**
 * Manage Faculty (admin). Self-registered faculty can't sign in until the registrant has
 * verified their email AND an admin has checked the details (employee ID against school
 * records) and approved the account here. Approved faculty can then be suspended and
 * reactivated from the same page. Who decided, and when, is recorded on the account.
 */
class FacultyManagementController extends Controller
{
    public const TABS = [
        'pending'   => User::STATUS_PENDING,
        'active'    => User::STATUS_ACTIVE,
        'suspended' => User::STATUS_INACTIVE,
        'rejected'  => User::STATUS_REJECTED,
    ];

    public function index(Request $request)
    {
        $tab = array_key_exists($request->query('tab'), self::TABS) ? $request->query('tab') : 'pending';

        $counts = User::where('role', 'faculty')
            ->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status');

        $search = trim((string) $request->query('search', ''));
        $faculty = User::where('role', 'faculty')
            ->where('status', self::TABS[$tab])
            ->when($search !== '', function ($q) use ($search) {
                // LOWER() LIKE works on Postgres and SQLite alike (ILIKE is Postgres-only)
                $like = '%'.mb_strtolower(addcslashes($search, '%_\\')).'%';
                $q->where(fn ($q) => $q
                    ->whereRaw('LOWER(first_name) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(last_name) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(email) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(employee_student_id) LIKE ?', [$like]));
            })
            ->with('approver')
            // Oldest registrations first in the queue; most recent first elsewhere
            ->orderBy('created_at', $tab === 'pending' ? 'asc' : 'desc')
            ->paginate(15)
            ->withQueryString();

        return view('faculty-manage.index', compact('tab', 'counts', 'faculty', 'search'));
    }

    public function approve(User $user)
    {
        $this->ensureFaculty($user);

        if (!in_array($user->status, [User::STATUS_PENDING, User::STATUS_REJECTED], true)) {
            return back()->with('warning', "{$user->full_name} is not awaiting approval.");
        }
        if (!$user->email_verified_at) {
            return back()->with('error', "{$user->full_name} hasn't verified their email yet. Resend the verification email, or wait for them to click the link.");
        }

        $user->forceFill([
            'status'           => User::STATUS_ACTIVE,
            'approved_at'      => now(),
            'approved_by'      => Auth::id(),
            'rejected_at'      => null,
            'rejection_reason' => null,
        ])->save();

        $this->notify($user, new FacultyDecisionNotification(true));

        return back()->with('success', "{$user->full_name} is approved and can now sign in. They've been emailed.");
    }

    public function reject(Request $request, User $user)
    {
        $this->ensureFaculty($user);
        $validated = $request->validate(['reason' => 'nullable|string|max:500']);

        if ($user->status !== User::STATUS_PENDING) {
            return back()->with('warning', "{$user->full_name} is not awaiting approval.");
        }

        $user->forceFill([
            'status'           => User::STATUS_REJECTED,
            'rejected_at'      => now(),
            'approved_by'      => Auth::id(), // the admin who made the decision
            'rejection_reason' => $validated['reason'] ?? null,
        ])->save();

        $this->notify($user, new FacultyDecisionNotification(false, $validated['reason'] ?? null));

        return back()->with('success', "{$user->full_name}'s registration was rejected. They've been emailed.");
    }

    public function suspend(User $user)
    {
        $this->ensureFaculty($user);
        if ($user->status !== User::STATUS_ACTIVE) {
            return back()->with('warning', "{$user->full_name} is not active.");
        }

        $user->forceFill(['status' => User::STATUS_INACTIVE])->save();
        UserController::notifyDevicesToSync();

        return back()->with('success', "{$user->full_name} is suspended: they can't sign in or use the door until reactivated.");
    }

    public function reactivate(User $user)
    {
        $this->ensureFaculty($user);
        if ($user->status !== User::STATUS_INACTIVE) {
            return back()->with('warning', "{$user->full_name} is not suspended.");
        }

        $user->forceFill(['status' => User::STATUS_ACTIVE])->save();
        UserController::notifyDevicesToSync();

        return back()->with('success', "{$user->full_name} is active again.");
    }

    public function resendVerification(User $user)
    {
        $this->ensureFaculty($user);
        if ($user->status !== User::STATUS_PENDING || $user->email_verified_at) {
            return back()->with('warning', "{$user->full_name} doesn't need a verification email.");
        }

        $this->notify($user, new VerifyFacultyEmailNotification);

        return back()->with('success', "Verification email sent to {$user->email}.");
    }

    /** This page only ever acts on faculty accounts - never admins or students. */
    private function ensureFaculty(User $user): void
    {
        abort_unless($user->role === 'faculty', 404);
    }

    /** A mail failure mustn't undo or hide a decision that was already saved. */
    private function notify(User $user, $notification): void
    {
        try {
            $user->notify($notification);
        } catch (Throwable $e) {
            report($e);
        }
    }
}
