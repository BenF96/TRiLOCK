<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\RfidCard;
use App\Models\User;
use App\Models\AccessLog;

class RfidController extends Controller
{
    public function index(Request $request)
    {
        $query = RfidCard::with('user');

        if ($request->filled('search')) {
            $search = $request->search;
            $query->where('card_uid', 'like', "%{$search}%")
                ->orWhereHas('user', function ($q) use ($search) {
                    $q->where('first_name', 'like', "%{$search}%")
                      ->orWhere('last_name', 'like', "%{$search}%")
                      ->orWhere('employee_student_id', 'like', "%{$search}%");
                });
        }

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        $cards = $query->orderBy('created_at', 'desc')->paginate(10);
        $usersWithoutCard = User::whereDoesntHave('activeRfidCard')->get();

        return view('rfid.index', compact('cards', 'usersWithoutCard'));
    }

    public function store(Request $request)
    {
        // Normalise first - the unique rule compares strings, so "A4B912FD" would otherwise
        // pass as unique next to an existing "A4 B9 12 FD" (the same physical card).
        if ($request->filled('card_uid')) {
            $request->merge(['card_uid' => RfidCard::normalizeUid($request->input('card_uid'))]);
        }

        $validated = $request->validate([
            'card_uid' => 'required|string|max:50|unique:rfid_cards,card_uid',
            'user_id' => 'nullable|exists:users,id',
            'status' => 'nullable|in:active,disabled,lost',
        ]);

        $card = RfidCard::create([
            'card_uid' => $validated['card_uid'],
            'user_id' => $validated['user_id'] ?? null,
            'status' => $validated['status'] ?? 'active',
            'assigned_at' => $validated['user_id'] ? now() : null,
        ]);

        UserController::notifyDevicesToSync();

        return back()->with('success', 'RFID Card registered successfully.');
    }

    public function assign(Request $request, RfidCard $card)
    {
        $validated = $request->validate([
            'user_id' => 'required|exists:users,id',
        ]);

        // Disable existing active cards for this user if replacing lost card
        RfidCard::where('user_id', $validated['user_id'])
            ->where('id', '!=', $card->id)
            ->update(['status' => 'disabled']);

        $card->update([
            'user_id' => $validated['user_id'],
            'status' => 'active',
            // Bypass is granted to a person, not a piece of plastic - a reassigned card
            // starts back at full 3-factor verification.
            'bypass_mfa' => $card->user_id == $validated['user_id'] ? $card->bypass_mfa : false,
            'assigned_at' => now(),
        ]);

        UserController::notifyDevicesToSync();

        return back()->with('success', 'RFID Card assigned to user.');
    }

    public function toggleStatus(RfidCard $card)
    {
        $card->status = ($card->status === 'active') ? 'disabled' : 'active';
        $card->save();

        UserController::notifyDevicesToSync();

        return back()->with('success', "Card {$card->card_uid} status updated to {$card->status}.");
    }

    /**
     * Grant / revoke "bypass" on a card: a bypass card unlocks the door on an RFID tap
     * alone, skipping the fingerprint + PIN factors (online and offline). Only an active
     * card assigned to a user can be made a bypass card, so every bypass entry in the
     * audit trail is attributed to a person.
     */
    public function toggleBypass(RfidCard $card)
    {
        if (!$card->bypass_mfa && (!$card->user_id || $card->status !== 'active')) {
            return back()->with('error', "Card {$card->card_uid} must be active and assigned to a user before it can bypass verification.");
        }

        $card->bypass_mfa = !$card->bypass_mfa;
        $card->save();

        UserController::notifyDevicesToSync();

        return $card->bypass_mfa
            ? back()->with('warning', "Card {$card->card_uid} can now unlock the door with RFID alone (fingerprint + PIN bypassed).")
            : back()->with('success', "Bypass revoked: card {$card->card_uid} requires full 3-factor verification again.");
    }

    public function markLost(RfidCard $card)
    {
        $card->status = 'lost';
        $card->bypass_mfa = false;
        $card->save();

        UserController::notifyDevicesToSync();

        return back()->with('warning', "Card {$card->card_uid} reported lost and deactivated.");
    }

    public function destroy(RfidCard $card)
    {
        $card->delete();

        UserController::notifyDevicesToSync();

        return back()->with('success', 'RFID Card record deleted.');
    }
}
