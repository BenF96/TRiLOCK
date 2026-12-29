<?php

namespace Tests\Feature;

use App\Models\AccessLog;
use App\Models\Device;
use App\Models\DoorLog;
use App\Models\User;
use App\Support\DoorState;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Remote unlocks reaching the lock right away (/api/commands/wait), and faculty history for admins. */
class LiveUnlockTest extends TestCase
{
    use RefreshDatabase;

    private Device $door;
    private User $faculty;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(\Database\Seeders\TriLockTestSeeder::class);
        Http::fake(['*' => Http::response([], 200)]);
        Device::where('device_type', 'esp32_main')->delete();
        $this->door = Device::create(['device_name' => 'Lab Door', 'device_type' => 'esp32_main',
            'ip_address' => '10.0.0.5', 'status' => 'online', 'last_seen' => now()]);
        $this->faculty = $this->makeFaculty('Ada', 'Lovelace');
    }

    private function makeFaculty(string $first, string $last): User
    {
        return User::create(['employee_student_id' => "FAC-{$first}", 'first_name' => $first, 'last_name' => $last,
            'name' => "{$first} {$last}", 'email' => strtolower($first).'@faculty.test', 'password' => 'secret123',
            'role' => 'faculty', 'status' => 'active']);
    }

    private function wait(array $query = [])
    {
        return $this->withHeader('X-Device-Token', config('trilock.device_api_key'))
            ->getJson('/api/commands/wait?'.http_build_query($query + ['device_id' => $this->door->id, 'wait' => 0]));
    }

    private function unlock()
    {
        return $this->actingAs($this->faculty)->postJson('/faculty/unlock');
    }

    public function test_waiting_lock_gets_the_unlock_and_it_counts_only_once_confirmed()
    {
        $this->wait()->assertOk()->assertJsonPath('command', null);

        $this->unlock()->assertOk()->assertJsonPath('last_unlock.state', 'pending')->assertJsonPath('recent.0.state', 'pending');
        Http::assertNothingSent(); // no LAN push to sit through while the lock is waiting

        $id = $this->wait()->assertJsonPath('command', 'unlock')->json('command_id');
        $this->assertNotEmpty($id);
        $this->assertSame('pending', AccessLog::latest('id')->value('door_status'));

        // The reply got lost: the same command is offered again, under the same id
        $this->wait()->assertJsonPath('command_id', $id);

        $this->wait(['ack' => $id])->assertJsonPath('command', null);
        $this->assertSame('unlocked', AccessLog::latest('id')->value('door_status'));
        $this->assertSame('unlocked', DoorState::statusFor($this->door->id));
        $this->wait(['ack' => $id]);
        $this->assertSame(1, DoorLog::where('status', 'unlocked')->count());
        $this->actingAs($this->faculty)->getJson('/faculty/status')->assertJsonPath('last_unlock.state', 'unlocked');
    }

    public function test_confirming_an_old_command_does_not_swallow_a_newer_one()
    {
        $this->wait();
        $this->unlock();
        $old = $this->wait()->json('command_id');
        $this->flushSession();
        $this->actingAs(User::where('role', 'admin')->first())->post('/door/lock');

        $this->wait(['ack' => $old])->assertJsonPath('command', 'lock');
    }

    public function test_heartbeat_is_still_a_fallback_and_shares_the_command_id()
    {
        $this->wait();
        $this->unlock();
        $id = $this->wait()->json('command_id');

        $this->postJson('/api/heartbeat', ['device_id' => $this->door->id])
            ->assertJsonPath('pending_command', 'unlock')->assertJsonPath('command_id', $id);
        $this->wait(['ack' => $id])->assertJsonPath('command', null);
        $this->assertSame(1, DoorLog::where('status', 'unlocked')->count());
    }

    public function test_wait_holds_the_request_open_and_requires_a_known_device()
    {
        $start = microtime(true);
        $this->wait(['wait' => 1])->assertOk()->assertJsonPath('command', null);
        $this->assertGreaterThan(0.9, microtime(true) - $start);

        $this->wait(['device_id' => 999999])->assertNotFound();
        $this->flushHeaders()->getJson('/api/commands/wait?device_id='.$this->door->id)->assertUnauthorized();
    }

    public function test_refused_unlock_is_explained_in_json()
    {
        $this->door->update(['last_seen' => now()->subMinutes(5)]);

        $this->unlock()->assertStatus(409)->assertJsonPath('message', fn ($m) => str_contains($m, 'offline'));
        $this->assertSame(0, AccessLog::count());
    }

    // ---- Admin: faculty history -----------------------------------------------------------

    private function log(User $user, array $attrs = []): AccessLog
    {
        return AccessLog::create($attrs + ['user_id' => $user->id, 'authentication_method' => 'manual_remote',
            'access_type' => 'entry', 'door_status' => 'unlocked', 'date' => now()->toDateString(),
            'time' => now()->toTimeString(), 'device_id' => $this->door->id, 'remote_ip' => '203.0.113.7']);
    }

    public function test_admin_sees_and_filters_faculty_history()
    {
        $admin = User::where('role', 'admin')->first();
        $grace = $this->makeFaculty('Grace', 'Hopper');
        $this->log($this->faculty);
        $this->log($grace, ['authentication_method' => 'multi_factor', 'remote_ip' => '203.0.113.8']);
        $this->log($grace, ['access_type' => 'denied', 'door_status' => 'locked', 'authentication_method' => 'multi_factor',
            'remote_ip' => '203.0.113.9', 'date' => now()->subDays(10)->toDateString()]);
        $this->log($admin, ['remote_ip' => '203.0.113.99']); // not faculty

        $see = function (array $query, array $yes, array $no) use ($admin) {
            $r = $this->actingAs($admin)->get(route('faculty-manage.history', $query))->assertOk();
            foreach ($yes as $ip) $r->assertSee("203.0.113.$ip<", false);
            foreach ($no as $ip) $r->assertDontSee("203.0.113.$ip<", false);
        };
        $see([], [7, 8, 9], [99]);
        $see(['faculty' => $grace->id], [8, 9], [7]);
        $see(['type' => 'remote'], [7], [8, 9]);
        $see(['type' => 'door'], [8, 9], [7]);
        $see(['result' => 'unlocked'], [7, 8], [9]);
        $see(['result' => 'denied'], [9], [7, 8]);
        $see(['from' => now()->subDay()->toDateString()], [7, 8], [9]);
        $see(['to' => now()->subDay()->toDateString()], [9], [7, 8]);

        $this->actingAs($admin)->get(route('faculty-manage.index', ['tab' => 'active']))
            ->assertSee(route('faculty-manage.history', ['faculty' => $grace->id]));
    }

    public function test_faculty_cannot_open_the_admin_history()
    {
        $this->actingAs($this->faculty)->get(route('faculty-manage.history'))->assertRedirect(route('faculty.dashboard'));
    }
}
