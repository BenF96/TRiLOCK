<?php

namespace App\Support;

use App\Models\AccessLog;
use App\Models\Device;
use App\Models\DoorLog;
use App\Services\DoorCommandService;

/**
 * Lifecycle of a remote (admin/faculty) unlock in the access log.
 *
 * A request is logged as door_status 'pending' and only becomes 'unlocked' - with its
 * door_logs row - once the lock actually receives it: it confirmed the command it was
 * waiting for (/api/commands/wait), a direct LAN push it acknowledged, or the heartbeat that hands the queued command over. If the lock never checks in before
 * the command expires, or a newer command replaces it, it becomes 'not_delivered'. So the
 * log never claims an unlock that didn't happen.
 */
final class RemoteUnlock
{
    public const PENDING       = 'pending';
    public const DELIVERED     = 'unlocked';
    public const NOT_DELIVERED = 'not_delivered';

    public static function markDelivered(?int $accessLogId, ?Device $device, string $via): void
    {
        $log = $accessLogId ? AccessLog::with('user')->find($accessLogId) : null;
        if (!$log || $log->door_status !== self::PENDING) {
            return;
        }

        // Atomic: the heartbeat and the lock's confirmation can arrive at the same moment
        if (!AccessLog::whereKey($log->id)->where('door_status', self::PENDING)->update(['door_status' => self::DELIVERED])) {
            return;
        }

        $who  = $log->user ? ucfirst($log->user->role) . " {$log->user->full_name}" : 'a deleted user';
        $door = $device?->device_name ?? $log->device?->device_name ?? 'door';
        DoorLog::create([
            'status'    => 'unlocked',
            'opened_at' => now(),
            'remarks'   => "Remote unlock by {$who} delivered to {$door} ({$via})"
                         . ($log->remote_ip ? " - requested from IP {$log->remote_ip}" : ''),
        ]);
    }

    public static function markNotDelivered(?int $accessLogId): void
    {
        if ($accessLogId) {
            AccessLog::whereKey($accessLogId)->where('door_status', self::PENDING)
                ->update(['door_status' => self::NOT_DELIVERED]);
        }
    }

    /**
     * Pending requests whose command has expired unpicked. Run before showing remote
     * unlocks, so nothing stays "pending" forever (no scheduler needed).
     */
    public static function expireStale(): void
    {
        AccessLog::where('authentication_method', 'manual_remote')
            ->where('door_status', self::PENDING)
            ->where('created_at', '<', now()->subSeconds(DoorCommandService::COMMAND_TTL + 5))
            ->update(['door_status' => self::NOT_DELIVERED]);
    }

    /** Label for a remote unlock's outcome. */
    public static function label(string $doorStatus): string
    {
        return match ($doorStatus) {
            self::PENDING       => 'Waiting for lock',
            self::DELIVERED     => 'Unlocked',
            self::NOT_DELIVERED => 'Not delivered',
            default             => ucfirst(str_replace('_', ' ', $doorStatus)),
        };
    }
}
