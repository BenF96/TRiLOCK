<?php

namespace App\Http\Controllers;

use App\Models\Device;
use App\Models\Fingerprint;
use App\Models\User;
use App\Services\EnrollmentService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Scan (or re-scan) both fingers for a user who already exists - e.g. one enrolled with a
 * single finger before two-finger enrollment, or one whose finger changed. The scanning
 * itself goes through the wizard's fingerprint endpoints (enroll.fingerprint.*); this
 * only opens the session for the user, and saves or cancels it.
 */
class FingerprintEnrollmentController extends Controller
{
    public function __construct(private readonly EnrollmentService $service) {}

    public function show(User $user)
    {
        $user->load('fingerprints');
        $mainControllers = Device::where('device_type', 'esp32_main')->orderBy('device_name')->get();

        return view('fingerprints.enroll', compact('user', 'mainControllers'));
    }

    public function start(Request $request, User $user)
    {
        $validated = $request->validate(['device_id' => 'nullable|exists:devices,id']);

        try {
            $token = $this->service->startReplaceFingerprintsSession(
                $request->user()->id, $user, $validated['device_id'] ?? null);

            return response()->json(['status' => 'ok', 'session_token' => $token]);
        } catch (\Throwable $e) {
            return response()->json(['status' => 'error', 'message' => $e->getMessage()], 500);
        }
    }

    public function commit(Request $request)
    {
        $request->validate(['session_token' => 'required|string|max:64']);

        try {
            $user = $this->service->commitFingerprintReplacement($request->session_token);
            $ids  = $user->activeFingerprints->pluck('fingerprint_id')->all();

            return response()->json([
                'status'          => 'ok',
                'message'         => 'Saved ' . count($ids) . ' of ' . Fingerprint::PER_USER . " fingerprints for {$user->full_name}.",
                'fingerprint_ids' => $ids,
            ]);
        } catch (\Throwable $e) {
            Log::error("Fingerprint replacement failed: {$e->getMessage()}");
            return response()->json(['status' => 'error', 'message' => $e->getMessage()], 500);
        }
    }

    public function cancel(Request $request)
    {
        $request->validate(['session_token' => 'required|string|max:64']);
        $this->service->cancel($request->session_token, 'Admin cancelled fingerprint re-enrollment');

        return response()->json(['status' => 'ok']);
    }
}
