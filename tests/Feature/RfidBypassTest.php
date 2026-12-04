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

    public function test_enrolling_a_scanned_card_makes_it_the_users_bypass_card()
    {
        $token = $this->scanOnReader('11 22 33 44');

        $this->actingAs($this->admin)
            ->postJson(route('bypass.enroll'), ['session_token' => $token, 'user_id' => $this->card->user_id])
            ->assertOk()->assertJson(['status' => 'ok', 'card_uid' => '11 22 33 44']);

        $new = RfidCard::where('card_uid', '11 22 33 44')->firstOrFail();
        $this->assertTrue($new->bypass_mfa);
        $this->assertSame($this->card->user_id, $new->user_id);
        $this->assertSame('disabled', $this->card->fresh()->status); // old card replaced

        $this->tapBypass('11 22 33 44')->assertOk()->assertJson(['status' => 'granted']);
    }

    public function test_enrollment_without_a_scanned_card_or_over_the_limit_is_refused()
    {
        $service = app(\App\Services\EnrollmentService::class);
        $token = $service->startSession($this->admin->id, \App\Models\Device::where('device_type', 'esp32_main')->value('id'));

        $this->actingAs($this->admin)
            ->postJson(route('bypass.enroll'), ['session_token' => $token, 'user_id' => $this->card->user_id])
            ->assertStatus(422);

        Setting::getSettings()->update(['bypass_user_limit' => 0]);
        $token = $this->scanOnReader('55 66 77 88');

        $this->actingAs($this->admin)
            ->postJson(route('bypass.enroll'), ['session_token' => $token, 'user_id' => $this->card->user_id])
            ->assertStatus(422);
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
        $this->withHeader('X-Device-Token', config('trilock.device_api_key'))
            ->postJson('/api/access/offline-log', [
                'device_id'   => \App\Models\Device::firstOrFail()->id,
                'user_id'     => $this->card->user_id,
                'card_uid'    => $this->card->card_uid,
                'auth_method' => 'rfid_bypass',
            ])->assertOk();

        $this->assertSame('rfid_bypass_offline', AccessLog::latest('id')->value('authentication_method'));
    }
}
