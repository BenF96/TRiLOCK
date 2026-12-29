<?php

namespace App\Services;

use App\Models\User;
use App\Models\RfidCard;
use App\Models\Fingerprint;
use App\Models\AccessPin;
use App\Models\EnrollmentLog;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * EnrollmentService
 *
 * Orchestrates the entire user enrollment workflow:
 *   1. Session management
 *   2. User info persistence (inside a DB transaction)
 *   3. PIN validation & storage
 *   4. Hardware credential synchronization (via Esp32EnrollmentClient)
 *   5. Atomic commit or full rollback
 *   6. Audit logging at every step
 */
class EnrollmentService
{
    private const SESSION_TTL = 3600; // 1 hour in seconds

    public function __construct(
        private readonly Esp32EnrollmentClient $esp32,
    ) {}

    // -------------------------------------------------------------------------
    // Session Management
    // -------------------------------------------------------------------------

    /**
     * Start a new enrollment session and return its unique token.
     *
     * $deviceId identifies which physical ESP32 main controller will perform the scans.
     * It matters as soon as more than one is registered: the poll cache key below is
     * scoped to it, so a second controller polling /api/esp32/enroll/poll never picks up
     * a command meant for a different device (see EnrollmentApiController::poll()).
     */
    public function startSession(int $adminId, ?int $deviceId = null): string
    {
        // The ESP32 only ever polls with its own device_id, so a session with no device
        // bound would queue commands nobody picks up - the wizard would just time out at
        // every step. Default to the only controller if there's exactly one.
        if (!$deviceId) {
            $controllers = \App\Models\Device::where('device_type', 'esp32_main')->pluck('id');
            if ($controllers->isEmpty()) {
                throw new \RuntimeException('No ESP32 main controller is registered. Add one under Devices first.');
            }
            if ($controllers->count() > 1) {
                throw new \RuntimeException('Select which ESP32 controller will perform the enrollment.');
            }
            $deviceId = $controllers->first();
        }

        $this->pruneAbandonedSessions();

        $token = Str::random(48);

        Cache::put("enrollment_session_{$token}", [
            'admin_id'          => $adminId,
            'device_id'         => $deviceId,
            'user_id'           => null,
            'fingerprint_ids'   => [], // one sensor slot per finger, Fingerprint::PER_USER of them
            'rfid_uid'          => null,
            'pin_hash'          => null,
            'photo_path'        => null,
            'started_at'        => now()->toDateTimeString(),
        ], self::SESSION_TTL);

        if ($deviceId) {
            Cache::put("active_enrollment_token_{$deviceId}", $token, self::SESSION_TTL);
        }

        $this->log($token, $adminId, null, 'session', 'started', [], 'Enrollment session created');

        return $token;
    }

    public function getSession(string $token): ?array
    {
        return Cache::get("enrollment_session_{$token}");
    }

    public function updateSession(string $token, array $data): void
    {
        $session = $this->getSession($token);
        if (!$session) {
            throw new \RuntimeException('Enrollment session not found or expired.');
        }
        Cache::put("enrollment_session_{$token}", array_merge($session, $data), self::SESSION_TTL);
    }

    public function destroySession(string $token): void
    {
        $session = $this->getSession($token);
        if ($session && !empty($session['device_id'])) {
            // Only clear it if it's still pointing at this session — an already-newer
            // session for the same device must not have its active-token yanked out
            // from under it.
            if (Cache::get("active_enrollment_token_{$session['device_id']}") === $token) {
                Cache::forget("active_enrollment_token_{$session['device_id']}");
            }
        }

        Cache::forget("enrollment_session_{$token}");
        Cache::forget(Esp32EnrollmentClient::pinCacheKey($token));
        Cache::forget(Esp32EnrollmentClient::fingerprintCacheKey($token));
        Cache::forget(Esp32EnrollmentClient::rfidCacheKey($token));
        Cache::forget(Esp32EnrollmentClient::commandCacheKey($token));
    }

    // -------------------------------------------------------------------------
    // Step: Save User Info
    // -------------------------------------------------------------------------

    /**
     * Persist the user record (password is hashed by the User model cast).
     * Photo is stored to disk immediately; other credentials are added only on commit.
     *
     * @throws \Illuminate\Validation\ValidationException
     * @throws \RuntimeException
     */
    public function saveUserInfo(string $token, array $data, ?string $photoPath): User
    {
        $session = $this->getSession($token);
        if (!$session) {
            throw new \RuntimeException('Invalid or expired enrollment session.');
        }

        // Never delete or overwrite an account that existed before the session
        if (self::isForExistingUser($session)) {
            throw new \RuntimeException('This session enrolls an existing account - its details are edited on the Users page.');
        }

        // If a user was previously saved for this session, clean it up first
        if ($session['user_id']) {
            User::find($session['user_id'])?->delete();
        }

        $user = User::create([
            'employee_student_id' => $data['employee_student_id'],
            'first_name'          => $data['first_name'],
            'middle_name'         => $data['middle_name'] ?? null,
            'last_name'           => $data['last_name'],
            'name'                => "{$data['first_name']} {$data['last_name']}",
            'email'               => $data['email'],
            'password'            => Hash::make($data['password'] ?? \Illuminate\Support\Str::random(32)),
            'role'                => $data['role'],
            'status'              => $data['status'],
            'photo'               => $photoPath,
        ]);

        $this->updateSession($token, [
            'user_id'    => $user->id,
            'photo_path' => $photoPath,
        ]);

        $this->log($token, $session['admin_id'], $user->id, 'user_info', 'completed',
            ['user_id' => $user->id], "User record created: {$user->full_name}");

        return $user;
    }

    // -------------------------------------------------------------------------
    // Step: PIN (via ESP32 keypad)
    // -------------------------------------------------------------------------

    /**
     * Command the ESP32 to enter PIN-input mode.
     * User types PIN on the hardware keypad; ESP32 POSTs it to /api/esp32/enroll/pin/result.
     */
    public function startPinEnrollment(string $token): void
    {
        $session = $this->getSession($token);
        if (!$session) {
            throw new \RuntimeException('Invalid or expired enrollment session.');
        }

        // Clear any previous attempt results for this step
        Cache::forget(Esp32EnrollmentClient::pinCacheKey($token));

        $this->esp32->requestPinEnrollment($token);

        $this->log($token, $session['admin_id'], $session['user_id'],
            'pin', 'started', [], 'PIN enrollment command sent to ESP32 keypad');
    }

    /**
     * Called by EnrollmentApiController when ESP32 POSTs the keypad-entered PIN.
     */
    public function receivePinResult(string $token, string $plainPin): void
    {
        // Validate length
        if (strlen($plainPin) < 4 || strlen($plainPin) > 8 || !ctype_digit($plainPin)) {
            Cache::put(Esp32EnrollmentClient::pinCacheKey($token), [
                'status'  => 'error',
                'message' => 'PIN must be 4–8 numeric digits.',
            ], 300);
            throw new \RuntimeException('Invalid PIN format received from keypad.');
        }

        if ($this->pinInUse($plainPin, $this->existingUserId($token))) {
            Cache::put(Esp32EnrollmentClient::pinCacheKey($token), [
                'status'  => 'error',
                'message' => 'This PIN is already assigned to another user.',
            ], 300);
            throw new \RuntimeException('PIN collision detected.');
        }

        $pinHash = Hash::make($plainPin);
        $pinOfflineHash = hash('sha256', $plainPin.config('trilock.offline_pin_salt'));

        Cache::put(Esp32EnrollmentClient::pinCacheKey($token), [
            'status'   => 'success',
            'received_at' => now()->toDateTimeString(),
        ], 300);

        $this->updateSession($token, ['pin_hash' => $pinHash, 'pin_offline_hash' => $pinOfflineHash]);

        $session = $this->getSession($token);
        $this->log($token, $session['admin_id'] ?? null, $session['user_id'] ?? null,
            'pin', 'completed', [], 'PIN received from ESP32 keypad and hashed');
    }

    // -------------------------------------------------------------------------
    // Step: Save PIN (web form — kept for backward compat, not used in HW mode)
    // -------------------------------------------------------------------------

    /**
     * Hash the plain-text PIN and store it in the session (not in DB yet).
     */
    public function savePin(string $token, string $plainPin): void
    {
        $session = $this->getSession($token);
        if (!$session) {
            throw new \RuntimeException('Invalid or expired enrollment session.');
        }

        if ($this->pinInUse($plainPin, $this->existingUserId($token))) {
            throw new \RuntimeException('This PIN is already assigned to another user.');
        }

        $this->updateSession($token, [
            'pin_hash' => Hash::make($plainPin),
            'pin_offline_hash' => hash('sha256', $plainPin.config('trilock.offline_pin_salt')),
        ]);
        $this->log($token, $session['admin_id'], $session['user_id'], 'pin', 'completed',
            [], 'PIN hashed and stored in session');
    }

    // -------------------------------------------------------------------------
    // Step: Fingerprint (via ESP32)
    // -------------------------------------------------------------------------

    /**
     * How long a discarded slot may still be wiped by the next fingerprint command. Well
     * inside the lock's 15-minute enrollment grace window, during which a stored template
     * is never purged - so the slot can't have been freed and handed to someone else yet.
     */
    private const DISCARD_MAX_AGE = 600;

    /**
     * Scan one finger. $finger is 1 or 2: each user enrolls Fingerprint::PER_USER fingers,
     * one sensor command per finger. Starting finger 1 discards anything scanned earlier
     * in this session (a restart of the step); finger 2 needs finger 1 done first.
     *
     * Each scan gets a scan_id the lock echoes back, and only the scan started last is
     * accepted (see receiveFingerprintResult()). Slots discarded earlier ride along in the
     * command so the lock wipes them before scanning - otherwise re-scanning the same
     * finger would hit the lock's "already enrolled" check until its grace window ends.
     */
    public function startFingerprintEnrollment(string $token, int $finger = 1): void
    {
        $session = $this->getSession($token);
        if (!$session) {
            throw new \RuntimeException('Invalid or expired enrollment session.');
        }

        if ($finger < 1 || $finger > Fingerprint::PER_USER) {
            throw new \RuntimeException('Invalid finger number.');
        }

        $ids = self::sessionFingerprintIds($session);
        if ($finger === 1) {
            // Restarting the step: what was scanned before is thrown away
            $this->discardFingerprintSlots($session, $ids);
            $ids = [];
        } elseif (count($ids) !== $finger - 1) {
            throw new \RuntimeException('Enroll the first finger before the second.');
        }

        $scanId = Str::random(16);
        $this->updateSession($token, [
            'fingerprint_ids'      => $ids,
            'fingerprint_expected' => $finger,
            'fingerprint_scan_id'  => $scanId,
        ]);

        // Clear any previous attempt results for this step
        Cache::forget(Esp32EnrollmentClient::fingerprintCacheKey($token));

        $discard = $this->takeDiscardedFingerprintSlots($session['device_id'] ?? null);
        $this->esp32->requestFingerprintEnrollment($token, $scanId, $discard);

        $this->log($token, $session['admin_id'], $session['user_id'],
            'fingerprint', 'started', ['finger' => $finger, 'discard_fingerprint_ids' => $discard],
            "Fingerprint enrollment command sent to ESP32 (finger {$finger} of " . Fingerprint::PER_USER . ')');
    }

    /**
     * Drop every finger scanned in this session (admin chose to skip fingerprints). A scan
     * still queued for the lock is withdrawn, and one already running is refused when its
     * result arrives - so a late scan can't sneak a lone finger back into the session.
     */
    public function resetFingerprints(string $token): void
    {
        $session = $this->getSession($token);
        if (!$session) {
            throw new \RuntimeException('Invalid or expired enrollment session.');
        }

        $this->esp32->cancelQueuedCommand($token, 'fingerprint');
        Cache::forget(Esp32EnrollmentClient::fingerprintCacheKey($token));
        $this->discardFingerprintSlots($session, self::sessionFingerprintIds($session));
        $this->updateSession($token, [
            'fingerprint_ids'      => [],
            'fingerprint_expected' => null,
            'fingerprint_scan_id'  => null,
        ]);
    }

    /**
     * Fingerprint slots scanned in a session. Sessions started before two-finger
     * enrollment carry a single 'fingerprint_id' instead.
     */
    private static function sessionFingerprintIds(array $session): array
    {
        if (isset($session['fingerprint_ids'])) {
            return array_values(array_map('intval', $session['fingerprint_ids']));
        }
        return !empty($session['fingerprint_id']) ? [(int) $session['fingerprint_id']] : [];
    }

    private static function discardCacheKey(?int $deviceId): string
    {
        return 'enroll_fp_discards_' . ($deviceId ?? 'any');
    }

    /** Remember slots this session stored on the lock but won't commit. */
    private function discardFingerprintSlots(array $session, array $ids): void
    {
        if (!$ids) {
            return;
        }
        $key  = self::discardCacheKey($session['device_id'] ?? null);
        $list = Cache::get($key, []);
        foreach ($ids as $id) {
            $list[] = ['id' => (int) $id, 'at' => now()->timestamp];
        }
        Cache::put($key, $list, self::DISCARD_MAX_AGE);
    }

    /**
     * Slots for the lock to wipe before its next scan: discarded recently enough that no
     * one else can own them, and never one the database has registered to a user.
     */
    private function takeDiscardedFingerprintSlots(?int $deviceId): array
    {
        $list = Cache::pull(self::discardCacheKey($deviceId), []);
        $ids  = collect($list)
            ->filter(fn ($d) => $d['at'] > now()->timestamp - self::DISCARD_MAX_AGE)
            ->pluck('id')->unique()->values()->all();

        if (!$ids) {
            return [];
        }
        $registered = Fingerprint::whereIn('fingerprint_id', $ids)->pluck('fingerprint_id')->all();

        return array_values(array_diff($ids, $registered));
    }

    /**
     * A device report about a fingerprint scan other than the one this session is waiting
     * for (skipped, restarted, or superseded). Firmware too old to send scan_id is judged
     * only by whether a scan is expected at all.
     */
    public function isStaleFingerprintScan(string $token, ?string $scanId): bool
    {
        $session = $this->getSession($token);
        if (!$session) {
            return false; // nothing to protect - an expired session is reported as such elsewhere
        }
        if (empty($session['fingerprint_expected'])) {
            return true;
        }
        return $scanId !== null && !hash_equals((string) ($session['fingerprint_scan_id'] ?? ''), $scanId);
    }

    /**
     * Called by EnrollmentApiController when ESP32 pushes back the fingerprint_id.
     * Throwing makes the lock delete the template it just stored.
     */
    public function receiveFingerprintResult(string $token, int $fingerprintId, ?string $scanId = null): void
    {
        // The ESP32 picks the first slot that's empty ON THE SENSOR. If the DB still has a
        // record for that slot (sensor wiped/replaced, or a template purged by older
        // firmware), commit() would reject it - but only after the admin finished every
        // other step, and the device would keep choosing the same slot on each retry.
        // Say so now, with what to fix.
        $existing = Fingerprint::with('user')->where('fingerprint_id', $fingerprintId)->first();
        if ($existing) {
            $owner = $existing->user?->full_name ?? 'a deleted user';
            $message = "Sensor slot #{$fingerprintId} is empty on the device but still registered to {$owner} in the database. "
                     . "Delete that fingerprint record (Fingerprints page), then scan again.";
            Cache::put(Esp32EnrollmentClient::fingerprintCacheKey($token), [
                'status'  => 'error',
                'message' => $message,
            ], 300);
            throw new \RuntimeException($message);
        }

        $session = $this->getSession($token);
        if (!$session) {
            throw new \RuntimeException('Invalid or expired enrollment session.');
        }

        $ids = self::sessionFingerprintIds($session);
        if (in_array($fingerprintId, $ids, true)) {
            return; // the lock retried a report we already accepted
        }

        if (count($ids) >= Fingerprint::PER_USER) {
            $message = 'Both fingers are already enrolled for this user.';
            Cache::put(Esp32EnrollmentClient::fingerprintCacheKey($token), [
                'status'  => 'error',
                'message' => $message,
            ], 300);
            throw new \RuntimeException($message);
        }

        // Only the scan started last counts. A late result from one the admin skipped or
        // restarted must not land in the session - it would leave a lone finger that
        // blocks commit. The current scan's progress (SSE) is left untouched.
        $expected = (int) ($session['fingerprint_expected'] ?? 0);
        if ($this->isStaleFingerprintScan($token, $scanId) || count($ids) !== $expected - 1) {
            $this->log($token, $session['admin_id'] ?? null, $session['user_id'] ?? null,
                'fingerprint', 'failed', ['fingerprint_id' => $fingerprintId, 'scan_id' => $scanId],
                "Late fingerprint result for slot #{$fingerprintId} refused (scan was skipped or restarted)");
            throw new \RuntimeException('This fingerprint scan was cancelled or restarted - its template is discarded.');
        }

        $ids[] = $fingerprintId;

        // Store in cache — SSE stream will pick this up
        Cache::put(Esp32EnrollmentClient::fingerprintCacheKey($token), [
            'status'         => 'success',
            'fingerprint_id' => $fingerprintId,
            'finger'         => count($ids),
            'received_at'    => now()->toDateTimeString(),
        ], 300);

        $this->updateSession($token, [
            'fingerprint_ids'      => $ids,
            'fingerprint_expected' => null,
            'fingerprint_scan_id'  => null,
        ]);

        $this->log($token, $session['admin_id'] ?? null, $session['user_id'] ?? null,
            'fingerprint', 'completed', ['fingerprint_id' => $fingerprintId, 'finger' => count($ids)],
            "Fingerprint ID {$fingerprintId} received from ESP32 (finger " . count($ids) . ' of ' . Fingerprint::PER_USER . ')');
    }

    // -------------------------------------------------------------------------
    // Step: RFID (via ESP32)
    // -------------------------------------------------------------------------

    public function startRfidEnrollment(string $token): void
    {
        $session = $this->getSession($token);
        if (!$session) {
            throw new \RuntimeException('Invalid or expired enrollment session.');
        }

        // Clear any previous attempt results for this step
        Cache::forget(Esp32EnrollmentClient::rfidCacheKey($token));

        $this->esp32->requestRfidEnrollment($token);

        $this->log($token, $session['admin_id'], $session['user_id'],
            'rfid', 'started', [], 'RFID enrollment command sent to ESP32');
    }

    /**
     * Called by EnrollmentApiController when ESP32 pushes back the rfid_uid.
     */
    public function receiveRfidResult(string $token, string $rfidUid): void
    {
        $uid = RfidCard::normalizeUid($rfidUid);

        // Duplicate check
        if (RfidCard::where('card_uid', $uid)->exists()) {
            Cache::put(Esp32EnrollmentClient::rfidCacheKey($token), [
                'status' => 'error',
                'message' => "RFID UID {$uid} is already registered.",
            ], 300);
            throw new \RuntimeException("RFID UID {$uid} is already registered.");
        }

        Cache::put(Esp32EnrollmentClient::rfidCacheKey($token), [
            'status'   => 'success',
            'rfid_uid' => $uid,
            'received_at' => now()->toDateTimeString(),
        ], 300);

        $this->updateSession($token, ['rfid_uid' => $uid]);

        $session = $this->getSession($token);
        $this->log($token, $session['admin_id'] ?? null, $session['user_id'] ?? null,
            'rfid', 'completed', ['rfid_uid' => $uid], "RFID UID {$uid} received from ESP32");
    }

    // -------------------------------------------------------------------------
    // Step: Commit (atomic transaction)
    // -------------------------------------------------------------------------

    /**
     * Atomically write all enrollment data to the database.
     * If anything fails, the transaction is rolled back automatically.
     *
     * @throws \Throwable
     */
    public function commit(string $token): User
    {
        $session = $this->getSession($token);
        if (!$session || !$session['user_id']) {
            throw new \RuntimeException('No enrollment session data to commit.');
        }
        if (self::isReplaceSession($session)) {
            throw new \RuntimeException('This session only replaces fingerprints - save it from the fingerprint page.');
        }

        $user = User::findOrFail($session['user_id']);

        $fingerprintIds = self::sessionFingerprintIds($session);
        if ($fingerprintIds && count($fingerprintIds) < Fingerprint::PER_USER) {
            throw new \RuntimeException('Only ' . count($fingerprintIds) . ' of ' . Fingerprint::PER_USER
                . ' fingers were enrolled. Scan the second finger, or skip fingerprints.');
        }

        $existing = self::isForExistingUser($session);
        if ($existing) {
            if ($user->status !== User::STATUS_ACTIVE) {
                throw new \RuntimeException("{$user->full_name}'s account is no longer active, so nothing was saved.");
            }
            if (!$fingerprintIds && !$session['rfid_uid'] && !$session['pin_hash']) {
                throw new \RuntimeException('Nothing was enrolled. Scan at least one credential, or cancel.');
            }
        }
        $replacedFingerprintIds = [];

        DB::transaction(function () use ($session, $user, $token, $fingerprintIds, $existing, &$replacedFingerprintIds) {
            // An existing account may already hold credentials: each kind enrolled now
            // replaces the old one, each kind skipped is left as it was.
            if ($existing) {
                if ($fingerprintIds) {
                    $replacedFingerprintIds = $user->fingerprints()->pluck('fingerprint_id')->all();
                    $user->fingerprints()->delete();
                }
                if ($session['rfid_uid']) {
                    // The bypass flag goes too, as when a card is reassigned (RfidController)
                    $user->rfidCards()->where('status', 'active')->update(['status' => 'disabled', 'bypass_mfa' => false]);
                }
                if ($session['pin_hash']) {
                    $user->accessPins()->where('status', 'active')->update(['status' => 'disabled']);
                }
            }

            // Fingerprints (both fingers)
            foreach ($fingerprintIds as $fingerprintId) {
                // Guard against race-condition duplicates
                if (Fingerprint::where('fingerprint_id', $fingerprintId)->exists()) {
                    throw new \RuntimeException("Fingerprint ID {$fingerprintId} was registered by another user during enrollment.");
                }

                Fingerprint::create([
                    'user_id'        => $user->id,
                    'fingerprint_id' => $fingerprintId,
                    'status'         => 'active',
                    'registered_at'  => now(),
                ]);
            }

            // RFID
            if ($session['rfid_uid']) {
                if (RfidCard::where('card_uid', $session['rfid_uid'])->exists()) {
                    throw new \RuntimeException("RFID UID {$session['rfid_uid']} was registered by another user during enrollment.");
                }

                RfidCard::create([
                    'user_id'     => $user->id,
                    'card_uid'    => $session['rfid_uid'],
                    'status'      => 'active',
                    'assigned_at' => now(),
                ]);
            }

            // PIN
            if ($session['pin_hash']) {
                AccessPin::create([
                    'user_id'      => $user->id,
                    'pin_code'     => $session['pin_hash'],
                    'offline_hash' => $session['pin_offline_hash'] ?? null,
                    'status'       => 'active',
                    'assigned_at'  => now(),
                ]);
            }

            $this->log($token, $session['admin_id'], $user->id, 'commit', 'completed', [
                'fingerprint_ids' => $fingerprintIds,
                'rfid_uid'       => $session['rfid_uid'],
                'has_pin'        => !empty($session['pin_hash']),
            ] + ($existing ? ['mode' => 'existing_user', 'replaced_fingerprint_ids' => $replacedFingerprintIds] : []), "Enrollment committed successfully for {$user->full_name}");
        });

        // Tell ESP32 enrollment is done
        try {
            $this->esp32->finishEnrollment($token);
        } catch (\Throwable) {
            // Non-fatal — DB transaction already committed
        }

        $this->destroySession($token);

        // Push the new user into the lock's offline cache now instead of on the next
        // 5-minute periodic sync, and wipe any replaced fingerprints from its sensor.
        \App\Http\Controllers\UserController::notifyDevicesToSync($replacedFingerprintIds);

        return $user->fresh(['activeRfidCard', 'activeFingerprints']);
    }

    // -------------------------------------------------------------------------
    // Replace fingerprints of an existing user (Users -> Fingerprints)
    // -------------------------------------------------------------------------

    /**
     * Session that only scans fingers, for a user who already exists - e.g. one enrolled
     * with a single finger before two-finger enrollment, or one whose finger changed.
     * Uses the same fingerprint step (start/status/reset) as the wizard; cancelling it
     * never deletes the user.
     */
    public function startReplaceFingerprintsSession(int $adminId, User $user, ?int $deviceId = null): string
    {
        $token = $this->startSession($adminId, $deviceId);
        $this->updateSession($token, ['user_id' => $user->id, 'mode' => 'replace_fingerprints']);
        $this->log($token, $adminId, $user->id, 'session', 'started', ['mode' => 'replace_fingerprints'],
            "Fingerprint re-enrollment started for {$user->full_name}");

        return $token;
    }

    /**
     * Full wizard session (PIN, fingerprints, card) for an account that already exists -
     * e.g. a faculty member who registered online, so they can open the door without their
     * phone. Nothing about the account changes until commit; cancelling never deletes it.
     */
    public function startExistingUserSession(int $adminId, User $user, ?int $deviceId = null): string
    {
        if ($user->status !== User::STATUS_ACTIVE) {
            throw new \RuntimeException("{$user->full_name}'s account isn't active. Approve or reactivate it first.");
        }
        if ($user->hasFullDoorAccess()) {
            throw new \RuntimeException("{$user->full_name} is already enrolled at the door.");
        }

        $token = $this->startSession($adminId, $deviceId);
        $this->updateSession($token, ['user_id' => $user->id, 'mode' => 'existing_user']);
        $this->log($token, $adminId, $user->id, 'session', 'started', ['mode' => 'existing_user'],
            "Door credential enrollment started for existing user {$user->full_name}");

        return $token;
    }

    /** The session's user existed before it, so it must never be deleted with the session. */
    private static function isForExistingUser(array $session): bool
    {
        return in_array($session['mode'] ?? null, ['replace_fingerprints', 'existing_user'], true);
    }

    private function existingUserId(string $token): ?int
    {
        $session = $this->getSession($token);

        return $session && self::isForExistingUser($session) ? $session['user_id'] : null;
    }

    private static function isReplaceSession(array $session): bool
    {
        return ($session['mode'] ?? null) === 'replace_fingerprints';
    }

    /**
     * Swap the user's fingerprints for the two just scanned - all or nothing. The old
     * templates are queued for deletion from the lock, so the old fingers stop working.
     */
    public function commitFingerprintReplacement(string $token): User
    {
        $session = $this->getSession($token);
        if (!$session || !self::isReplaceSession($session)) {
            throw new \RuntimeException('Invalid or expired fingerprint session.');
        }

        $ids = self::sessionFingerprintIds($session);
        if (count($ids) !== Fingerprint::PER_USER) {
            throw new \RuntimeException('Scan both fingers before saving (' . count($ids) . ' of ' . Fingerprint::PER_USER . ' done).');
        }

        $user   = User::findOrFail($session['user_id']);
        $oldIds = $user->fingerprints()->pluck('fingerprint_id')->all();

        DB::transaction(function () use ($user, $ids, $token, $session, $oldIds) {
            foreach ($ids as $id) {
                if (Fingerprint::where('fingerprint_id', $id)->exists()) {
                    throw new \RuntimeException("Fingerprint ID {$id} was registered by another user during enrollment.");
                }
            }

            $user->fingerprints()->delete();
            foreach ($ids as $id) {
                Fingerprint::create([
                    'user_id'        => $user->id,
                    'fingerprint_id' => $id,
                    'status'         => 'active',
                    'registered_at'  => now(),
                ]);
            }

            $this->log($token, $session['admin_id'], $user->id, 'commit', 'completed', [
                'mode'                    => 'replace_fingerprints',
                'fingerprint_ids'         => $ids,
                'replaced_fingerprint_ids' => $oldIds,
            ], "Fingerprints replaced for {$user->full_name}");
        });

        try {
            $this->esp32->finishEnrollment($token);
        } catch (\Throwable) {
            // Non-fatal - the fingerprints are already saved
        }
        $this->destroySession($token);

        // Wipe the old templates from the lock and push the new ones into its offline cache
        \App\Http\Controllers\UserController::notifyDevicesToSync($oldIds);

        return $user->fresh(['activeFingerprints']);
    }

    // -------------------------------------------------------------------------
    // RFID Bypass enrollment (RFID Bypass page)
    // -------------------------------------------------------------------------

    /**
     * Creates a NEW user whose only credential is the card scanned in this session,
     * flagged as a bypass card (unlocks on a tap alone - no fingerprint or PIN enrolled).
     * User and card are written in one transaction, so a failure leaves nothing behind.
     * Uses the UID the lock reported for this session, never one from the browser. The
     * caller validates $data and enforces the bypass user limit.
     *
     * @throws \RuntimeException
     */
    public function commitBypassUser(string $token, array $data): RfidCard
    {
        $session = $this->getSession($token);
        if (!$session || empty($session['rfid_uid'])) {
            throw new \RuntimeException('No scanned card in this session - scan the card on the reader first.');
        }

        $uid = $session['rfid_uid'];

        $card = DB::transaction(function () use ($uid, $data) {
            if (RfidCard::where('card_uid', $uid)->exists()) {
                throw new \RuntimeException("RFID UID {$uid} is already registered.");
            }

            $user = User::create([
                'employee_student_id' => $data['employee_student_id'],
                'first_name'          => $data['first_name'],
                'middle_name'         => $data['middle_name'] ?? null,
                'last_name'           => $data['last_name'],
                'name'                => "{$data['first_name']} {$data['last_name']}",
                'email'               => $data['email'],
                'password'            => Hash::make(\Illuminate\Support\Str::random(32)),
                'role'                => $data['role'],
                'status'              => 'active',
            ]);

            return RfidCard::create([
                'user_id'     => $user->id,
                'card_uid'    => $uid,
                'status'      => 'active',
                'bypass_mfa'  => true,
                'assigned_at' => now(),
            ]);
        });

        $user = $card->user;
        $this->log($token, $session['admin_id'] ?? null, $user->id, 'commit', 'completed',
            ['rfid_uid' => $uid, 'bypass_mfa' => true],
            "New bypass user {$user->full_name} enrolled with RFID card {$uid} (no fingerprint/PIN)");

        try {
            $this->esp32->finishEnrollment($token);
        } catch (\Throwable) {
            // Non-fatal - the card is already saved
        }

        $this->destroySession($token);
        \App\Http\Controllers\UserController::notifyDevicesToSync();

        return $card;
    }

    // -------------------------------------------------------------------------
    // Step: Cancel / Rollback
    // -------------------------------------------------------------------------

    /**
     * Roll back any partial data created during the enrollment session.
     */
    public function cancel(string $token, string $reason = 'Admin cancelled'): void
    {
        $session = $this->getSession($token);
        if (!$session) {
            return;
        }

        // Fingers scanned in this session never get committed - let the next scan wipe them
        $this->discardFingerprintSlots($session, self::sessionFingerprintIds($session));

        // A session for an existing user: never delete them
        if ($session['user_id'] && !self::isForExistingUser($session)) {
            $user = User::find($session['user_id']);
            if ($user) {
                // Remove photo from storage
                if ($session['photo_path']) {
                    Storage::delete($session['photo_path']);
                }
                $user->delete(); // cascade deletes credentials via FK
            }
        }

        try {
            $this->esp32->cancelEnrollment($token);
        } catch (\Throwable) {
            // Non-fatal
        }

        // The user row is gone by now - enrolled_user_id is a foreign key to users, so
        // referencing it made this insert fail (silently, see log()) and every cancel went
        // unrecorded. Keep the id in the payload instead.
        $this->log($token, $session['admin_id'] ?? null, null,
            'cancel', 'rolled_back', self::isForExistingUser($session)
                ? ['mode' => $session['mode'], 'user_id' => $session['user_id']]
                : ['deleted_user_id' => $session['user_id'] ?? null], $reason);

        $this->destroySession($token);
    }

    /**
     * Whether an active PIN already uses this code. Matches on the indexed SHA-256
     * offline_hash - one query - instead of bcrypt-checking every PIN in the system
     * (~250ms each), which with a few dozen users outlasted the ESP32's 8s timeout for
     * posting the result. Only legacy PINs saved before offline_hash existed still need
     * the slow bcrypt comparison.
     */
    private function pinInUse(string $plainPin, ?int $exceptUserId = null): bool
    {
        $active = fn () => AccessPin::where('status', 'active')
            ->when($exceptUserId, fn ($q, $id) => $q->where('user_id', '!=', $id));
        $offlineHash = hash('sha256', $plainPin.config('trilock.offline_pin_salt'));

        if ($active()->where('offline_hash', $offlineHash)->exists()) {
            return true;
        }

        return $active()->whereNull('offline_hash')->get()
            ->contains(fn ($p) => Hash::check($plainPin, $p->pin_code));
    }

    /**
     * The user row is created at step 1, long before commit. A wizard abandoned after
     * that (tab closed, browser crash) left a credential-less user behind forever, since
     * its session simply expired from the cache. Roll those back - runs opportunistically
     * whenever a new session starts, so no scheduler is needed.
     */
    public function pruneAbandonedSessions(): int
    {
        $pruned = 0;

        $candidates = EnrollmentLog::where('step', 'user_info')
            ->where('status', 'completed')
            ->where('created_at', '<', now()->subSeconds(self::SESSION_TTL))
            ->whereNotNull('enrolled_user_id')
            ->whereNotIn('session_token', EnrollmentLog::whereIn('step', ['commit', 'cancel'])->select('session_token'))
            ->orderBy('id')
            ->limit(20)
            ->get();

        foreach ($candidates as $entry) {
            if ($this->getSession($entry->session_token)) {
                continue; // still live in the cache (TTL refreshed by recent activity)
            }

            $user = User::withCount(['rfidCards', 'fingerprints', 'accessPins'])->find($entry->enrolled_user_id);
            // Credentials are only ever written at commit - anything holding one was
            // committed (or edited by an admin since) and must not be touched.
            if ($user && $user->rfid_cards_count + $user->fingerprints_count + $user->access_pins_count === 0) {
                if ($user->photo) {
                    Storage::delete($user->photo);
                }
                $user->delete();
                $pruned++;
            }

            // enrolled_user_id must be null - it's a foreign key and the user may be gone
            $this->log($entry->session_token, $entry->admin_id, null,
                'cancel', 'rolled_back', ['deleted_user_id' => $entry->enrolled_user_id],
                'Enrollment abandoned (session expired before commit) - partial user removed');
        }

        return $pruned;
    }

    // -------------------------------------------------------------------------
    // Internal: Audit Logging
    // -------------------------------------------------------------------------

    private function log(
        string  $token,
        ?int    $adminId,
        ?int    $enrolledUserId,
        string  $step,
        string  $status,
        array   $payload = [],
        string  $remarks = ''
    ): void {
        try {
            EnrollmentLog::create([
                'admin_id'          => $adminId,
                'enrolled_user_id'  => $enrolledUserId,
                'session_token'     => $token,
                'step'              => $step,
                'status'            => $status,
                'payload'           => $payload,
                'remarks'           => $remarks,
            ]);
        } catch (\Throwable $e) {
            Log::error("EnrollmentService: failed to write audit log — {$e->getMessage()}");
        }
    }
}
