<?php

namespace Tests\Feature;

use App\Models\AccessLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** The faculty Unlocks page lists unlocks made at the door as well as from the dashboard. */
class FacultyRecentUnlocksTest extends TestCase
{
    use RefreshDatabase;

    private function faculty(string $name): User
    {
        return User::create(['employee_student_id' => "FAC-{$name}", 'first_name' => $name, 'last_name' => 'Test', 'name' => "{$name} Test",
            'email' => strtolower($name) . '@faculty.test', 'password' => 'engine1843', 'role' => 'faculty', 'status' => 'active']);
    }

    private function log(User $user, string $method, string $time, array $extra = []): void
    {
        AccessLog::create($extra + ['user_id' => $user->id, 'authentication_method' => $method, 'access_type' => 'entry',
            'door_status' => 'unlocked', 'date' => '2026-12-29', 'time' => $time]);
    }

    public function test_door_entries_are_listed_and_do_not_affect_the_unlock_button()
    {
        $this->withoutVite();
        [$ada, $grace] = [$this->faculty('Ada'), $this->faculty('Grace')];
        $this->log($ada, 'manual_remote', '08:00:00');
        $this->log($ada, 'multi_factor', '14:42:30');
        $this->log($ada, 'rfid_bypass', '15:00:00');
        $this->log($ada, 'unauthorized', '16:00:00', ['access_type' => 'denied', 'door_status' => 'locked', 'denial_reason' => 'pin_incorrect']);
        $this->log($ada, 'multi_factor_offline', '09:00:00'); // reported late by a lock that was offline
        $this->log($grace, 'multi_factor', '17:00:00');

        $json = $this->actingAs($ada)->getJson(route('faculty.unlocks'))->assertOk()->assertJsonCount(5, 'items')->json();

        $this->assertSame(['4:00:00 PM', '3:00:00 PM', '2:42:30 PM', '9:00:00 AM', '8:00:00 AM'], array_column($json['items'], 'at'));
        $this->assertSame(['Attempt at the door', 'Bypass card', 'Card + fingerprint + PIN', 'Card + fingerprint + PIN (offline)', 'Remote unlock (dashboard)'],
            array_column($json['items'], 'how'));
        $this->assertSame(['denied', 'Denied', 'Incorrect PIN'], [$json['items'][0]['state'], $json['items'][0]['label'], $json['items'][0]['reason']]);
        $this->assertSame('Unlocked', $json['items'][2]['label']);
        $this->getJson(route('faculty.status'))->assertJsonPath('last_unlock.at', '8:00:00 AM'); // dashboard unlocks only

        $this->get(route('faculty.unlocks'))->assertOk()->assertSee('My Recent Unlocks')->assertSee('Bypass card');
    }

    public function test_no_dashboard_unlock_yet_means_no_last_unlock()
    {
        $ada = $this->faculty('Ada');
        $this->log($ada, 'multi_factor', '14:42:30');

        $this->actingAs($ada)->getJson(route('faculty.status'))->assertJsonPath('last_unlock', null);
        $this->getJson(route('faculty.unlocks'))->assertJsonCount(1, 'items');
    }
}
