<?php

namespace App\Services;

use App\Models\AccessLog;
use App\Models\Device;
use App\Support\DoorState;
use App\Support\RemoteUnlock;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Sends lock/unlock commands to an ESP32 main controller.
 *
 * Each command is queued on the server. The lock keeps a request open to /api/commands/wait
 * (works through NAT / over the Internet), so it gets the command within about a second; its
 * 30s /api/heartbeat is the fallback, also for older firmware. If the lock
 * isn't waiting and has a LAN IP, the command is also pushed straight to its back-channel
 * HTTP server on port 8080. A successful direct push drops the queued copy so the
 * heartbeat doesn't execute the same command twice.
 *
 * Shared by the admin Door page and the faculty dashboard.
 *
 * A queued command lives COMMAND_TTL seconds - the lock heartbeats every 30s, so an online
 * lock gets it in time. It is deliberately short: an unlock arriving minutes later, with
 * nobody at the door, is worse than one that never arrives. An unlock tied to an access
 * log entry has that entry finalised by RemoteUnlock when it is delivered or dropped.
 */
class DoorCommandService
{
    public const COMMAND_TTL = 60;

    /**
     * @return array{success: bool, error: ?string, queued?: bool}
     */
    public function unlock(?Device $device, ?AccessLog $log = null): array
    {
        return $this->send($device, 'unlock', $log);
    }

    /** The lock is holding a /api/commands/wait request open (or just was). */
    public static function markWaiting(int $deviceId, int $seconds): void
    {
        Cache::put("trilock_command_wait_{$deviceId}", true, $seconds);
    }

    public function isWaiting(Device $device): bool
    {
        return Cache::has("trilock_command_wait_{$device->id}");
    }

    /** The command still waiting for this lock's next heartbeat, if any ('lock'|'unlock'). */
    public function pendingCommand(Device $device): ?string
    {
        return Cache::get(self::key($device->id))['command'] ?? null;
    }

    /** When to expect a queued command to take effect, for the message shown to the user. */
    public function etaText(Device $device): string
    {
        return $this->isWaiting($device)
            ? 'The status updates once the lock confirms it, usually within a couple of seconds.'
            : 'The lock picks it up on its next check-in (within ~30s); the status updates when it does.';
    }

    public static function key(int $deviceId): string
    {
        return "trilock_pending_command_{$deviceId}";
    }

    /**
     * @return array{success: bool, error: ?string, queued?: bool}
     */
    public function lock(?Device $device): array
    {
        return $this->send($device, 'lock');
    }

    private function send(?Device $device, string $command, ?AccessLog $log = null): array
    {
        if (!$device) {
            return ['success' => true, 'error' => null, 'queued' => false];
        }

        // A newer command replaces one still waiting: record the replaced unlock as
        // never delivered instead of letting it vanish.
        $replaced = Cache::get(self::key($device->id));
        if (($replaced['access_log_id'] ?? null) && $replaced['access_log_id'] !== $log?->id) {
            RemoteUnlock::markNotDelivered($replaced['access_log_id']);
        }

        // 1. Queue command, keyed to this specific device, for cloud / NAT-isolated ESP32
        //    polling via /api/heartbeat (works over the Internet, no inbound port needed).
        Cache::put(self::key($device->id), array_filter([
            'id'            => (string) Str::uuid(), // lets the lock confirm it, and never run it twice
            'command'       => $command,
            'queued_at'     => now()->toDateTimeString(),
            'access_log_id' => $log?->id,
        ]), self::COMMAND_TTL);

        // 2. Also attempt direct LAN push if this device's IP is reachable - unless the lock
        //    is already waiting for commands: from the cloud the push can only time out, and
        //    whoever clicked the button would sit through it.
        if (!$device->ip_address || $this->isWaiting($device)) {
            return ['success' => true, 'error' => null, 'queued' => true];
        }

        $url = "http://{$device->ip_address}:8080/{$command}";

        try {
            // The ESP32 rejects this without the device token (see checkRemoteUnlockServer()).
            $response = Http::timeout(2)
                ->withHeaders(['X-Device-Token' => config('trilock.device_api_key')])
                ->post($url);

            if ($response->successful()) {
                // Delivered directly - drop the queued copy so the next heartbeat doesn't
                // execute the same command a second time.
                Cache::forget(self::key($device->id));
                // The lock confirmed it
                $command === 'unlock'
                    ? DoorState::markUnlocked($device->id)
                    : DoorState::markLocked($device->id);
                if ($log) {
                    RemoteUnlock::markDelivered($log->id, $device, 'direct LAN');
                }
                Log::info("ESP32 direct {$command} signal sent successfully to {$url}", [
                    'device_id' => $device->id,
                ]);
                return ['success' => true, 'error' => null];
            }
        } catch (\Exception $e) {
            // In cloud deployments, direct LAN push will fail safely while cloud queue succeeds
            Log::info("Cloud remote {$command} queued for ESP32: {$e->getMessage()}", ['device_id' => $device->id]);
        }

        return ['success' => true, 'error' => null, 'queued' => true];
    }
}
