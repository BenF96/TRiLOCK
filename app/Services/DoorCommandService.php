<?php

namespace App\Services;

use App\Models\Device;
use App\Support\DoorState;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Sends lock/unlock commands to an ESP32 main controller.
 *
 * Each command is queued for the device's next /api/heartbeat (works through NAT / over
 * the Internet) and, if the device has a LAN IP, also pushed straight to its back-channel
 * HTTP server on port 8080. A successful direct push drops the queued copy so the
 * heartbeat doesn't execute the same command twice.
 *
 * Shared by the admin Door page and the faculty dashboard.
 */
class DoorCommandService
{
    /**
     * @return array{success: bool, error: ?string, queued?: bool}
     */
    public function unlock(?Device $device): array
    {
        return $this->send($device, 'unlock');
    }

    /**
     * @return array{success: bool, error: ?string, queued?: bool}
     */
    public function lock(?Device $device): array
    {
        return $this->send($device, 'lock');
    }

    private function send(?Device $device, string $command): array
    {
        if (!$device) {
            return ['success' => true, 'error' => null, 'queued' => false];
        }

        // 1. Queue command, keyed to this specific device, for cloud / NAT-isolated ESP32
        //    polling via /api/heartbeat (works over the Internet, no inbound port needed).
        Cache::put("trilock_pending_command_{$device->id}", [
            'command'   => $command,
            'queued_at' => now()->toDateTimeString(),
        ], 60);

        // 2. Also attempt direct LAN push if this device's IP is reachable
        if (!$device->ip_address) {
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
                Cache::forget("trilock_pending_command_{$device->id}");
                // The lock confirmed it
                $command === 'unlock'
                    ? DoorState::markUnlocked($device->id)
                    : DoorState::markLocked($device->id);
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
