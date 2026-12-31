<?php

namespace App\Http\Controllers;

use App\Models\AccessLog;
use App\Models\User;
use App\Notifications\FacultyDecisionNotification;
use App\Notifications\FacultySignInLinkNotification;
use App\Support\PasswordLink;
use App\Support\RemoteUnlock;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Manage Faculty (admin). Self-registered faculty can't sign in until an admin has
 * checked the details (employee ID against school records) and approved the account here. Approved faculty can then be suspended and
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
            ->with(['approver', 'activeRfidCard', 'activeFingerprints', 'activePin'])
            // Oldest registrations first in the queue; most recent first elsewhere
            ->orderBy('created_at', $tab === 'pending' ? 'asc' : 'desc')
            ->paginate(15)
            ->withQueryString();

        // Sending another link cancels a working one, so the page asks first
        $liveLinks = $tab === 'active' ? PasswordLink::liveSentAt($faculty->pluck('email')) : collect();

        return view('faculty-manage.index', compact('tab', 'counts', 'faculty', 'search', 'liveLinks'));
    }

    /** Door activity of faculty members: remote unlocks from their dashboard and entries at the door. */
    public function history(Request $request)
    {
        // Remote unlocks the lock never picked up stop showing as pending
        RemoteUnlock::expireStale();

        $filters = $request->validate([
            'faculty' => 'nullable|integer',
            'type'    => 'nullable|in:remote,door',
            'result'  => 'nullable|in:unlocked,pending,not_delivered,denied',
            'from'    => 'nullable|date',
            'to'      => 'nullable|date',
        ]);

        $logs = AccessLog::with(['user', 'device'])
            ->whereHas('user', fn ($q) => $q->where('role', 'faculty'))
            ->when($filters['faculty'] ?? null, fn ($q, $id) => $q->where('user_id', $id))
            ->when($filters['type'] ?? null, fn ($q, $type) => $q
                ->where('authentication_method', $type === 'remote' ? '=' : '!=', 'manual_remote'))
            ->when($filters['result'] ?? null, fn ($q, $result) => $result === 'denied'
                ? $q->where('access_type', 'denied')
                : $q->where('access_type', 'entry')->where('door_status', $result))
            ->when($filters['from'] ?? null, fn ($q, $from) => $q->whereDate('date', '>=', $from))
            ->when($filters['to'] ?? null, fn ($q, $to) => $q->whereDate('date', '<=', $to))
            ->orderByDesc('created_at')->orderByDesc('id')
            ->paginate(20)
            ->withQueryString();

        return view('faculty-manage.history', [
            'logs'    => $logs,
            'filters' => $filters,
            'faculty' => User::where('role', 'faculty')->orderBy('last_name')->orderBy('first_name')->get(),
        ]);
    }

    public function approve(User $user)
    {
        $this->ensureFaculty($user);

        if (!in_array($user->status, [User::STATUS_PENDING, User::STATUS_REJECTED], true)) {
            return back()->with('warning', "{$user->full_name} is not awaiting approval.");
        }

        $user->forceFill([
            'status'           => User::STATUS_ACTIVE,
            'approved_at'      => now(),
            'approved_by'      => Auth::id(),
            'rejected_at'      => null,
            'rejection_reason' => null,
        ])->save();

        $emailed = $this->notify($user, new FacultyDecisionNotification(true));

        return $this->decided("{$user->full_name} is approved and can now sign in.", $emailed);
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

        $emailed = $this->notify($user, new FacultyDecisionNotification(false, $validated['reason'] ?? null));

        return $this->decided("{$user->full_name}'s registration was rejected.", $emailed);
    }

    /**
     * Email faculty an admin added (enrolled at the door, never registered) a link to choose
     * a password, so they can use the dashboard. It is an ordinary password-reset link: same
     * page, same expiry, and it changes nothing until they use it. It does cancel any link
     * they already have, so replacing a working one takes an explicit 'resend'.
     */
    public function sendSignInLink(Request $request, User $user)
    {
        $this->ensureFaculty($user);

        $sentAt = PasswordLink::liveSentAt([$user->email])->first();
        if ($sentAt && $user->status === User::STATUS_ACTIVE && !$request->boolean('resend')
            && !Password::getRepository()->recentlyCreatedToken($user)) {
            return back()->with('warning', "Nothing was sent: the link emailed to {$user->full_name} at {$sentAt->format('g:i A')} still works. Ask them to open their newest email, or choose \"Send sign-in link\" again to replace it.");
        }

        try {
            $status = Password::sendResetLink(
                ['id' => $user->id, 'role' => 'faculty', 'status' => User::STATUS_ACTIVE],
                function (User $user, string $token) {
                    try {
                        $user->notify(new FacultySignInLinkNotification($token));
                    } catch (Throwable $e) {
                        Password::deleteToken($user); // so the admin can retry right away
                        throw $e;
                    }
                }
            );
        } catch (Throwable $e) {
            report($e);

            return back()->with('error', "The sign-in link for {$user->full_name} could not be sent. Nothing was changed; please try again.");
        }

        return match ($status) {
            Password::RESET_LINK_SENT => back()->with('success', "Sign-in link sent to {$user->email}. It works for " . config('auth.passwords.users.expire') . ' minutes.'),
            Password::RESET_THROTTLED => back()->with('warning', "A link was just sent to {$user->full_name}. Wait a minute before sending another."),
            default                   => back()->with('warning', "{$user->full_name} is not active, so no link was sent."),
        };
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

    /**
     * Delete the account and its door enrollment together: the cards, fingerprints and PIN
     * go with the user row (foreign keys cascade), and the lock is told to wipe the
     * fingerprints from its sensor. Access log entries stay, without the name.
     */
    public function destroy(User $user)
    {
        $this->ensureFaculty($user);

        $name           = $user->full_name;
        $photo          = $user->photo;
        $fingerprintIds = $user->fingerprints()->pluck('fingerprint_id')->all();

        Password::deleteToken($user); // an unused reset link must not outlive the account
        $user->delete();

        UserController::notifyDevicesToSync($fingerprintIds);

        if ($photo) {
            try {
                Storage::delete($photo);
            } catch (Throwable $e) {
                report($e); // the account is already gone; a leftover file mustn't look like a failure
            }
        }

        return back()->with('success', "{$name} was deleted, along with their card, fingerprints and PIN.");
    }

    /** This page only ever acts on faculty accounts - never admins or students. */
    private function ensureFaculty(User $user): void
    {
        abort_unless($user->role === 'faculty', 404);
    }

    /** The decision is saved either way; say so if they weren't told about it. */
    private function decided(string $message, bool $emailed)
    {
        return $emailed
            ? back()->with('success', "{$message} They've been emailed.")
            : back()->with('warning', "{$message} The email telling them could not be sent, so please let them know yourself.");
    }

    /** A mail failure mustn't undo a decision that was already saved. False if it failed. */
    private function notify(User $user, $notification): bool
    {
        try {
            $user->notify($notification);

            return true;
        } catch (Throwable $e) {
            report($e);

            return false;
        }
    }
}
