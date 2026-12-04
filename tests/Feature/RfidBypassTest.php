<?php

namespace Tests\Feature;

use App\Models\AccessLog;
use App\Models\RfidCard;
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
        $this->actingAs($this->admin)->patch(route('rfid.toggle-bypass', $this->card))->assertRedirect();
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

        $this->actingAs($this->admin)->patch(route('rfid.toggle-bypass', $this->card));
        $this->assertFalse($this->card->fresh()->bypass_mfa);

        $this->tapBypass($this->card->card_uid)->assertStatus(403);
    }

    public function test_unassigned_card_cannot_be_made_a_bypass_card()
    {
        $card = RfidCard::create(['card_uid' => 'DE AD BE EF', 'status' => 'active']);

        $this->actingAs($this->admin)->patch(route('rfid.toggle-bypass', $card))->assertSessionHas('error');
        $this->assertFalse($card->fresh()->bypass_mfa);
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
