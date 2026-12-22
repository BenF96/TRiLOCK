<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\Fingerprint;
use App\Models\User;

class FingerprintController extends Controller
{
    public function index(Request $request)
    {
        $query = Fingerprint::with('user');

        if ($request->filled('search')) {
            $search = $request->search;
            $query->where('fingerprint_id', 'like', "%{$search}%")
                ->orWhereHas('user', function ($q) use ($search) {
                    $q->where('first_name', 'like', "%{$search}%")
                      ->orWhere('last_name', 'like', "%{$search}%")
                      ->orWhere('employee_student_id', 'like', "%{$search}%");
                });
        }

        $fingerprints = $query->orderBy('fingerprint_id', 'asc')->paginate(10);
        // Fingers are only ever added by scanning them (enrollment wizard, or Users ->
        // Fingerprints for an existing user) - a typed-in slot number need not exist on the
        // sensor. Users short of Fingerprint::PER_USER active fingers are listed to fix.
        // Bypass-card users are left out: they unlock on the card alone, by design.
        $usersMissingFingers = User::where('status', 'active')
            ->whereDoesntHave('rfidCards', fn ($q) => $q->where('bypass_mfa', true))
            ->has('activeFingerprints', '<', Fingerprint::PER_USER)
            ->withCount('activeFingerprints')
            ->orderBy('last_name')->get();

        return view('fingerprints.index', compact('fingerprints', 'usersMissingFingers'));
    }

    public function toggleStatus(Fingerprint $fingerprint)
    {
        $fingerprint->status = ($fingerprint->status === 'active') ? 'disabled' : 'active';
        $fingerprint->save();

        UserController::notifyDevicesToSync();

        return back()->with('success', "Fingerprint #{$fingerprint->fingerprint_id} status changed to {$fingerprint->status}.");
    }

    public function destroy(Fingerprint $fingerprint)
    {
        $fpId = $fingerprint->fingerprint_id;
        $fingerprint->delete();

        UserController::notifyDevicesToSync([$fpId]);

        return back()->with('success', "Fingerprint #{$fpId} deleted.");
    }
}
