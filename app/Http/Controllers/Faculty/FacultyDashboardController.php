<?php

namespace App\Http\Controllers\Faculty;

use App\Http\Controllers\Controller;
use App\Models\AccessLog;
use App\Models\Device;
use App\Models\Fingerprint;
use App\Services\DoorCommandService;
use App\Support\DisplayFormat;
use App\Support\DoorState;
use App\Support\RemoteUnlock;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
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

        return view('faculty.dashboard', [
            'mainControllers' => $mainControllers,
            'devices'         => $this->deviceStates($mainControllers),
            'lastUnlock'      => $this->myLastRemoteUnlock(),
        ]);
    }

    /** Their latest unlocks. The page asks for the same address as JSON to stay current. */
    public function unlocks(Request $request)
    {
        RemoteUnlock::expireStale();

        return $this->feed($request, 'faculty.unlocks', $this->myRecent());
    }

    /** Door camera photos of their own attempts, kept current the same way. */
    public function camera(Request $request)
    {
        return $this->feed($request, 'faculty.camera', $this->myCaptures());
    }

    public function enrollment()
    {
        return view('faculty.enrollment', ['enrollment' => $this->myEnrollment()]);
    }

    private function feed(Request $request, string $view, array $items)
    {
        return $request->expectsJson() ? response()->json(['items' => $items]) : view($view, ['items' => $items]);
    }

    /**
     * Status for the dashboard's poller. Deliberately narrower than the admin
     * /dashboard/status endpoint: no device IPs or other users' access.
     */
    public function status()
    {
        RemoteUnlock::expireStale();

        $mainControllers = Device::where('device_type', 'esp32_main')->orderBy('device_name')->get();

        return response()->json([
            'devices'     => $this->deviceStates($mainControllers),
            'last_unlock' => $this->myLastRemoteUnlock(),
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

    /** Their latest unlocks: from this page and with their credentials at the door. */
    private function myRecent(): array
    {
        return AccessLog::with('device')
            ->where('user_id', Auth::id())
            // By when it happened: an unlock made while the lock was offline is logged later
            ->orderByDesc('date')->orderByDesc('time')->orderByDesc('id')
            ->limit(20)
            ->get()
            ->map(fn (AccessLog $log) => $this->unlockRow($log))
            ->all();
    }

    /** What the live unlock button follows - never an entry made at the door itself. */
    private function myLastRemoteUnlock(): ?array
    {
        $log = AccessLog::with('device')
            ->where('user_id', Auth::id())
            ->where('authentication_method', 'manual_remote')
            ->orderByDesc('id')
            ->first();

        return $log ? $this->unlockRow($log) : null;
    }

    /**
     * What this faculty member can use at the door. The card number is shortened: a card
     * can be copied from its full number, and a bypass card opens the door on its own.
     */
    private function myEnrollment(): array
    {
        $user   = Auth::user()->load(['activeRfidCard', 'activeFingerprints', 'activePin']);
        $card   = $user->activeRfidCard;
        $prints = $user->activeFingerprints;
        $date   = fn ($at) => $at ? Carbon::parse($at)->format(DisplayFormat::DATE) : null;

        $items = [
            ['name' => 'RFID card', 'icon' => 'fa-id-card', 'enrolled' => (bool) $card,
                'detail' => $card ? 'Ends in ' . substr($card->card_uid, -5) : null,
                'since'  => $date($card?->assigned_at)],
            ['name' => 'Fingerprints', 'icon' => 'fa-fingerprint', 'enrolled' => $prints->isNotEmpty(),
                'detail' => $prints->isNotEmpty() ? $prints->count() . ' of ' . Fingerprint::PER_USER . ' fingers' : null,
                'since'  => $date($prints->max('registered_at'))],
            ['name' => 'PIN', 'icon' => 'fa-calculator', 'enrolled' => (bool) $user->activePin,
                'detail' => $user->activePin ? 'Set' : null,
                'since'  => $date($user->activePin?->assigned_at)],
        ];
        $missing = collect($items)->where('enrolled', false)->pluck('name')->all();

        return [
            'items'    => $items,
            'bypass'   => (bool) $card?->bypass_mfa,
            'can_open' => !$missing || $card?->bypass_mfa,
            'message'  => match (true) {
                (bool) $card?->bypass_mfa => 'Your card opens the door on its own. Keep it safe, and tell an administrator right away if you lose it.',
                !$missing                 => 'To open the door, use your card, a fingerprint and your PIN together.',
                default                   => 'You can\'t open the door at the lock yet. Missing: ' . implode(', ', $missing) . '. Ask an administrator to enroll you. You can still unlock it from the dashboard.',
            },
        ];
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
            ->limit(12)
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
        $denied = $log->access_type === 'denied';

        return [
            'id'     => $log->id,
            'door'   => $log->device?->device_name,
            'how'    => AccessLog::METHODS[$log->authentication_method][0] ?? 'At the door',
            'state'  => $denied ? 'denied' : $log->door_status,
            'label'  => $denied ? 'Denied' : RemoteUnlock::label($log->door_status),
            'reason' => $denied ? $log->denial_reason_label : null,
            'date'   => $log->date_label,
            'at'     => $log->time_label,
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
