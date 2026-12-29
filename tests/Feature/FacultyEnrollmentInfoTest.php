<?php

namespace Tests\Feature;

use App\Models\AccessPin;
use App\Models\Fingerprint;
use App\Models\RfidCard;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** "My Door Enrollment" on the faculty dashboard. */
class FacultyEnrollmentInfoTest extends TestCase
{
    use RefreshDatabase;

    private function faculty(string $name): User
    {
        return User::create(['employee_student_id' => "FAC-{$name}", 'first_name' => $name, 'last_name' => 'Test', 'name' => "{$name} Test",
            'email' => strtolower($name) . '@faculty.test', 'password' => 'engine1843', 'role' => 'faculty', 'status' => 'active']);
    }

    private function enroll(User $user, string $uid, int $slot): void
    {
        RfidCard::create(['user_id' => $user->id, 'card_uid' => $uid, 'status' => 'active', 'assigned_at' => '2026-12-05 09:00:00']);
        foreach ([$slot, $slot + 1] as $id) {
            Fingerprint::create(['user_id' => $user->id, 'fingerprint_id' => $id, 'status' => 'active', 'registered_at' => '2026-12-29 14:32:00']);
        }
        AccessPin::create(['user_id' => $user->id, 'pin_code' => 'HASHED-PIN', 'status' => 'active', 'assigned_at' => '2026-12-29 14:32:00']);
    }

    private function dashboard(User $user)
    {
        $this->withoutVite();

        return $this->actingAs($user->fresh())->get(route('faculty.dashboard'))->assertOk();
    }

    public function test_enrolled_faculty_see_their_own_credentials_but_no_secrets()
    {
        [$ada, $grace] = [$this->faculty('Ada'), $this->faculty('Grace')];
        $this->enroll($ada, 'AA BB CC 01', 201);
        $this->enroll($grace, 'DD EE FF 02', 211);

        $this->dashboard($ada)->assertSee('My Door Enrollment')->assertSee('Ready')
            ->assertSee('Ends in CC 01')->assertSee('2 of 2 fingers')
            ->assertSee('Since Dec 5, 2026')->assertSee('Since Dec 29, 2026')->assertSee('together')
            ->assertSee('RFID bypass')->assertSee('Not allowed')
            ->assertDontSee('AA BB CC 01')->assertDontSee('HASHED-PIN')->assertDontSee('FF 02');
    }

    public function test_missing_credentials_are_named_and_disabled_ones_do_not_count()
    {
        $ada = $this->faculty('Ada');
        $this->dashboard($ada)->assertSee('Incomplete')->assertSee('Missing: RFID card, Fingerprints, PIN');

        $this->enroll($ada, 'AA BB CC 01', 201);
        $ada->rfidCards()->update(['status' => 'lost']);
        $this->dashboard($ada)->assertSee('Incomplete')->assertSee('Missing: RFID card.')->assertDontSee('CC 01');
    }

    public function test_a_bypass_card_alone_is_enough()
    {
        $ada = $this->faculty('Ada');
        RfidCard::create(['user_id' => $ada->id, 'card_uid' => 'AA BB CC 01', 'status' => 'active', 'bypass_mfa' => true, 'assigned_at' => now()]);

        $this->dashboard($ada)->assertSee('Ready')->assertSee('opens the door on its own')->assertDontSee('Incomplete')
            ->assertSee('Allowed')->assertDontSee('Not allowed');

        // Revoked by an admin: back to needing all three
        $ada->rfidCards()->update(['bypass_mfa' => false]);
        $this->dashboard($ada)->assertSee('Not allowed')->assertSee('Incomplete');
    }
}
