<?php

namespace App\Http\Controllers\Faculty;

use App\Http\Controllers\Controller;
use App\Models\AccessLog;
use App\Models\Device;
use App\Services\DoorCommandService;
use App\Support\DisplayFormat;
use App\Support\DoorState;
use App\Support\RemoteUnlock;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Faculty dashboard: live status of each door and a manual (remote) unlock button.
 *
 * Faculty can only unlock - the lock relocks itself off its door limit switch, and
 * locking, device management and logs stay with the admin console. Every unlock is
 * written to the access log under the faculty member's name (with the IP it came from),
 * as 'pending' until the lock actually receives it - see RemoteUnlock.
 */
class FacultyDashboardController extends Controller
{
    public function index()
    {
        RemoteUnlock::expireStale();

        $mainControllers = Device::where('device_type', 'esp32_main')->orderBy('device_name')->get();
        $myUnlocks = $this->myUnlocks(10);

        return view('faculty.dashboard', [
            'mainControllers' => $mainControllers,
            'devices'         => $this->deviceStates($mainControllers),
            'myUnlocks'       => $myUnlocks->map(fn ($log) => $this->unlockRow($log))->all(),
            'myCaptures'      => $this->myCaptures(),
        ]);
    }

    /**
     * Status for the dashboard's poller. Deliberately narrower than the admin
     * /dashboard/status endpoint: no device IPs or other users' access.
     */
    public function status()
    {
        RemoteUnlock::expireStale();

        $mainControllers = Device::where('device_type', 'esp32_main')->orderBy('device_name')->get();
        $recent = $this->myUnlocks(10)->map(fn ($log) => $this->unlockRow($log))->all();

        return response()->json([
            'devices'     => $this->deviceStates($mainControllers),
            'last_unlock' => $recent[0] ?? null,
            'recent'      => $recent,
            'captures'    => $this->myCaptures(),
        ]);
    }

    public function unlock(Request $request, DoorCommandService $doors)
    {
        $user = Auth::user();
        $mainControllers = Device::where('device_type', 'esp32_main')->orderBy('device_name')->get();

        if ($mainControllers->isEmpty()) {
            return $this->reply($request, 'error', 'No door controller is registered yet. Ask an administrator to set one up.');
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
            return $this->reply($request, 'error', 'Select which door to unlock.');
        }

        // An offline lock would only get the unlock if it checked in within a minute -
        // and an unlock landing later, with nobody at the door, is worse than none.
        if (!$device->isOnline()) {
            return $this->reply($request, 'error', "{$device->device_name} is offline, so the unlock was not sent. Try again once it is back online.");
        }

        // An administrator's lock that hasn't reached the door yet wins over a faculty unlock
        if ($doors->pendingCommand($device) === 'lock') {
            return $this->reply($request, 'error', "An administrator just locked {$device->device_name}. Try again in a minute.");
        }

        $log = AccessLog::create([
            'user_id'               => $user->id,
            'authentication_method' => 'manual_remote',
            'access_type'           => 'entry',
            'captured_image'        => null,
            'door_status'           => RemoteUnlock::PENDING,
            'date'                  => now()->toDateString(),
            'time'                  => now()->toTimeString(),
            'device_id'             => $device->id,
            'remote_ip'             => $request->ip(),
        ]);

        $result = $doors->unlock($device, $log);

        if (empty($result['queued'])) {
            return $this->reply($request, 'success', "{$device->device_name} unlocked. It relocks automatically once the door is opened and closed again.");
        }

        return $this->reply($request, 'success', "Unlock sent to {$device->device_name}. {$doors->etaText($device)} If the lock doesn't respond within a minute, the unlock is cancelled.");
    }

    /** JSON for the page's live unlock button; a redirect with a message without JavaScript. */
    private function reply(Request $request, string $type, string $message)
    {
        if (!$request->expectsJson()) {
            return back()->with($type, $message);
        }

        return response()->json(
            ['message' => $message] + ($type === 'success' ? $this->status()->getData(true) : []),
            $type === 'success' ? 200 : 409
        );
    }

    private function myUnlocks(int $limit)
    {
        return AccessLog::with('device')
            ->where('user_id', Auth::id())
            ->where('authentication_method', 'manual_remote')
            ->orderByDesc('id')
            ->limit($limit)
            ->get();
    }

    /**
     * The door camera's latest photos of attempts made with this faculty member's own
     * credentials - never anyone else's, nor photos of people the lock didn't recognise.
     * Includes denied attempts, so they can spot someone else trying their card.
     */
    private function myCaptures(): array
    {
        return AccessLog::with('device')
            ->where('user_id', Auth::id())
            ->whereNotNull('captured_image')
            ->orderByDesc('id')
            ->limit(8)
            ->get()
            ->map(fn (AccessLog $log) => [
                'id'      => $log->id,
                'url'     => $log->captured_image_url,
                'granted' => $log->access_type !== 'denied',
                'reason'  => $log->access_type === 'denied' ? $log->denial_reason_label : null,
                'door'    => $log->device?->device_name,
                'date'    => $log->created_at?->format(DisplayFormat::DATE),
                'at'      => $log->created_at?->format(DisplayFormat::TIME),
            ])->all();
    }

    private function unlockRow(AccessLog $log): array
    {
        return [
            'id'     => $log->id,
            'door'   => $log->device?->device_name,
            'state'  => $log->door_status,
            'label'  => RemoteUnlock::label($log->door_status),
            'date'   => $log->created_at?->format(DisplayFormat::DATE),
            'at'     => $log->created_at?->format(DisplayFormat::TIME),
        ];
    }

    private function deviceStates($mainControllers): array
    {
        return $mainControllers->map(fn (Device $d) => [
            'id'          => $d->id,
            'name'        => $d->device_name,
            'status'      => $d->isOnline() ? 'online' : 'offline',
            'door_status' => DoorState::statusFor($d->id), // null = not reported yet
        ])->values()->all();
    }
}
