<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\User;
use App\Models\RfidCard;
use App\Models\Fingerprint;
use App\Models\AccessPin;
use App\Models\AccessLog;
use App\Models\DoorLog;
use App\Models\Setting;
use App\Models\Device;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use App\Services\SupabaseStorageService;
use App\Services\DoorCommandService;
use App\Support\DoorState;

class HardwareApiController extends Controller
{
    /**
     * GET /api/settings
     * Retrieve hardware config for ESP32 devices
     */
    public function getSettings()
    {
        $settings = Setting::getSettings();

        return response()->json([
            'status' => 'success',
            'data' => [
                'door_unlock_duration' => $settings->door_unlock_duration,
                'auto_lock' => (bool)$settings->auto_lock,
                'camera_enabled' => (bool)$settings->camera_enabled,
                'capture_entry' => (bool)$settings->capture_entry,
                'buzzer_enabled' => (bool)$settings->buzzer_enabled,
                'lab_name' => $settings->lab_name,
            ]
        ]);
    }

    /**
     * POST /api/access
     * ESP32 sends RFID uid or Fingerprint ID for authentication.
     *
     * Every rejected attempt - including ones the ESP32 decides locally (auth_method
     * "local_reject", e.g. a fingerprint with no matching template on the sensor) - is
     * written to access_logs as 'denied' with a denial_reason and hands back an
     * access_log_id + camera_ip so the ESP32-CAM can photograph the attempt. There is
     * no lockout: every attempt is checked, however many failed before it.
     */
    public function processAccess(Request $request)
    {
        $validated = $request->validate([
            'auth_method'    => 'required|string',
            'access_type'    => 'nullable|string',
            'card_uid'       => 'nullable|string',
            'fingerprint_id' => 'nullable|integer',
            'pin_code'       => 'nullable|string',
            'device_id'      => 'nullable|integer',
            'denial_reason'  => 'nullable|string|in:' . implode(',', AccessLog::DEVICE_DENIAL_REASONS),
        ]);

        $deviceId = $validated['device_id'] ?? null;

        // Update device heartbeat whenever hardware checks in
        if ($deviceId) {
            $this->touchDevice($deviceId);
        }

        // Current LAN IP of the ESP32-CAM (from its own heartbeat), handed back to the main
        // controller so it can trigger a capture with a direct Wi-Fi call instead of relying
        // on a physical UART wire between the two boards.
        // Only a camera that's actually online: a stale IP makes the lock wait out a
        // connect timeout before it unlocks, with the person standing at the door.
        $cameraIp = Device::where('device_type', 'esp32_cam')
            ->whereNotNull('ip_address')
            ->where('last_seen', '>', now()->subSeconds(Device::ONLINE_THRESHOLD_SECONDS))
            ->orderByDesc('last_seen')
            ->value('ip_address');

        $settings     = Setting::getSettings();
        $user         = null;
        $denialReason = null;
        $authMethod   = $validated['auth_method'];
        $cardUid      = !empty($validated['card_uid']) ? RfidCard::normalizeUid($validated['card_uid']) : null;
        $fpId         = !empty($validated['fingerprint_id']) ? (int) $validated['fingerprint_id'] : null;
        $pinCode      = !empty($validated['pin_code']) ? $validated['pin_code'] : null;

        // 1. Triple Multi-Factor Authentication: RFID + Fingerprint + PIN required
        if (in_array($authMethod, ['multi_factor', 'triple_auth', 'all_three', 'rfid_fingerprint_pin'], true)) {
            $authMethod = 'multi_factor';

            if (!$cardUid || !$fpId || !$pinCode) {
                $denialReason = 'missing_factors';
            } else {
                $rfid = RfidCard::with('user')->where('card_uid', $cardUid)->where('status', 'active')->first();
                $fp   = Fingerprint::where('fingerprint_id', $fpId)->where('status', 'active')->first();

                // Attribute the attempt to the card's owner (if any) so a stolen/borrowed
                // card shows up against the right person in the audit trail.
                $user = $rfid?->user;

                if (!$user) {
                    $denialReason = 'rfid_not_recognized';
                } elseif (!$fp) {
                    $denialReason = 'fingerprint_not_recognized';
                } elseif ($fp->user_id !== $rfid->user_id) {
                    $denialReason = 'credential_mismatch';
                } elseif (!$this->pinMatchesUser($pinCode, $rfid->user_id)) {
                    $denialReason = 'pin_incorrect';
                } elseif ($user->status !== 'active') {
                    $denialReason = 'user_inactive';
                }
            }
        } elseif ($authMethod === 'rfid_bypass') {
            // Admin-designated bypass card (RFID Cards page): a tap alone unlocks, no
            // fingerprint or PIN. Only an active card flagged bypass_mfa, assigned to an
            // active user, qualifies - any other card is denied, so the device can't use
            // this path to skip the factors for an ordinary card.
            $rfid = $cardUid ? RfidCard::with('user')->where('card_uid', $cardUid)->where('status', 'active')->first() : null;
            $user = $rfid?->user;

            if (!$user) {
                $denialReason = 'rfid_not_recognized';
            } elseif (!$rfid->bypass_mfa) {
                $denialReason = 'bypass_not_authorized';
            } elseif ($user->status !== 'active') {
                $denialReason = 'user_inactive';
            }
        } elseif ($authMethod === 'local_reject') {
            // The ESP32 already rejected this on-device (nothing it could send us to verify)
            // - record it and let the camera capture it.
            $denialReason = $validated['denial_reason'] ?? 'fingerprint_not_recognized';
            if ($cardUid) {
                $user = RfidCard::with('user')->where('card_uid', $cardUid)->where('status', 'active')->first()?->user;
            }
        } else {
            // Anything else - including the retired single/two-factor methods (rfid,
            // fingerprint, pin, rfid_fingerprint) - is denied. Those used to grant on fewer
            // than three factors, which let a device token skip fingerprint + PIN for ANY
            // active card and made the admin bypass flag (above) meaningless. The only
            // grants are the full combo or an admin-flagged bypass card.
            $denialReason = 'missing_factors';
            if ($cardUid) {
                $user = RfidCard::with('user')->where('card_uid', $cardUid)->where('status', 'active')->first()?->user;
            }
        }

        if ($denialReason === null) {
            $log = AccessLog::create([
                'user_id'               => $user->id,
                'authentication_method' => $authMethod,
                'access_type'           => 'entry',
                'captured_image'        => null,
                'door_status'           => 'unlocked',
                'date'                  => now()->toDateString(),
                'time'                  => now()->toTimeString(),
                'device_id'             => $deviceId,
            ]);

            // The lock unlocks on this 'granted' - reflect it before its next report
            DoorState::markUnlocked($deviceId);

            // Create an unlocked door log; the actual close/lock timestamps will be
            // updated by door-status events (via /api/door-status), not guessed.
            DoorLog::create([
                'status'    => 'unlocked',
                'opened_at' => now(),
                'closed_at' => null,
                'locked_at' => null,
                'remarks'   => $authMethod === 'rfid_bypass'
                    ? "ESP32 API: BYPASS card access for {$user->full_name} (RFID only - fingerprint + PIN skipped by admin authorization)"
                    : "ESP32 API: Verified {$authMethod} access for {$user->full_name}",
            ]);

            return response()->json([
                'status'         => 'granted',
                'message'        => 'Access Granted',
                'user'           => [
                    'id'   => $user->id,
                    'name' => $user->full_name,
                    'role' => $user->role,
                ],
                'unlock_duration' => $settings->door_unlock_duration,
                'access_log_id'  => $log->id,
                'camera_ip'      => $cameraIp,
            ]);
        }

        $log         = $this->logDeniedAttempt($user, $denialReason, $deviceId);
        $reasonLabel = AccessLog::DENIAL_REASONS[$denialReason] ?? $denialReason;

        DoorLog::create([
            'status'    => 'locked',
            'opened_at' => null,
            'closed_at' => null,
            'locked_at' => now(),
            'remarks'   => "ESP32 API: ACCESS DENIED - {$reasonLabel} via {$authMethod}",
        ]);

        return response()->json([
            'status'        => 'denied',
            'message'       => "Access Denied: {$reasonLabel}",
            'reason'        => $denialReason,
            'access_log_id' => $log->id,
            'camera_ip'     => $cameraIp,
        ], 403);
    }

    /**
     * POST /api/access/offline-log
     * Backfills an access event decided on-device while the server was unreachable:
     * either a denied attempt (denial_reason set), or a door unlock the ESP32 main
     * controller already granted locally
     * (matched against its cached RFID+fingerprint+PIN combo) while the server was
     * unreachable. The access decision was already made on-device at the same security
     * bar as the online path - this endpoint only records it so it appears on the
     * dashboard; it never re-authorizes. No image: the capture window is real-time only,
     * and by the time this backfills there's no one left at the door to photograph.
     */
    public function logOfflineAccess(Request $request)
    {
        $validated = $request->validate([
            'device_id'      => 'required|integer',
            // Grants carry the user the device matched; denials have none
            'user_id'        => 'required_without:denial_reason|nullable|integer|exists:users,id',
            'card_uid'       => 'nullable|string',
            'fingerprint_id' => 'nullable|integer',
            'occurred_at'    => 'nullable|integer',
            'denial_reason'  => 'nullable|string|in:' . implode(',', AccessLog::OFFLINE_DENIAL_REASONS),
            // How an offline grant was decided: the full combo (default) or a bypass card
            'auth_method'    => 'nullable|string|in:multi_factor,rfid_bypass',
        ]);

        // A bypass backfill must name the card that was tapped, and that card must belong
        // to the user it claims - otherwise a device token could write "bypass" entries for
        // anyone into the audit trail. Dropped with a 422 (the lock discards rejected queue
        // entries). The card may legitimately have been revoked between the offline tap
        // and this backfill (the lock was offline and missed the sync), so a card that is
        // the user's but no longer an active bypass card is still recorded, flagged.
        $bypassFlag = null;
        if (empty($validated['denial_reason']) && ($validated['auth_method'] ?? null) === 'rfid_bypass') {
            $bypassCard = !empty($validated['card_uid'])
                ? RfidCard::where('card_uid', RfidCard::normalizeUid($validated['card_uid']))->first()
                : null;

            if (!$bypassCard || $bypassCard->user_id !== (int) $validated['user_id']) {
                Log::warning('Rejected offline bypass backfill: card does not belong to the claimed user', [
                    'device_id' => $validated['device_id'],
                    'user_id'   => $validated['user_id'],
                    'card_uid'  => $validated['card_uid'] ?? null,
                ]);

                return response()->json([
                    'status'  => 'error',
                    'message' => 'Offline bypass event rejected: card does not belong to this user.',
                ], 422);
            }

            if (!$bypassCard->bypass_mfa || $bypassCard->status !== 'active') {
                $bypassFlag = ' [WARNING: card was no longer an authorized bypass card when this synced - revoked while the lock was offline?]';
                Log::warning('Offline bypass backfill for a card that is no longer an authorized bypass card', [
                    'device_id' => $validated['device_id'],
                    'user_id'   => $validated['user_id'],
                    'card_uid'  => $bypassCard->card_uid,
                ]);
            }
        }

        $user = !empty($validated['user_id']) ? User::find($validated['user_id']) : null;

        $this->touchDevice($validated['device_id']);

        // When the door actually opened, not when the backfill arrived - which can be
        // hours later.
        $occurredAt = $this->deviceTime($validated['occurred_at'] ?? null);

        // Failed attempts made while the server was unreachable - recorded so an outage
        // doesn't hide what happened at the door. Attributed to the card's owner, if any,
        // as the online path does.
        if (!empty($validated['denial_reason'])) {
            if (!$user && !empty($validated['card_uid'])) {
                $user = RfidCard::with('user')->where('card_uid', RfidCard::normalizeUid($validated['card_uid']))->first()?->user;
            }

            $log = AccessLog::create([
                'user_id'               => $user?->id,
                'authentication_method' => 'unauthorized',
                'access_type'           => 'denied',
                'denial_reason'         => $validated['denial_reason'],
                'captured_image'        => null,
                'door_status'           => 'locked',
                'date'                  => $occurredAt->toDateString(),
                'time'                  => $occurredAt->toTimeString(),
                'device_id'             => $validated['device_id'],
            ]);
            Cache::forget('trilock_dashboard_status');

            return response()->json([
                'status'        => 'success',
                'message'       => 'Offline denied attempt logged',
                'access_log_id' => $log->id,
            ]);
        }

        $isBypass = ($validated['auth_method'] ?? null) === 'rfid_bypass';

        $log = AccessLog::create([
            'user_id'               => $user->id,
            'authentication_method' => $isBypass ? 'rfid_bypass_offline' : 'multi_factor_offline',
            'access_type'           => 'entry',
            'captured_image'        => null,
            'door_status'           => 'unlocked',
            'date'                  => $occurredAt->toDateString(),
            'time'                  => $occurredAt->toTimeString(),
            'device_id'             => $validated['device_id'],
        ]);

        DoorLog::create([
            'status'    => 'unlocked',
            'opened_at' => $occurredAt,
            'closed_at' => null,
            'locked_at' => null,
            'remarks'   => "ESP32 API: Backfilled OFFLINE " . ($isBypass ? 'BYPASS card' : 'multi_factor') . " access for {$user->full_name} " .
                            "(granted on-device from cached credentials while server was unreachable; no photo captured)" .
                            ($bypassFlag ?? ''),
        ]);

        return response()->json([
            'status'        => 'success',
            'message'       => 'Offline access event logged',
            'access_log_id' => $log->id,
        ]);
    }

    /**
     * POST /api/upload-image
     * ESP32-CAM uploads captured image JPG file
     */
    public function uploadImage(Request $request, SupabaseStorageService $supabaseStorage)
    {
        $request->validate([
            'image'         => 'required|image|mimes:jpeg,jpg,png|max:5120',
            'access_log_id' => 'nullable|integer',
            'device_id'     => 'nullable|integer',
        ]);

        $imageFile = $request->file('image');
        $path = $supabaseStorage->upload($imageFile);

        // Prefer the device_id the ESP32-CAM sent explicitly (same pattern as every other
        // hardware endpoint); fall back to a per-device token match if the CAM didn't send one.
        $deviceId = $request->input('device_id');
        if (!$deviceId) {
            $device = $request->attributes->get('authenticated_device');
            $deviceId = $device ? $device->id : null;
        }
        // No IP here: $request->ip() is the camera's public/NAT (or proxy) address, and
        // overwriting the LAN IP from its heartbeat would hand the main controller an
        // unreachable camera_ip - every capture after the first would silently fail.
        if ($deviceId) {
            $this->touchDevice($deviceId);
        }

        $logId = $request->input('access_log_id');
        $log = null;

        if (!empty($logId)) {
            $log = AccessLog::find($logId);
            // Attach only to a log that has no photo yet - never overwrite the evidence
            // already recorded against an access event.
            if ($log && empty($log->captured_image)) {
                $log->update(['captured_image' => $path]);
            } else {
                $log = null;
            }
        }

        // If no access log was linked (or access_log_id was 0/unmatched), create a standalone capture log
        // so the photo immediately appears in Camera Monitoring (/camera), Access Logs (/logs), and Dashboard
        if (!$log) {
            $log = AccessLog::create([
                'user_id'               => null,
                'authentication_method' => 'unauthorized',
                'access_type'           => 'denied',
                'denial_reason'         => 'unidentified_capture',
                'captured_image'        => $path,
                'door_status'           => 'locked',
                'date'                  => now()->toDateString(),
                'time'                  => now()->toTimeString(),
                'device_id'             => $deviceId,
            ]);
        }

        return response()->json([
            'status'        => 'success',
            'message'       => 'Image uploaded successfully',
            'image_path'    => $path,
            'access_log_id' => $log->id,
        ]);
    }

    /**
     * POST /api/door-status
     * ESP32 reports door status changes (locked, unlocked, opened, closed, left_open)
     */
    public function updateDoorStatus(Request $request)
    {
        // Was 'in:opened,closed' only - silently 422'd both 'locked' (solenoid
        // re-engaging, see ESP32 lockDoor()) and 'left_open' (ajar alarm, see
        // checkDoorAjar()) despite this endpoint's own docblock promising all five.
        $validated = $request->validate([
            'status'    => 'required|string|in:opened,closed,locked,left_open',
            'remarks'   => 'nullable|string',
            'device_id' => 'nullable|integer',
            'occurred_at'  => 'nullable|integer',
            'open_seconds' => 'nullable|integer|min:0',
            ...self::DOOR_SNAPSHOT_RULES,
        ]);

        // Update device heartbeat on every sensor event
        $deviceId = $validated['device_id'] ?? null;
        if ($deviceId) {
            $this->touchDevice($deviceId);

            // Live state: apply the event, then the device's full snapshot if it sent one
            DoorState::applyEvent($deviceId, $validated['status']);
            $this->recordDoorSnapshot($deviceId, $validated);
        }

        // The device's own clock for the event - a 'locked' report can arrive several
        // seconds after the relock, queued behind the 'closed' report.
        $at      = $this->deviceTime($validated['occurred_at'] ?? null);
        $status  = $validated['status'];
        $remarks = $validated['remarks'] ?? "ESP32 door status event: {$status}";

        // A close carries how long the door stood open, so its row holds the whole
        // open -> close cycle.
        $openedAt = $status === 'opened' ? $at : null;
        if ($status === 'closed' && isset($validated['open_seconds'])) {
            $openedAt = $at->copy()->subSeconds($validated['open_seconds']);
            $remarks .= " (open {$validated['open_seconds']}s)";
        }

        $doorLog = DoorLog::create([
            'status'    => $status,
            'opened_at' => $openedAt,
            'closed_at' => $status === 'closed' ? $at : null,
            'locked_at' => $status === 'locked' ? $at : null,
            'remarks'   => $remarks,
        ]);

        return response()->json([
            'status'      => 'success',
            'message'     => 'Door status logged',
            'door_log_id' => $doorLog->id,
        ]);
    }

    /**
     * POST /api/heartbeat
     * ESP32 sends a keep-alive ping every 30 seconds
     */
    public function heartbeat(Request $request)
    {
        $validated = $request->validate([
            'device_id'  => 'required|integer',
            'ip_address' => 'nullable|string|max:45',
            ...self::DOOR_SNAPSHOT_RULES,
        ]);

        $device = $this->touchDevice($validated['device_id'], $validated['ip_address'] ?? null);

        // Periodic snapshot - corrects anything a lost door event left wrong
        $this->recordDoorSnapshot($validated['device_id'], $validated);

        // Keyed per device — a global key would let any device's heartbeat consume a
        // command meant for a different door once more than one controller is registered.
        // Door commands (lock/unlock) take priority; a queued credential sync waits for
        // the next heartbeat rather than being overwritten by (or overwriting) one.
        $pendingCmd = Cache::pull("trilock_pending_command_{$validated['device_id']}")
            ?? Cache::pull("trilock_pending_sync_{$validated['device_id']}");

        // Handing over a door command - show its effect now, not on the next heartbeat
        match ($pendingCmd['command'] ?? null) {
            'unlock' => DoorState::markUnlocked($validated['device_id']),
            'lock'   => DoorState::markLocked($validated['device_id']),
            default  => null,
        };

        // The lock now has the remote unlock - only now does the access log call it done
        if (($pendingCmd['command'] ?? null) === 'unlock' && !empty($pendingCmd['access_log_id'])) {
            \App\Support\RemoteUnlock::markDelivered($pendingCmd['access_log_id'], $device, 'heartbeat');
        }

        return response()->json([
            'status'                  => 'ok',
            'device'                  => $device ? $device->device_name : null,
            'pending_command'         => $pendingCmd['command'] ?? null,
            'command_id'              => $pendingCmd['id'] ?? null,
            'duration'                => $pendingCmd['duration'] ?? null,
            'deleted_fingerprint_ids' => $pendingCmd['deleted_fingerprint_ids'] ?? [],
            // The lock only polls /api/esp32/enroll/poll while this is true. Each poll is a
            // fresh HTTPS request (~1.5-2s on the ESP32) that blocks its scan loop, and
            // polling every 3s around the clock left it unable to see a card tap, keypress
            // or finger most of the time.
            'enrollment_active'       => Cache::has("active_enrollment_token_{$validated['device_id']}"),
            'time'                    => now()->toDateTimeString(),
        ]);
    }

    /**
     * GET /api/commands/wait
     * The lock keeps this open around the clock so a lock/unlock reaches it in about a
     * second instead of at its next 30s heartbeat. Answers as soon as a command is queued,
     * or with none after `wait` seconds. The command stays queued until the lock confirms it
     * by passing its id as `ack` on the next call: a reply lost on the way is sent again,
     * and the log only says "unlocked" once the lock really did it.
     */
    public function waitForCommand(Request $request)
    {
        $validated = $request->validate([
            'device_id' => 'required|integer',
            'ack'       => 'nullable|string|max:40',
            'wait'      => 'nullable|integer|min:0|max:25',
        ]);
        $device = $this->touchDevice($validated['device_id']);
        if (!$device) {
            return response()->json(['status' => 'error', 'message' => 'Unknown device.'], 404);
        }

        $key  = DoorCommandService::key($device->id);
        $wait = $validated['wait'] ?? 20;
        DoorCommandService::markWaiting($device->id, $wait + 5);

        $command = Cache::get($key);
        if ($command && !empty($validated['ack']) && ($command['id'] ?? null) === $validated['ack']) {
            Cache::forget($key);
            if ($command['command'] === 'unlock') {
                DoorState::markUnlocked($device->id);
                \App\Support\RemoteUnlock::markDelivered($command['access_log_id'] ?? null, $device, 'live');
            } else {
                DoorState::markLocked($device->id);
            }
            $command = null;
        }

        for ($waited = 0; !$command && $waited < $wait; $waited++) {
            sleep(1);
            $command = Cache::get($key);
        }

        return response()->json([
            'status'     => 'ok',
            'command'    => $command['command'] ?? null,
            'command_id' => $command['id'] ?? null,
        ]);
    }

    /**
     * GET /api/offline-sync
     * Periodically pulled by the ESP32 and cached to local flash (LittleFS) so it can
     * still verify a full RFID+fingerprint+PIN combo when the server is unreachable.
     * Only users with all three credentials active are included — offline mode still
     * requires all three factors, so a partial record could never match anyway.
     * Each entry lists all of the user's active fingerprint slots in fingerprint_ids (two
     * fingers per user - either one matches); fingerprint_id is the first of them, kept for
     * firmware that predates two-finger enrollment.
     * Also returns active_fingerprint_ids (every fingerprint ID registered in the DB,
     * regardless of status) so the ESP32 can purge templates that were deleted.
     */
    public function offlineSync()
    {
        $entries = User::where('status', 'active')
            ->with(['activeRfidCard', 'activeFingerprints', 'activePin'])
            ->get()
            ->filter(fn ($user) => $user->activeRfidCard && $user->activeFingerprints->isNotEmpty() && $user->activePin?->offline_hash)
            ->map(fn ($user) => [
                'user_id'          => $user->id,
                'card_uid'         => $user->activeRfidCard->card_uid,
                'fingerprint_id'   => $user->activeFingerprints->first()->fingerprint_id,
                'fingerprint_ids'  => $user->activeFingerprints->pluck('fingerprint_id')->values()->all(),
                'pin_offline_hash' => $user->activePin->offline_hash,
            ])
            ->values();

        // The ESP32 deletes every sensor template NOT in this list, so it must hold every
        // fingerprint that still exists in the DB - disabled ones and inactive users'
        // included. Access is gated by status (server-side and via "data" above), not by
        // the template's presence. Excluding them used to wipe the template on disable,
        // so re-enabling silently didn't work and the freed slot was reused by the next
        // enrollment, whose commit then failed on the still-existing row.
        $activeFingerprintIds = Fingerprint::pluck('fingerprint_id')->all();

        // Bypass cards (RFID tap alone unlocks) - the lock checks a tapped card against
        // this list to decide whether to skip fingerprint + PIN, online and offline.
        // Same bar as processAccess()'s rfid_bypass: active card, active owner.
        $bypassCards = RfidCard::where('bypass_mfa', true)
            ->where('status', 'active')
            ->whereHas('user', fn ($q) => $q->where('status', 'active'))
            ->get(['card_uid', 'user_id'])
            ->map(fn ($card) => ['card_uid' => $card->card_uid, 'user_id' => $card->user_id])
            ->values();

        return response()->json([
            'status'                 => 'success',
            'synced_at'              => now()->toIso8601String(),
            'active_fingerprint_ids' => $activeFingerprintIds,
            'bypass_cards'           => $bypassCards,
            'data'                   => $entries,
        ]);
    }

    /**
     * GET /api/status
     * Lightweight JSON endpoint polled by the dashboard.
     * Cached for 3 seconds to ensure low latency and zero DB hammering during frequent polling.
     */
    public function getStatus()
    {
        $data = Cache::remember('trilock_dashboard_status', 3, function () {
            $latestDoorLog = DoorLog::latest('id')->first();
            $devices = Device::select('id', 'device_name', 'device_type', 'ip_address', 'status', 'last_seen')
                ->get()
                ->map(function ($device) {
                    $isOnline = $device->isOnline();

                    return [
                        'id'          => $device->id,
                        'name'        => $device->device_name,
                        'type'        => $device->device_type,
                        'ip_address'  => $device->ip_address,
                        'status'      => $isOnline ? 'online' : 'offline',
                        'last_seen'   => $device->last_seen,
                    ];
                });

            $recentLog = AccessLog::with('user')
                ->orderBy('created_at', 'desc')
                ->first();

            // Door state only comes from the main controller - while it's offline the latest
            // door log is just the last thing it reported, not the door's real state.
            $doorLive = $devices->where('type', 'esp32_main')->contains('status', 'online');

            return [
                'door_status'    => DoorState::current(),
                'door_live'      => $doorLive,
                'door_updated'   => $latestDoorLog ? $latestDoorLog->updated_at : null,
                'devices'        => $devices,
                'last_access'    => $recentLog ? [
                    'user'        => $recentLog->user ? $recentLog->user->full_name : 'Unauthorized',
                    'access_type' => $recentLog->access_type,
                    'time'        => $recentLog->time,
                ] : null,
            ];
        });

        return response()->json(array_merge($data, [
            'server_time' => now()->toDateTimeString(),
        ]));
    }

    // -------------------------------------------------------------------------------------
    // Internal Helpers
    // -------------------------------------------------------------------------------------

    /**
     * Live door snapshot the main controller sends with door events and heartbeats
     * (see App\Support\DoorState). All optional - older firmware omits them.
     */
    private const DOOR_SNAPSHOT_RULES = [
        'door_closed' => 'nullable|boolean',
        'lock'        => 'nullable|string|in:locked,unlocked',
        'ajar_alarm'  => 'nullable|boolean',
    ];

    /**
     * An event time from the device's NTP clock (Unix epoch). Falls back to now if the
     * device had no valid time yet (sends 0/omits it) or the value is implausible.
     */
    private function deviceTime(?int $epoch): \Illuminate\Support\Carbon
    {
        if ($epoch) {
            $ts = \Illuminate\Support\Carbon::createFromTimestamp($epoch)
                ->setTimezone(config('app.timezone'));
            if ($ts->between(now()->subDays(30), now()->addMinutes(5))) {
                return $ts;
            }
        }

        return now();
    }

    private function recordDoorSnapshot(int $deviceId, array $validated): void
    {
        $snapshot = array_filter(
            array_intersect_key($validated, self::DOOR_SNAPSHOT_RULES),
            fn ($v) => $v !== null
        );

        if ($snapshot && Device::whereKey($deviceId)->exists()) {
            DoorState::record($deviceId, $snapshot);
        }
    }

    /**
     * Record a rejected attempt as a 'denied' access log. Also invalidates the cached
     * dashboard status so the "last access" widget reflects it immediately.
     */
    private function logDeniedAttempt(?User $user, string $reason, ?int $deviceId): AccessLog
    {
        $log = AccessLog::create([
            'user_id'               => $user?->id,
            'authentication_method' => 'unauthorized',
            'access_type'           => 'denied',
            'denial_reason'         => $reason,
            'captured_image'        => null,
            'door_status'           => 'locked',
            'date'                  => now()->toDateString(),
            'time'                  => now()->toTimeString(),
            'device_id'             => $deviceId,
        ]);

        Cache::forget('trilock_dashboard_status');

        return $log;
    }

    /**
     * Checks a PIN against the given user's own active PIN(s) only - not every PIN in
     * the system - so two users sharing a PIN can't cross-match each other's card.
     */
    private function pinMatchesUser(string $pinCode, int $userId): bool
    {
        foreach (AccessPin::where('user_id', $userId)->where('status', 'active')->get() as $pin) {
            if (Hash::check($pinCode, $pin->pin_code)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Mark a device as online and update its last_seen timestamp.
     * Accepts an optional IP address to keep the devices table current - only ever the
     * device's self-reported LAN IP (heartbeat body). Never pass $request->ip(): behind
     * Render's proxy that's 127.0.0.1 / the NAT address, which breaks camera_ip triggers.
     */
    private function touchDevice(int $deviceId, ?string $ip = null): ?Device
    {
        $device = Device::find($deviceId);
        if (!$device) return null;

        if ($device->markSeen($ip)) {
            Cache::forget('trilock_dashboard_status');
        }

        return $device;
    }
}
