<?php

namespace Tests\Feature;

use App\Models\AccessLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** "My Camera Feed" on the faculty dashboard: their own door photos and nobody else's. */
class FacultyCameraFeedTest extends TestCase
{
    use RefreshDatabase;

    private function faculty(string $name): User
    {
        return User::create(['employee_student_id' => "FAC-{$name}", 'first_name' => $name, 'last_name' => 'Test', 'name' => "{$name} Test",
            'email' => strtolower($name) . '@faculty.test', 'password' => 'engine1843', 'role' => 'faculty', 'status' => 'active']);
    }

    private function log(?User $user, ?string $image, string $type = 'entry', ?string $reason = null): AccessLog
    {
        return AccessLog::create(['user_id' => $user?->id, 'authentication_method' => 'multi_factor', 'access_type' => $type, 'denial_reason' => $reason,
            'captured_image' => $image ? "https://img.test/{$image}.jpg" : null, 'door_status' => 'unlocked', 'date' => now()->toDateString(), 'time' => now()->toTimeString()]);
    }

    public function test_faculty_see_only_photos_of_their_own_attempts()
    {
        $this->withoutVite();
        [$ada, $grace] = [$this->faculty('Ada'), $this->faculty('Grace')];
        $this->log($ada, 'ada-in');
        $this->log($ada, null);
        $this->log($ada, 'ada-denied', 'denied', 'pin_incorrect');
        $this->log($grace, 'grace-in');
        $this->log(null, 'stranger', 'denied', 'rfid_not_recognized');

        $this->actingAs($ada)->get(route('faculty.dashboard'))->assertOk()->assertSee('My Camera Feed')
            ->assertSee('ada-in')->assertDontSee('grace-in')->assertDontSee('stranger');

        $this->getJson(route('faculty.status'))->assertOk()->assertJsonCount(2, 'captures')
            ->assertJsonPath('captures.0.url', 'https://img.test/ada-denied.jpg')
            ->assertJsonPath('captures.0.reason', 'Incorrect PIN')->assertJsonPath('captures.0.granted', false)
            ->assertJsonPath('captures.1.granted', true);
        $this->get(route('camera.index'))->assertRedirect(); // everyone's photos stay admin-only
    }

    public function test_feed_keeps_to_the_latest_eight()
    {
        $ada = $this->faculty('Ada');
        foreach (range(1, 10) as $i) {
            $this->log($ada, "p{$i}");
        }
        $this->actingAs($ada)->getJson(route('faculty.status'))->assertJsonCount(8, 'captures')
            ->assertJsonPath('captures.0.url', 'https://img.test/p10.jpg');
    }
}
