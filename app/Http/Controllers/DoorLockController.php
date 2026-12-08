<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\DoorLog;
use App\Models\Setting;
use App\Models\AccessLog;
use App\Models\Device;
use Illuminate\Support\Facades\Auth;
use App\Services\DoorCommandService;

class DoorLockController extends Controller
{
    public function index()
    {
        $latestDoorLog = DoorLog::latest()->first();
        $doorLogs      = DoorLog::orderBy('created_at', 'desc')->paginate(15);
        $settings      = Setting::getSettings();

        $unlocksToday = DoorLog::whereDate('created_at', today())
            ->where('status', 'unlocked')
            ->count();

        $devicesTotal = Device::count();
        $mainControllers = Device::where('device_type', 'esp32_main')->orderBy('device_name')->get();

        return view('door.index', compact(
            'latestDoorLog',
            'doorLogs',
            'settings',
            'unlocksToday',
            'devicesTotal',
            'mainControllers'
        ));
    }

    public function unlock(Request $request)
    {
        $user = Auth::user();

        $mainControllers = Device::where('device_type', 'esp32_main')->orderBy('device_name')->get();

        // With more than one main controller registered, the admin must say which door —
        // silently picking one (the old behaviour) would unlock the wrong one.
        $validated = $request->validate([
            'device_id' => $mainControllers->count() > 1
                ? 'required|exists:devices,id'
                : 'nullable|exists:devices,id',
        ]);

        $device = $mainControllers->count() === 1
            ? $mainControllers->first()
            : $mainControllers->firstWhere('id', (int) ($validated['device_id'] ?? 0));

        if ($mainControllers->isNotEmpty() && !$device) {
            return back()->with('error', 'Select which registered device to unlock.');
        }

        // Record the admin-initiated remote unlock action
        DoorLog::create([
            'status'    => 'unlocked',
            'opened_at' => now(),
            'closed_at' => null,
            'locked_at' => null,
            'remarks'   => $device
                ? "Remote unlock requested by Admin {$user->name} ({$device->device_name})"
                : "Remote unlock requested by Admin {$user->name}",
        ]);

        AccessLog::create([
            'user_id'               => $user->id,
            'authentication_method' => 'manual_remote',
            'access_type'           => 'entry',
            'captured_image'        => null,
            'door_status'           => 'unlocked',
            'date'                  => now()->toDateString(),
            'time'                  => now()->toTimeString(),
            'device_id'             => $device?->id,
        ]);

        // Signal the physical ESP32 hardware to fire the solenoid.
        // The ESP32 main controller runs a tiny HTTP server on port 8080.
        $signalResult = app(DoorCommandService::class)->unlock($device);

        if ($signalResult['success'] && empty($signalResult['queued'])) {
            return back()->with('success', 'Door unlocked remotely. It relocks automatically once the door is opened and closed again.');
        }
        if ($signalResult['success']) {
            // Not confirmed yet - the lock picks it up on its next check-in
            return back()->with('success', 'Unlock sent. The lock picks it up on its next check-in (within ~30s); the status updates when it does.');
        }

        // Still logged — but warn the admin the hardware may not have responded
        return back()->with('warning', "Unlock logged, but could not reach the ESP32 hardware: {$signalResult['error']}. Verify the device is online.");
    }

    public function lock(Request $request)
    {
        $user = Auth::user();

        $mainControllers = Device::where('device_type', 'esp32_main')->orderBy('device_name')->get();

        $validated = $request->validate([
            'device_id' => $mainControllers->count() > 1
                ? 'required|exists:devices,id'
                : 'nullable|exists:devices,id',
        ]);

        $device = $mainControllers->count() === 1
            ? $mainControllers->first()
            : $mainControllers->firstWhere('id', (int) ($validated['device_id'] ?? 0));

        if ($mainControllers->isNotEmpty() && !$device) {
            return back()->with('error', 'Select which registered device to lock.');
        }

        DoorLog::create([
            'status'    => 'locked',
            'opened_at' => null,
            'closed_at' => null,
            'locked_at' => now(),
            'remarks'   => $device
                ? "Remote lock requested by Admin {$user->name} ({$device->device_name})"
                : "Remote lock requested by Admin {$user->name}",
        ]);

        $signalResult = app(DoorCommandService::class)->lock($device);

        if ($signalResult['success'] && empty($signalResult['queued'])) {
            return back()->with('success', 'Door locked remotely.');
        }
        if ($signalResult['success']) {
            return back()->with('success', 'Lock sent. The lock picks it up on its next check-in (within ~30s); the status updates when it does.');
        }

        return back()->with('warning', "Lock logged, but could not reach the ESP32 hardware: {$signalResult['error']}. Verify the device is online.");
    }
}
