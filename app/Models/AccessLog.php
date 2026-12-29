<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use App\Support\DisplayFormat;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

class AccessLog extends Model
{
    use HasFactory;

    /**
     * Why a denied attempt was rejected -> human-readable label for the dashboard.
     * Stored in access_logs.denial_reason (null for granted entries).
     */
    public const DENIAL_REASONS = [
        'missing_factors'            => 'Incomplete credentials',
        'rfid_not_recognized'        => 'RFID card not recognized',
        'fingerprint_not_recognized' => 'Fingerprint not recognized',
        'pin_incorrect'              => 'Incorrect PIN',
        'credential_mismatch'        => 'Credentials belong to different users',
        'user_inactive'              => 'User account inactive',
        'lockout_active'             => 'Attempt during security lockout',
        'unidentified_capture'       => 'Unlinked camera capture',
        'offline_no_match'           => 'No match in offline credential cache (server unreachable)',
        'bypass_not_authorized'      => 'RFID card is not an authorized bypass card',
    ];

    /**
     * Reasons the ESP32 is allowed to report itself for rejections it decides locally
     * (e.g. the fingerprint sensor finds no matching template, or an RFID/PIN check fails).
     */
    public const DEVICE_DENIAL_REASONS = [
        'missing_factors',
        'rfid_not_recognized',
        'fingerprint_not_recognized',
        'pin_incorrect',
        'credential_mismatch',
        'user_inactive',
        'lockout_active',
    ];

    /**
     * Reasons an offline-decided denial can be backfilled with (POST /api/access/offline-log):
     * the on-device checks plus a full combo that matched nothing in the offline cache.
     */
    public const OFFLINE_DENIAL_REASONS = [
        ...self::DEVICE_DENIAL_REASONS,
        'offline_no_match',
    ];

    /** authentication_method -> [label, icon]. A denied attempt is stored as 'unauthorized'. */
    public const METHODS = [
        'manual_remote'        => ['Remote unlock (dashboard)', 'fa-globe'],
        'multi_factor'         => ['Card + fingerprint + PIN', 'fa-shield-halved'],
        'multi_factor_offline' => ['Card + fingerprint + PIN (offline)', 'fa-plug-circle-xmark'],
        'rfid_bypass'          => ['Bypass card', 'fa-bolt'],
        'rfid_bypass_offline'  => ['Bypass card (offline)', 'fa-bolt'],
        'unauthorized'         => ['Attempt at the door', 'fa-door-closed'],
    ];

    protected $fillable = [
        'user_id',
        'authentication_method',
        'access_type',
        'denial_reason',
        'captured_image',
        'door_status',
        'date',
        'time',
        'device_id',
        'remote_ip', // where a remote (admin/faculty) unlock was requested from
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function device()
    {
        return $this->belongsTo(Device::class);
    }

    /** "Dec 29, 2026" - the stored date and time stay as they are. */
    public function getDateLabelAttribute(): ?string
    {
        return $this->date ? Carbon::parse($this->date)->format(DisplayFormat::DATE) : null;
    }

    /** "2:42:30 PM" */
    public function getTimeLabelAttribute(): ?string
    {
        return $this->time ? Carbon::parse($this->time)->format(DisplayFormat::TIME) : null;
    }

    public function getDenialReasonLabelAttribute(): ?string
    {
        if (!$this->denial_reason) {
            return null;
        }

        return self::DENIAL_REASONS[$this->denial_reason] ?? str_replace('_', ' ', ucfirst($this->denial_reason));
    }

    /**
     * Public URL for the ESP32-CAM capture, resolved against whichever disk
     * FILESYSTEM_DISK points to (local for a single instance, S3 when
     * running multiple app instances behind a load balancer).
     */
    public function getCapturedImageUrlAttribute(): ?string
    {
        if (!$this->captured_image) {
            return null;
        }

        if (str_starts_with($this->captured_image, 'http://') || str_starts_with($this->captured_image, 'https://')) {
            return $this->captured_image;
        }

        return \Illuminate\Support\Facades\Storage::url($this->captured_image);
    }

    /**
     * Remove the stored ESP32-CAM capture file: Supabase Storage for public URLs,
     * otherwise the local disk the upload fell back to.
     */
    public function deleteCapturedImageFile(): void
    {
        self::deleteCapturedImageFiles([$this->captured_image]);
    }

    /**
     * Bulk version of deleteCapturedImageFile(), batching the Supabase objects
     * into a single storage request.
     */
    public static function deleteCapturedImageFiles(array $images): void
    {
        $images = array_filter($images);
        if (!$images) {
            return;
        }

        [$urls, $paths] = collect($images)
            ->partition(fn ($image) => str_starts_with($image, 'http://') || str_starts_with($image, 'https://'));

        if ($urls->isNotEmpty()) {
            app(\App\Services\SupabaseStorageService::class)->deleteMany($urls->values()->all());
        }

        if ($paths->isNotEmpty()) {
            \Illuminate\Support\Facades\Storage::delete($paths->values()->all());
        }
    }
}
