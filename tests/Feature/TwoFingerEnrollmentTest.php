<?php

namespace Tests\Feature;

use App\Models\AccessLog;
use App\Models\Device;
use App\Models\Fingerprint;
use App\Models\RfidCard;
use App\Models\User;
use App\Services\EnrollmentService;
use App\Services\Esp32EnrollmentClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Every user registers exactly two fingers, and at the door either one of them - together
 * with that user's RFID card and PIN - unlocks. Covers the wizard, re-scanning an existing
 * user's fingers, late/stale device reports, and the lock wiping discarded slots.
 */
class TwoFingerEnrollmentTest extends TestCase
{
    use RefreshDatabase;

    private EnrollmentService $service;
    private User $admin;
    private Device $lock;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(\Database\Seeders\TriLockTestSeeder::class);
        Http::fake();
        $this->service = app(EnrollmentService::class);
        $this->admin   = User::where('role', 'admin')->firstOrFail();
        $this->lock    = Device::where('device_type', 'esp32_main')->firstOrFail();
    }

    // ---- helpers ------------------------------------------------------------------

    private function device(): static
    {
        return $this->withHeader('X-Device-Token', config('trilock.device_api_key'));
    }

    private function newUserSession(string $id = 'TF-1'): array
    {
        $token = $this->service->startSession($this->admin->id);
        $user  = $this->service->saveUserInfo($token, [
            'employee_student_id' => $id,
            'first_name' => 'Two', 'last_name' => 'Finger',
            'email' => strtolower($id).'@trilock.lab', 'role' => 'student', 'status' => 'active',
        ], null);

        return [$token, $user];
    }

    private function scanId(string $token): ?string
    {
        return $this->service->getSession($token)['fingerprint_scan_id'] ?? null;
    }

    /** The lock reports a stored finger, exactly as the firmware posts it. */
    private function reportFinger(string $token, int $slot, ?string $scanId)
    {
        return $this->device()->postJson('/api/esp32/enroll/fingerprint/result', array_filter([
            'session_token' => $token, 'status' => 'success', 'fingerprint_id' => $slot, 'scan_id' => $scanId,
        ]));
    }

    private function scanFinger(string $token, int $finger, int $slot): void
    {
        $this->service->startFingerprintEnrollment($token, $finger);
        $this->reportFinger($token, $slot, $this->scanId($token))->assertOk();
    }

    private function poll(): array
    {
        return $this->device()->getJson('/api/esp32/enroll/poll?device_id='.$this->lock->id)->json();
    }

    /** Enroll a complete user through the wizard: PIN, both fingers, RFID card. */
    private function enrollFullUser(string $id, string $pin, string $card, array $slots): User
    {
        [$token, $user] = $this->newUserSession($id);
        $this->service->savePin($token, $pin);
        $this->scanFinger($token, 1, $slots[0]);
        $this->scanFinger($token, 2, $slots[1]);
        $this->service->receiveRfidResult($token, $card);
        $this->service->commit($token);

        return $user;
    }

    private function unlock(string $card, int $slot, string $pin)
    {
        return $this->device()->postJson('/api/access', [
            'auth_method' => 'multi_factor', 'access_type' => 'entry',
            'card_uid' => $card, 'fingerprint_id' => $slot, 'pin_code' => $pin,
            'device_id' => $this->lock->id,
        ]);
    }

    // ---- registering two fingers --------------------------------------------------

    public function test_wizard_registers_exactly_two_fingers()
    {
        $user = $this->enrollFullUser('TF-REG', '4321', 'AA BB CC 01', [20, 21]);

        $this->assertSame([20, 21], $user->fresh()->activeFingerprints->pluck('fingerprint_id')->all());
    }

    public function test_one_finger_alone_cannot_be_committed()
    {
        [$token] = $this->newUserSession('TF-ONE');
        $this->scanFinger($token, 1, 20);

        $this->expectExceptionMessage('Only 1 of 2 fingers');
        $this->service->commit($token);
    }

    // ---- late and stale device reports (audit #2) ---------------------------------

    public function test_late_result_after_skip_is_refused_and_commit_still_works()
    {
        [$token, $user] = $this->newUserSession('TF-SKIP');
        $this->service->startFingerprintEnrollment($token, 1);
        $scanId = $this->scanId($token);

        $this->service->resetFingerprints($token); // admin clicked "Skip Fingerprint"

        // The scan finishes on the lock afterwards: refused (non-200 -> lock deletes it)
        $this->reportFinger($token, 20, $scanId)->assertStatus(500);
        $this->assertSame([], $this->service->getSession($token)['fingerprint_ids']);

        $this->service->commit($token);
        $this->assertSame(0, $user->fingerprints()->count());
    }

    public function test_late_result_without_scan_id_is_refused_when_no_scan_is_expected()
    {
        [$token] = $this->newUserSession('TF-OLDFW');
        $this->service->startFingerprintEnrollment($token, 1);
        $this->service->resetFingerprints($token);

        $this->reportFinger($token, 20, null)->assertStatus(500); // firmware without scan_id
        $this->assertSame([], $this->service->getSession($token)['fingerprint_ids']);
    }

    public function test_skip_withdraws_a_scan_the_lock_has_not_picked_up()
    {
        [$token] = $this->newUserSession('TF-WD');
        $this->service->startFingerprintEnrollment($token, 1);
        $this->assertNotNull(Cache::get(Esp32EnrollmentClient::commandCacheKey($token)));

        $this->service->resetFingerprints($token);

        $this->assertNull(Cache::get(Esp32EnrollmentClient::commandCacheKey($token)));
        $this->assertSame('idle', $this->poll()['status']);
    }

    public function test_result_from_a_superseded_scan_is_refused()
    {
        [$token] = $this->newUserSession('TF-SUP');
        $this->service->startFingerprintEnrollment($token, 1);
        $first = $this->scanId($token);
        $this->service->startFingerprintEnrollment($token, 1); // admin hit Retry
        $second = $this->scanId($token);

        $this->reportFinger($token, 20, $first)->assertStatus(500);
        $this->reportFinger($token, 21, $second)->assertOk();

        $this->assertSame([21], $this->service->getSession($token)['fingerprint_ids']);
    }

    public function test_failure_from_a_superseded_scan_does_not_disturb_the_current_one()
    {
        [$token] = $this->newUserSession('TF-FAIL');
        $this->service->startFingerprintEnrollment($token, 1);
        $first = $this->scanId($token);
        $this->service->startFingerprintEnrollment($token, 1);

        $this->device()->postJson('/api/esp32/enroll/fingerprint/result', [
            'session_token' => $token, 'status' => 'failed', 'fingerprint_id' => 0,
            'scan_id' => $first, 'message' => 'Timeout waiting for finger.',
        ])->assertOk();

        $this->assertNull(Cache::get(Esp32EnrollmentClient::fingerprintCacheKey($token)));
    }

    // ---- discarded slots are wiped before the next scan (audit #1) ----------------

    public function test_fingerprint_command_carries_scan_id_and_restarted_slots_to_wipe()
    {
        [$token] = $this->newUserSession('TF-RS');
        $this->scanFinger($token, 1, 20);
        $this->scanFinger($token, 2, 21);
        $this->poll(); // lock picked up the earlier commands

        $this->service->startFingerprintEnrollment($token, 1); // "Re-scan both fingers"
        $cmd = $this->poll();

        $this->assertSame('fingerprint', $cmd['command']);
        $this->assertSame($this->scanId($token), $cmd['scan_id']);
        $this->assertEqualsCanonicalizing([20, 21], $cmd['discard_fingerprint_ids']);
    }

    public function test_skipped_and_cancelled_slots_are_wiped_by_the_next_session()
    {
        [$token] = $this->newUserSession('TF-C1');
        $this->scanFinger($token, 1, 20);
        $this->service->resetFingerprints($token);
        $this->service->cancel($token);

        [$next] = $this->newUserSession('TF-C2');
        $this->service->startFingerprintEnrollment($next, 1);

        $this->assertSame([20], $this->poll()['discard_fingerprint_ids']);
    }

    public function test_a_registered_slot_is_never_sent_for_wiping()
    {
        [$token] = $this->newUserSession('TF-REGD');
        $this->scanFinger($token, 1, 20);
        $this->service->startFingerprintEnrollment($token, 1); // discards 20, takes it at once
        $this->poll();

        // Discard 30, then someone registers it before the next command goes out
        $this->scanFinger($token, 1, 30);
        $this->service->resetFingerprints($token);
        Fingerprint::create(['user_id' => $this->admin->id, 'fingerprint_id' => 30, 'status' => 'active', 'registered_at' => now()]);
        $this->service->startFingerprintEnrollment($token, 1);

        $this->assertArrayNotHasKey('discard_fingerprint_ids', $this->poll());
    }

    public function test_old_discards_expire_so_a_reused_slot_is_safe()
    {
        [$token] = $this->newUserSession('TF-EXP');
        $this->scanFinger($token, 1, 20);
        $this->service->resetFingerprints($token);

        $this->travel(11)->minutes();
        $this->service->startFingerprintEnrollment($token, 1);

        $this->assertArrayNotHasKey('discard_fingerprint_ids', $this->poll());
    }

    // ---- either finger unlocks (with card + PIN) ----------------------------------

    public function test_either_registered_finger_unlocks_with_card_and_pin()
    {
        $this->enrollFullUser('TF-DOOR', '4321', 'AA BB CC 02', [22, 23]);

        $this->unlock('AA BB CC 02', 22, '4321')->assertOk()->assertJson(['status' => 'granted']);
        $this->unlock('AA BB CC 02', 23, '4321')->assertOk()->assertJson(['status' => 'granted']);
    }

    public function test_a_finger_that_is_not_one_of_the_two_is_denied()
    {
        $this->enrollFullUser('TF-DENY', '4321', 'AA BB CC 03', [24, 25]);

        // Someone else's finger (the admin's slot 1) with this user's card + PIN
        $this->unlock('AA BB CC 03', 1, '4321')->assertStatus(403)->assertJson(['reason' => 'credential_mismatch']);
        // A slot nobody registered
        $this->unlock('AA BB CC 03', 99, '4321')->assertStatus(403)->assertJson(['reason' => 'fingerprint_not_recognized']);
        // Right finger, wrong PIN; right finger, no card
        $this->unlock('AA BB CC 03', 24, '0000')->assertStatus(403)->assertJson(['reason' => 'pin_incorrect']);
        $this->unlock('', 24, '4321')->assertStatus(403)->assertJson(['reason' => 'missing_factors']);

        $this->assertSame(0, AccessLog::where('door_status', 'unlocked')->where('user_id', User::where('employee_student_id', 'TF-DENY')->value('id'))->count());
    }

    public function test_disabling_one_finger_leaves_the_other_working()
    {
        $user = $this->enrollFullUser('TF-DIS', '4321', 'AA BB CC 04', [26, 27]);
        Fingerprint::where('fingerprint_id', 26)->update(['status' => 'disabled']);

        $this->unlock('AA BB CC 04', 26, '4321')->assertStatus(403);
        $this->unlock('AA BB CC 04', 27, '4321')->assertOk()->assertJson(['status' => 'granted']);
        $this->assertSame([27], $user->fresh()->activeFingerprints->pluck('fingerprint_id')->all());
    }

    public function test_offline_cache_lets_either_finger_unlock_when_the_server_is_down()
    {
        $user  = $this->enrollFullUser('TF-OFF', '4321', 'AA BB CC 05', [28, 29]);
        $entry = collect($this->device()->getJson('/api/offline-sync')->json('data'))->firstWhere('user_id', $user->id);

        $this->assertSame([28, 29], $entry['fingerprint_ids']);
        $this->assertSame(28, $entry['fingerprint_id']); // older firmware
        $this->assertSame('AA BB CC 05', $entry['card_uid']);
        $this->assertNotEmpty($entry['pin_offline_hash']);
    }

    // ---- existing users: scan / replace both fingers (audit #3) -------------------

    private function startReplace(User $user): string
    {
        return $this->actingAs($this->admin)
            ->postJson(route('fingerprints.enroll.start', $user))
            ->assertOk()->json('session_token');
    }

    public function test_existing_user_gets_two_new_fingers_and_the_old_one_stops_working()
    {
        $card  = RfidCard::where('user_id', $this->admin->id)->firstOrFail();
        $token = $this->startReplace($this->admin);

        $this->scanFinger($token, 1, 40);
        $this->scanFinger($token, 2, 41);
        $this->actingAs($this->admin)->postJson(route('fingerprints.enroll.commit'), ['session_token' => $token])
            ->assertOk()->assertJson(['fingerprint_ids' => [40, 41]]);

        $this->assertSame([40, 41], $this->admin->fresh()->fingerprints->pluck('fingerprint_id')->sort()->values()->all());
        // The old template (slot 1) is queued for deletion from the lock
        $this->assertContains(1, Cache::get("trilock_pending_sync_{$this->lock->id}")['deleted_fingerprint_ids']);

        $this->unlock($card->card_uid, 1, '1234')->assertStatus(403);
        $this->unlock($card->card_uid, 40, '1234')->assertOk()->assertJson(['status' => 'granted']);
        $this->unlock($card->card_uid, 41, '1234')->assertOk()->assertJson(['status' => 'granted']);
    }

    public function test_replacement_needs_both_fingers()
    {
        $token = $this->startReplace($this->admin);
        $this->scanFinger($token, 1, 40);

        $this->actingAs($this->admin)->postJson(route('fingerprints.enroll.commit'), ['session_token' => $token])
            ->assertStatus(500)->assertJsonFragment(['message' => 'Scan both fingers before saving (1 of 2 done).']);

        $this->assertSame([1], $this->admin->fresh()->fingerprints->pluck('fingerprint_id')->all());
    }

    public function test_cancelling_a_replacement_keeps_the_user_and_their_fingers()
    {
        $token = $this->startReplace($this->admin);
        $this->scanFinger($token, 1, 40);

        $this->actingAs($this->admin)->postJson(route('fingerprints.enroll.cancel'), ['session_token' => $token])->assertOk();

        $this->assertNotNull($this->admin->fresh());
        $this->assertSame([1], $this->admin->fresh()->fingerprints->pluck('fingerprint_id')->all());
    }

    public function test_replace_session_cannot_be_committed_through_the_wizard()
    {
        $token = $this->startReplace($this->admin);

        $this->expectExceptionMessage('only replaces fingerprints');
        $this->service->commit($token);
    }

    public function test_pages_link_to_the_fingerprint_scan()
    {
        $this->actingAs($this->admin)->get(route('fingerprints.enroll', $this->admin))
            ->assertOk()->assertSee('Save both fingerprints');
        $this->actingAs($this->admin)->get(route('users.index'))
            ->assertOk()->assertSee(route('fingerprints.enroll', $this->admin));
        // The admin has a single finger (slot 1) - flagged as needing a second one
        $this->actingAs($this->admin)->get(route('fingerprints.index'))
            ->assertOk()->assertSee('1 of 2');
    }

    // ---- no typed-in single slots (audit #4) --------------------------------------

    public function test_manual_user_form_no_longer_creates_a_fingerprint()
    {
        $this->actingAs($this->admin)->post(route('users.store'), [
            'employee_student_id' => 'TF-MAN', 'first_name' => 'Manual', 'middle_name' => '', 'last_name' => 'User',
            'email' => 'manual@trilock.lab', 'role' => 'student', 'status' => 'active',
            'fingerprint_id' => 77,
        ])->assertSessionHasNoErrors();

        $user = User::where('employee_student_id', 'TF-MAN')->firstOrFail();
        $this->assertSame(0, $user->fingerprints()->count());
        $this->assertFalse(Fingerprint::where('fingerprint_id', 77)->exists());
    }

    public function test_typed_in_fingerprint_slots_cannot_be_added()
    {
        $this->actingAs($this->admin)->post('/fingerprints', [
            'user_id' => $this->admin->id, 'fingerprint_id' => 77,
        ])->assertStatus(405);

        $this->assertFalse(Fingerprint::where('fingerprint_id', 77)->exists());
    }
}
