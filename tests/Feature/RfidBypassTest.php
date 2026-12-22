<?php

namespace Tests\Feature;

use App\Models\AccessLog;
use App\Models\RfidCard;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Admin bypass cards: a flagged card unlocks on an RFID tap alone. The normal
 * RFID + fingerprint + PIN flow stays in place for every other card.
 */
class RfidBypassTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private RfidCard $card;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\TriLockTestSeeder::class);

        $this->admin = User::where('role', 'admin')->firstOrFail();
        $this->card  = RfidCard::where('status', 'active')->whereNotNull('user_id')->firstOrFail();
    }

    private function tapBypass(string $uid)
    {
        return $this->withHeader('X-Device-Token', config('trilock.device_api_key'))
            ->postJson('/api/access', ['auth_method' => 'rfid_bypass', 'access_type' => 'entry', 'card_uid' => $uid]);
    }

    public function test_ordinary_card_cannot_use_the_bypass_path()
    {
        $this->tapBypass($this->card->card_uid)
            ->assertStatus(403)
            ->assertJson(['status' => 'denied', 'reason' => 'bypass_not_authorized']);
    }

    public function test_admin_can_grant_bypass_and_card_then_unlocks_alone()
    {
        $this->actingAs($this->admin)->get(route('bypass.index'))->assertOk()->assertSee('RFID Bypass Access');

        $this->actingAs($this->admin)->post(route('bypass.store'), ['user_id' => $this->card->user_id])->assertRedirect();
        $this->assertTrue($this->card->fresh()->bypass_mfa);

        $this->tapBypass($this->card->card_uid)->assertOk()->assertJson(['status' => 'granted']);
        $this->assertDatabaseHas('access_logs', ['user_id' => $this->card->user_id, 'authentication_method' => 'rfid_bypass', 'access_type' => 'entry']);

        // Listed for the lock's offline cache
        $this->withHeader('X-Device-Token', config('trilock.device_api_key'))
            ->getJson('/api/offline-sync')
            ->assertOk()
            ->assertJsonFragment(['card_uid' => $this->card->card_uid, 'user_id' => $this->card->user_id]);
    }

    public function test_revoking_bypass_restores_full_verification()
    {
        $this->card->update(['bypass_mfa' => true]);

        $this->actingAs($this->admin)->delete(route('bypass.destroy', $this->card));
        $this->assertFalse($this->card->fresh()->bypass_mfa);

        $this->tapBypass($this->card->card_uid)->assertStatus(403);
    }

    public function test_user_without_active_card_cannot_be_registered()
    {
        $user = User::factory()->create(['status' => 'active']);

        $this->actingAs($this->admin)->post(route('bypass.store'), ['user_id' => $user->id])->assertSessionHas('error');
        $this->assertSame(0, RfidCard::where('bypass_mfa', true)->count());
    }

    public function test_registration_is_blocked_at_the_admin_set_limit()
    {
        $this->actingAs($this->admin)->post(route('bypass.limit'), ['bypass_user_limit' => 0])->assertSessionHas('success');
        $this->assertSame(0, Setting::getSettings()->bypass_user_limit);

        $this->actingAs($this->admin)->post(route('bypass.store'), ['user_id' => $this->card->user_id])->assertSessionHas('error');
        $this->assertFalse($this->card->fresh()->bypass_mfa);

        $this->actingAs($this->admin)->post(route('bypass.limit'), ['bypass_user_limit' => 1]);
        $this->actingAs($this->admin)->post(route('bypass.store'), ['user_id' => $this->card->user_id]);
        $this->assertTrue($this->card->fresh()->bypass_mfa);
    }

    public function test_limit_cannot_be_lowered_below_registered_users()
    {
        $this->card->update(['bypass_mfa' => true]);

        $this->actingAs($this->admin)->post(route('bypass.limit'), ['bypass_user_limit' => 0])->assertSessionHas('error');
        $this->assertSame(3, Setting::getSettings()->bypass_user_limit);
    }

    private function scanOnReader(string $uid): string
    {
        $service = app(\App\Services\EnrollmentService::class);
        $token = $service->startSession($this->admin->id, \App\Models\Device::where('device_type', 'esp32_main')->value('id'));
        $service->receiveRfidResult($token, $uid);

        return $token;
    }

    private array $newUser = [
        'employee_student_id' => 'BYP-0001',
        'first_name'          => 'Bypass',
        'last_name'           => 'Visitor',
        'email'               => 'bypass.visitor@example.com',
        'role'                => 'faculty',
    ];

    public function test_enrolling_creates_a_new_user_with_only_a_bypass_card()
    {
        $this->actingAs($this->admin)
            ->postJson(route('bypass.enroll'), [...$this->newUser, 'check_only' => true])
            ->assertOk();
        $this->assertFalse(User::where('email', $this->newUser['email'])->exists()); // check_only saves nothing

        $token = $this->scanOnReader('11 22 33 44');

        $this->actingAs($this->admin)
            ->postJson(route('bypass.enroll'), [...$this->newUser, 'session_token' => $token])
            ->assertOk()->assertJson(['status' => 'ok', 'card_uid' => '11 22 33 44']);

        $user = User::where('email', $this->newUser['email'])->firstOrFail();
        $this->assertSame('active', $user->status);
        $this->assertSame('11 22 33 44', $user->activeRfidCard->card_uid);
        $this->assertTrue($user->activeRfidCard->bypass_mfa);
        $this->assertSame(0, $user->fingerprints()->count());
        $this->assertSame(0, $user->accessPins()->count());

        $this->tapBypass('11 22 33 44')->assertOk()->assertJson(['status' => 'granted', 'user' => ['id' => $user->id]]);
    }

    public function test_enrollment_is_refused_without_a_scan_over_the_limit_or_with_taken_details()
    {
        $service = app(\App\Services\EnrollmentService::class);
        $token = $service->startSession($this->admin->id, \App\Models\Device::where('device_type', 'esp32_main')->value('id'));

        // No card scanned in this session
        $this->actingAs($this->admin)
            ->postJson(route('bypass.enroll'), [...$this->newUser, 'session_token' => $token])
            ->assertStatus(422);

        // Email already in use
        $this->actingAs($this->admin)
            ->postJson(route('bypass.enroll'), [...$this->newUser, 'email' => $this->admin->email, 'check_only' => true])
            ->assertStatus(422);

        // Limit reached
        Setting::getSettings()->update(['bypass_user_limit' => 0]);
        $token = $this->scanOnReader('55 66 77 88');
        $this->actingAs($this->admin)
            ->postJson(route('bypass.enroll'), [...$this->newUser, 'session_token' => $token])
            ->assertStatus(422);

        $this->assertFalse(User::where('email', $this->newUser['email'])->exists());
        $this->assertFalse(RfidCard::where('card_uid', '55 66 77 88')->exists());
    }

    public function test_disabled_or_lost_bypass_card_is_denied()
    {
        $this->card->update(['bypass_mfa' => true]);
        $this->actingAs($this->admin)->patch(route('rfid.mark-lost', $this->card));

        $this->assertFalse($this->card->fresh()->bypass_mfa);
        $this->tapBypass($this->card->card_uid)->assertStatus(403);
    }

    public function test_offline_bypass_grant_is_backfilled_as_bypass()
    {
        $this->card->update(['bypass_mfa' => true]);

        $this->withHeader('X-Device-Token', config('trilock.device_api_key'))
            ->postJson('/api/access/offline-log', [
                'device_id'   => \App\Models\Device::firstOrFail()->id,
                'user_id'     => $this->card->user_id,
                'card_uid'    => $this->card->card_uid,
                'auth_method' => 'rfid_bypass',
            ])->assertOk();

        $this->assertSame('rfid_bypass_offline', AccessLog::latest('id')->value('authentication_method'));
        $this->assertStringNotContainsString('WARNING', \App\Models\DoorLog::latest('id')->value('remarks'));
    }

    /** The retired single/two-factor methods must not grant - they skipped the bypass flag. */
    public function test_retired_partial_factor_methods_never_grant()
    {
        $fp = \App\Models\Fingerprint::where('user_id', $this->card->user_id)->where('status', 'active')->first();

        foreach ([
            ['auth_method' => 'rfid', 'card_uid' => $this->card->card_uid],
            ['auth_method' => 'fingerprint', 'fingerprint_id' => $fp?->fingerprint_id ?? 1],
            ['auth_method' => 'pin', 'pin_code' => '1234'],
            ['auth_method' => 'rfid_fingerprint', 'card_uid' => $this->card->card_uid, 'fingerprint_id' => $fp?->fingerprint_id ?? 1],
        ] as $payload) {
            $this->withHeader('X-Device-Token', config('trilock.device_api_key'))
                ->postJson('/api/access', $payload)
                ->assertStatus(403)
                ->assertJson(['status' => 'denied', 'reason' => 'missing_factors']);
        }

        $this->assertFalse(AccessLog::where('access_type', 'entry')->exists());
    }

    public function test_offline_bypass_backfill_is_rejected_for_a_card_of_another_user()
    {
        $other = User::create([
            'employee_student_id' => 'OTHER-001', 'first_name' => 'Other', 'last_name' => 'Person',
            'name' => 'Other Person', 'email' => 'other.person@example.com',
            'password' => bcrypt('x'), 'role' => 'student', 'status' => 'active',
        ]);
        $before = AccessLog::count();

        $this->withHeader('X-Device-Token', config('trilock.device_api_key'))
            ->postJson('/api/access/offline-log', [
                'device_id'   => \App\Models\Device::firstOrFail()->id,
                'user_id'     => $other->id,
                'card_uid'    => $this->card->card_uid,
                'auth_method' => 'rfid_bypass',
            ])->assertStatus(422);

        $this->assertSame($before, AccessLog::count());
    }

    public function test_offline_bypass_backfill_requires_the_card()
    {
        $this->withHeader('X-Device-Token', config('trilock.device_api_key'))
            ->postJson('/api/access/offline-log', [
                'device_id'   => \App\Models\Device::firstOrFail()->id,
                'user_id'     => $this->card->user_id,
                'auth_method' => 'rfid_bypass',
            ])->assertStatus(422);
    }

    public function test_offline_bypass_backfill_for_a_since_revoked_card_is_recorded_and_flagged()
    {
        // Not a bypass card (any more) - the tap still happened, so it's kept, but flagged
        $this->withHeader('X-Device-Token', config('trilock.device_api_key'))
            ->postJson('/api/access/offline-log', [
                'device_id'   => \App\Models\Device::firstOrFail()->id,
                'user_id'     => $this->card->user_id,
                'card_uid'    => $this->card->card_uid,
                'auth_method' => 'rfid_bypass',
            ])->assertOk();

        $this->assertSame('rfid_bypass_offline', AccessLog::latest('id')->value('authentication_method'));
        $this->assertStringContainsString('no longer an authorized bypass card', \App\Models\DoorLog::latest('id')->value('remarks'));
    }

    public function test_disabling_a_bypass_card_revokes_bypass_and_re_enabling_does_not_restore_it()
    {
        $this->card->update(['bypass_mfa' => true]);

        $this->actingAs($this->admin)->patch(route('rfid.toggle-status', $this->card));
        $this->assertSame('disabled', $this->card->fresh()->status);
        $this->assertFalse($this->card->fresh()->bypass_mfa);

        $this->actingAs($this->admin)->patch(route('rfid.toggle-status', $this->card));
        $this->assertSame('active', $this->card->fresh()->status);
        $this->assertFalse($this->card->fresh()->bypass_mfa);

        $this->tapBypass($this->card->card_uid)->assertStatus(403)->assertJson(['reason' => 'bypass_not_authorized']);
    }

    public function test_assigning_a_replacement_card_revokes_bypass_on_the_old_one()
    {
        $this->card->update(['bypass_mfa' => true]);
        $replacement = RfidCard::create(['card_uid' => '9A 8B 7C 6D', 'status' => 'active']);

        $this->actingAs($this->admin)->post(route('rfid.assign', $replacement), ['user_id' => $this->card->user_id]);

        $old = $this->card->fresh();
        $this->assertSame('disabled', $old->status);
        $this->assertFalse($old->bypass_mfa);
        $this->assertFalse($replacement->fresh()->bypass_mfa);
    }
}
