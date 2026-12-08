<?php

namespace App\Http\Controllers\Faculty;

use App\Http\Controllers\Controller;
use App\Models\AccessLog;
use App\Models\Device;
use App\Models\DoorLog;
use App\Services\DoorCommandService;
use App\Support\DoorState;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Faculty dashboard: live door status and a manual (remote) unlock button.
 *
 * Faculty can only unlock - the lock relocks itself off its door limit switch, and
 * locking, device management and logs stay with the admin console. Every unlock is
 * written to the door and access logs under the faculty member's name.
 */
class FacultyDashboardController extends Controller
{
    public function index()
    {
        $user = Auth::user();
        $mainControllers = Device::where('device_type', 'esp32_main')->orderBy('device_name')->get();

        $myUnlocks = AccessLog::with('device')
            ->where('user_id', $user->id)
            ->where('authentication_method', 'manual_remote')
            ->orderByDesc('created_at')
            ->limit(10)
            ->get();

        return view('faculty.dashboard', [
            'mainControllers' => $mainControllers,
            'myUnlocks'       => $myUnlocks,
            'doorStatus'      => DoorState::current(),
            'doorLive'        => $mainControllers->contains(fn (Device $d) => $d->isOnline()),
        ]);
    }

    /**
     * Door status for the dashboard's poller. Deliberately narrower than the admin
     * /dashboard/status endpoint: no device IPs or other users' access.
     */
    public function status()
    {
        $mainControllers = Device::where('device_type', 'esp32_main')->get();

        return response()->json([
            'door_status' => DoorState::current(),
            'door_live'   => $mainControllers->contains(fn (Device $d) => $d->isOnline()),
            'devices'     => $mainControllers->map(fn (Device $d) => [
                'id'     => $d->id,
                'name'   => $d->device_name,
                'status' => $d->isOnline() ? 'online' : 'offline',
            ])->values(),
        ]);
    }

    public function unlock(Request $request, DoorCommandService $doors)
    {
        $user = Auth::user();
        $mainControllers = Device::where('device_type', 'esp32_main')->orderBy('device_name')->get();

        if ($mainControllers->isEmpty()) {
            return back()->with('error', 'No door controller is registered yet. Ask an administrator to set one up.');
        }

        // With more than one door, faculty must say which one - never guess.
        $validated = $request->validate([
            'device_id' => $mainControllers->count() > 1
                ? 'required|integer|exists:devices,id'
                : 'nullable|integer|exists:devices,id',
        ]);

        $device = $mainControllers->count() === 1
            ? $mainControllers->first()
            : $mainControllers->firstWhere('id', (int) ($validated['device_id'] ?? 0));

        if (!$device) {
            return back()->with('error', 'Select which door to unlock.');
        }

        DoorLog::create([
            'status'    => 'unlocked',
            'opened_at' => now(),
            'closed_at' => null,
            'locked_at' => null,
            'remarks'   => "Manual unlock requested by Faculty {$user->name} ({$device->device_name})",
        ]);

        AccessLog::create([
            'user_id'               => $user->id,
            'authentication_method' => 'manual_remote',
            'access_type'           => 'entry',
            'captured_image'        => null,
            'door_status'           => 'unlocked',
            'date'                  => now()->toDateString(),
            'time'                  => now()->toTimeString(),
            'device_id'             => $device->id,
        ]);

        $result = $doors->unlock($device);

        if ($result['success'] && empty($result['queued'])) {
            return back()->with('success', "{$device->device_name} unlocked. It relocks automatically once the door is opened and closed again.");
        }
        if ($result['success']) {
            return back()->with('success', 'Unlock sent. The lock picks it up on its next check-in (within ~30s).');
        }

        return back()->with('warning', "Unlock logged, but the lock could not be reached: {$result['error']}.");
    }
}
