<?php

namespace App\Http\Controllers;

use App\Models\RfidCard;
use App\Models\Setting;
use App\Models\Device;
use App\Models\User;
use App\Services\EnrollmentService;
use Illuminate\Http\Request;

/**
 * RFID Bypass registration. A registered user's RFID card unlocks the door on a tap
 * alone, skipping fingerprint + PIN. The normal 3-factor check is unchanged for every
 * other card. The admin-set limit (settings.bypass_user_limit) caps how many users can
 * hold bypass at once.
 */
class RfidBypassController extends Controller
{
    public function index()
    {
        $settings = Setting::getSettings();

        $bypassCards = RfidCard::with('user')
            ->where('bypass_mfa', true)
            ->orderByDesc('updated_at')
            ->get();

        // Users who can be registered: active, with an active card that isn't bypass yet
        $eligibleUsers = User::where('status', 'active')
            ->whereHas('activeRfidCard', fn ($q) => $q->where('bypass_mfa', false))
            ->with('activeRfidCard')
            ->orderBy('first_name')
            ->get();

        $mainControllers = Device::where('device_type', 'esp32_main')->orderBy('device_name')->get();

        return view('bypass.index', [
            'bypassCards'     => $bypassCards,
            'eligibleUsers'   => $eligibleUsers,
            'mainControllers' => $mainControllers,
            'limit'         => (int) $settings->bypass_user_limit,
            'used'          => self::usedSlots(),
        ]);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'user_id' => 'required|exists:users,id',
        ]);

        $user = User::with('activeRfidCard')->findOrFail($validated['user_id']);
        $card = $user->activeRfidCard;

        if ($user->status !== 'active' || !$card) {
            return back()->with('error', "{$user->full_name} needs an active account and an active RFID card before bypass can be registered.");
        }
        if ($card->bypass_mfa) {
            return back()->with('warning', "{$user->full_name} is already registered for RFID bypass.");
        }

        $limit = (int) Setting::getSettings()->bypass_user_limit;
        if (self::usedSlots() >= $limit) {
            return back()->with('error', "Bypass limit reached ({$limit} " . ($limit === 1 ? 'user' : 'users') . "). Revoke a user or raise the limit first.");
        }

        $card->update(['bypass_mfa' => true]);
        UserController::notifyDevicesToSync();

        return back()->with('warning', "{$user->full_name} (card {$card->card_uid}) can now unlock the door with RFID alone - fingerprint + PIN skipped.");
    }

    /**
     * Enrolls a NEW user whose only credential is a card scanned on the lock's reader,
     * registered as a bypass card (no fingerprint or PIN). With check_only the details
     * and limit are validated without saving - the page does that before starting the
     * scan, so the admin isn't asked to tap a card for a form that would be rejected.
     */
    public function enroll(Request $request, EnrollmentService $service)
    {
        $validated = $request->validate([
            'check_only'          => 'nullable|boolean',
            'session_token'       => 'exclude_if:check_only,true|required|string|max:64',
            'employee_student_id' => 'required|string|max:100|unique:users,employee_student_id',
            'first_name'          => 'required|string|max:255',
            'middle_name'         => 'nullable|string|max:255',
            'last_name'           => 'required|string|max:255',
            'email'               => 'required|email|max:255|unique:users,email',
            'role'                => 'required|in:student,faculty,lab_tech',
        ]);

        $limit = (int) Setting::getSettings()->bypass_user_limit;
        if (self::usedSlots() >= $limit) {
            return response()->json(['status' => 'error', 'message' => "Bypass limit reached ({$limit}). Revoke a user or raise the limit first."], 422);
        }

        if ($request->boolean('check_only')) {
            return response()->json(['status' => 'ok']);
        }

        try {
            $card = $service->commitBypassUser($validated['session_token'], $validated);
        } catch (\Throwable $e) {
            return response()->json(['status' => 'error', 'message' => $e->getMessage()], 422);
        }

        session()->flash('warning', "New user {$card->user->full_name} enrolled with bypass card {$card->card_uid} - it unlocks the door with RFID alone.");

        return response()->json(['status' => 'ok', 'card_uid' => $card->card_uid]);
    }

    public function destroy(RfidCard $card)
    {
        $card->update(['bypass_mfa' => false]);
        UserController::notifyDevicesToSync();

        $name = $card->user?->full_name ?? $card->card_uid;

        return back()->with('success', "Bypass revoked: {$name} requires RFID + fingerprint + PIN again.");
    }

    public function updateLimit(Request $request)
    {
        $validated = $request->validate([
            'bypass_user_limit' => 'required|integer|min:0|max:100',
        ]);

        $used = self::usedSlots();
        if ($validated['bypass_user_limit'] < $used) {
            return back()->with('error', "{$used} users are registered for bypass - revoke some before lowering the limit to {$validated['bypass_user_limit']}.");
        }

        Setting::getSettings()->update(['bypass_user_limit' => $validated['bypass_user_limit']]);

        return back()->with('success', "Bypass user limit set to {$validated['bypass_user_limit']}.");
    }

    /** Users currently holding bypass (one per user - a user has one active card). */
    private static function usedSlots(): int
    {
        return RfidCard::where('bypass_mfa', true)->distinct('user_id')->count('user_id');
    }
}
