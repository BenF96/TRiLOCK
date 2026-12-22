<?php

namespace Tests\Feature;

use App\Models\AccessLog;
use App\Models\Device;
use App\Models\DoorLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class FacultyDashboardTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\TriLockTestSeeder::class);
        Http::fake(['*' => Http::response(['status' => 'ok'], 200)]);
        // Each test registers the door controllers it needs.
        Device::where('device_type', 'esp32_main')->delete();
    }

    private function faculty(string $status = 'active'): User
    {
        return User::create([
            'employee_student_id' => 'FAC-' . uniqid(),
            'first_name'          => 'Ada',
            'last_name'           => 'Lovelace',
            'name'                => 'Ada Lovelace',
            'email'               => uniqid() . '@faculty.test',
            'password'            => 'secret123',
            'role'                => 'faculty',
            'status'              => $status,
        ]);
    }

    private function mainController(array $attrs = []): Device
    {
        return Device::create(array_merge([
            'device_name' => 'Lab Door',
            'device_type' => 'esp32_main',
            'ip_address'  => null,
            'status'      => 'online',
            'last_seen'   => now(),
        ], $attrs));
    }

    // ---- Registration -----------------------------------------------------------------

    public function test_registration_page_renders_and_is_linked_from_login()
    {
        $this->get('/register')->assertOk()->assertSee('Faculty Registration');
        $this->get('/login')->assertOk()->assertSee(route('faculty.register'));
    }

    public function test_registration_creates_a_pending_faculty_account()
    {
        $this->post('/register', [
            'employee_student_id'   => 'FAC-001',
            'first_name'            => 'Grace',
            'last_name'             => 'Hopper',
            'email'                 => 'grace@faculty.test',
            'password'              => 'cobol1959',
            'password_confirmation' => 'cobol1959',
            'accept_terms'          => '1',
            // Attempts to escalate are ignored
            'role'                  => 'admin',
            'status'                => 'active',
        ])->assertRedirect(route('login'))->assertSessionHas('status');

        $user = User::where('email', 'grace@faculty.test')->firstOrFail();
        $this->assertSame('faculty', $user->role);
        $this->assertSame('pending', $user->status);
        $this->assertSame('Grace Hopper', $user->name);
        $this->assertGuest();
    }

    public function test_registration_validates_input()
    {
        $this->faculty()->update(['email' => 'taken@faculty.test']);

        $this->post('/register', [
            'employee_student_id'   => '',
            'first_name'            => 'X',
            'last_name'             => 'Y',
            'email'                 => 'taken@faculty.test',
            'password'              => 'short',
            'password_confirmation' => 'different',
        ])->assertSessionHasErrors(['employee_student_id', 'email', 'password']);
    }

    public function test_pending_faculty_cannot_sign_in_until_approved()
    {
        $user = $this->faculty('inactive');

        $this->post('/login', ['email' => $user->email, 'password' => 'secret123'])
            ->assertSessionHasErrors('email');
        $this->assertGuest();

        $user->update(['status' => 'active']);

        $this->post('/login', ['email' => $user->email, 'password' => 'secret123'])
            ->assertRedirect(route('faculty.dashboard'));
        $this->assertAuthenticatedAs($user);
    }

    public function test_admin_users_page_flags_pending_faculty()
    {
        $this->faculty('pending');
        $admin = User::where('role', 'admin')->first();

        $this->actingAs($admin)->get('/users')->assertOk()->assertSee('awaiting approval');
    }

    // ---- Access separation ------------------------------------------------------------

    public function test_faculty_cannot_open_admin_pages_but_stays_signed_in()
    {
        $user = $this->faculty();

        $this->actingAs($user)->get('/dashboard')->assertRedirect(route('faculty.dashboard'));
        $this->actingAs($user)->post('/door/lock')->assertRedirect(route('faculty.dashboard'));
        $this->assertAuthenticatedAs($user);
    }

    public function test_students_and_guests_cannot_use_the_faculty_dashboard()
    {
        $this->get('/faculty/dashboard')->assertRedirect(route('login'));
        $this->post('/faculty/unlock')->assertRedirect(route('login'));

        $student = $this->faculty();
        $student->update(['role' => 'student']);
        $this->actingAs($student)->get('/faculty/dashboard')->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_admin_is_sent_to_the_admin_console()
    {
        $admin = User::where('role', 'admin')->first();
        $this->actingAs($admin)->get('/faculty/dashboard')->assertRedirect(route('dashboard'));
    }

    public function test_deactivated_faculty_is_signed_out()
    {
        $user = $this->faculty();
        $user->update(['status' => 'inactive']);

        $this->actingAs($user)->post('/faculty/unlock')->assertRedirect(route('login'));
        $this->assertGuest();
        $this->assertSame(0, AccessLog::count());
    }

    // ---- Dashboard + unlock -----------------------------------------------------------

    public function test_dashboard_and_status_render_without_leaking_device_ips()
    {
        $this->mainController(['ip_address' => '192.168.1.50']);
        $user = $this->faculty();

        $this->actingAs($user)->get('/faculty/dashboard')
            ->assertOk()->assertSee('Unlock Door')->assertDontSee('192.168.1.50');

        $this->actingAs($user)->getJson('/faculty/status')
            ->assertOk()
            ->assertJsonStructure(['door_status', 'door_live', 'devices' => [['id', 'name', 'status']]])
            ->assertJsonMissingPath('devices.0.ip_address');
    }

    public function test_faculty_unlock_queues_command_and_is_logged()
    {
        $device = $this->mainController();
        $user = $this->faculty();

        $this->actingAs($user)->post('/faculty/unlock')
            ->assertRedirect()->assertSessionHas('success');

        $this->assertSame('unlock', Cache::get("trilock_pending_command_{$device->id}")['command']);

        $log = AccessLog::latest('id')->first();
        $this->assertSame($user->id, $log->user_id);
        $this->assertSame('manual_remote', $log->authentication_method);
        $this->assertSame($device->id, $log->device_id);

        $this->assertStringContainsString('Faculty Ada Lovelace', DoorLog::latest('id')->first()->remarks);
    }

    public function test_faculty_unlock_pushes_directly_over_lan_when_reachable()
    {
        $device = $this->mainController(['ip_address' => '192.168.1.50']);

        $this->actingAs($this->faculty())->post('/faculty/unlock')->assertSessionHas('success');

        Http::assertSent(fn ($request) => $request->url() === 'http://192.168.1.50:8080/unlock'
            && $request->hasHeader('X-Device-Token'));
        // Delivered directly, so the heartbeat queue copy is dropped
        $this->assertNull(Cache::get("trilock_pending_command_{$device->id}"));
    }

    public function test_multiple_doors_require_a_choice()
    {
        $this->mainController(['device_name' => 'Door A']);
        $b = $this->mainController(['device_name' => 'Door B']);
        $user = $this->faculty();

        $this->actingAs($user)->post('/faculty/unlock')->assertSessionHasErrors('device_id');
        $this->assertSame(0, AccessLog::count());

        $this->actingAs($user)->post('/faculty/unlock', ['device_id' => $b->id])->assertSessionHas('success');
        $this->assertSame($b->id, AccessLog::latest('id')->first()->device_id);
    }

    public function test_unlock_without_a_registered_controller_is_refused()
    {
        $this->actingAs($this->faculty())->post('/faculty/unlock')->assertSessionHas('error');
        $this->assertSame(0, AccessLog::count());
    }
}
