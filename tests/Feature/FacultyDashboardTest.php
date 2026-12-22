<?php

namespace Tests\Feature;

use App\Models\AccessLog;
use App\Models\Device;
use App\Models\DoorLog;
use App\Models\User;
use App\Support\DoorState;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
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
            ->assertJsonStructure(['devices' => [['id', 'name', 'status', 'door_status']], 'last_unlock'])
            ->assertJsonMissingPath('devices.0.ip_address');
    }

    private function heartbeat(Device $device): void
    {
        $this->withHeader('X-Device-Token', config('trilock.device_api_key'))
            ->postJson('/api/heartbeat', ['device_id' => $device->id])->assertOk();
    }

    public function test_queued_unlock_is_pending_until_the_lock_picks_it_up()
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
        $this->assertSame('pending', $log->door_status);
        $this->assertSame('127.0.0.1', $log->remote_ip);
        $this->assertSame(0, DoorLog::where('status', 'unlocked')->count()); // nothing happened yet

        $this->heartbeat($device); // the lock checks in and receives the unlock

        $this->assertSame('unlocked', $log->fresh()->door_status);
        $remarks = DoorLog::where('status', 'unlocked')->latest('id')->value('remarks');
        $this->assertStringContainsString('Faculty Ada Lovelace', $remarks);
        $this->assertStringContainsString('IP 127.0.0.1', $remarks);
        $this->actingAs($user)->getJson('/faculty/status')->assertJsonPath('last_unlock.state', 'unlocked');
    }

    public function test_unlock_the_lock_never_picks_up_is_marked_not_delivered()
    {
        $this->mainController();
        $user = $this->faculty();
        $this->actingAs($user)->post('/faculty/unlock')->assertSessionHas('success');

        $this->travel(70)->seconds(); // command expired, lock never checked in
        Cache::flush();

        $this->actingAs($user)->getJson('/faculty/status')
            ->assertJsonPath('last_unlock.state', 'not_delivered')
            ->assertJsonPath('last_unlock.label', 'Not delivered');
        $this->assertSame('not_delivered', AccessLog::latest('id')->value('door_status'));
        $this->assertSame(0, DoorLog::where('status', 'unlocked')->count());
    }

    public function test_offline_controller_is_not_sent_an_unlock()
    {
        $device = $this->mainController(['last_seen' => now()->subMinutes(5)]);

        $this->actingAs($this->faculty())->post('/faculty/unlock')
            ->assertSessionHas('error', fn ($m) => str_contains($m, 'offline'));

        $this->assertNull(Cache::get("trilock_pending_command_{$device->id}"));
        $this->assertSame(0, AccessLog::count());
    }

    public function test_pending_admin_lock_is_not_overridden_by_a_faculty_unlock()
    {
        $device = $this->mainController();
        $admin = User::where('role', 'admin')->first();
        $this->actingAs($admin)->post('/door/lock')->assertSessionHas('success');

        $this->flushSession(); // next request is the faculty member's own browser
        $this->actingAs($this->faculty())->post('/faculty/unlock')
            ->assertSessionHas('error', fn ($m) => str_contains($m, 'administrator just locked'));

        $this->assertSame('lock', Cache::get("trilock_pending_command_{$device->id}")['command']);
        $this->assertSame(0, AccessLog::count());
    }

    public function test_unlock_replaced_by_an_admin_lock_is_recorded_as_not_delivered()
    {
        $this->mainController();
        $this->actingAs($this->faculty())->post('/faculty/unlock');
        $log = AccessLog::latest('id')->first();

        $this->flushSession();
        $this->actingAs(User::where('role', 'admin')->first())->post('/door/lock');

        $this->assertSame('not_delivered', $log->fresh()->door_status);
    }

    public function test_each_door_shows_its_own_status()
    {
        $a = $this->mainController(['device_name' => 'Door A']);
        $b = $this->mainController(['device_name' => 'Door B']);
        DoorState::record($a->id, ['door_closed' => true, 'lock' => 'locked']);
        DoorState::record($b->id, ['door_closed' => false, 'lock' => 'unlocked']);

        $devices = collect($this->actingAs($this->faculty())->getJson('/faculty/status')->json('devices'))->keyBy('name');

        $this->assertSame('locked', $devices['Door A']['door_status']);
        $this->assertSame('opened', $devices['Door B']['door_status']);
    }

    public function test_faculty_unlock_pushes_directly_over_lan_when_reachable()
    {
        $device = $this->mainController(['ip_address' => '192.168.1.50']);

        $this->actingAs($this->faculty())->post('/faculty/unlock')->assertSessionHas('success');

        Http::assertSent(fn ($request) => $request->url() === 'http://192.168.1.50:8080/unlock'
            && $request->hasHeader('X-Device-Token'));
        // Delivered directly, so the heartbeat queue copy is dropped
        $this->assertNull(Cache::get("trilock_pending_command_{$device->id}"));
        // ...and the lock acknowledged it, so it counts as unlocked straight away
        $this->assertSame('unlocked', AccessLog::latest('id')->value('door_status'));
        $this->assertSame(1, DoorLog::where('status', 'unlocked')->count());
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

    // ---- Expired session ----------------------------------------------------------------

    public function test_status_poll_after_sign_out_reports_unauthenticated()
    {
        $this->getJson('/faculty/status')->assertStatus(401);
        $this->actingAs($this->faculty('inactive'))->getJson('/faculty/status')->assertStatus(403);
    }

    public function test_expired_page_goes_back_with_a_message_instead_of_419()
    {
        Route::middleware('web')->post('/_test/expired', fn () => abort(419));

        $this->actingAs($this->faculty())->from('/faculty/dashboard')->post('/_test/expired')
            ->assertRedirect('/faculty/dashboard')->assertSessionHas('error');

        auth()->logout();
        $this->post('/_test/expired')->assertRedirect(route('login'))->assertSessionHasErrors('email');
    }

    // ---- Account ------------------------------------------------------------------------

    public function test_dashboard_links_to_the_account_page()
    {
        $this->mainController();
        $user = $this->faculty();

        $this->actingAs($user)->get('/faculty/dashboard')->assertSee(route('faculty.account'));
        $this->actingAs($user)->get('/faculty/account')->assertOk()->assertSee('Current Password')->assertSee($user->email);
    }

    public function test_faculty_can_rename_without_their_password()
    {
        $user = $this->faculty();

        $this->actingAs($user)->put('/faculty/account', [
            'first_name' => 'Grace', 'last_name' => 'Hopper', 'email' => $user->email,
        ])->assertRedirect(route('faculty.account'))->assertSessionHas('success');

        $this->assertSame('Grace Hopper', $user->fresh()->full_name);
    }

    public function test_changing_password_needs_the_current_one()
    {
        $user = $this->faculty();
        $payload = ['first_name' => 'Ada', 'last_name' => 'Lovelace', 'email' => $user->email,
                    'password' => 'new-secret-9', 'password_confirmation' => 'new-secret-9'];

        $this->actingAs($user)->put('/faculty/account', $payload)->assertSessionHasErrors('current_password');
        $this->actingAs($user)->put('/faculty/account', $payload + ['current_password' => 'wrong-pass'])
            ->assertSessionHasErrors('current_password');
        $this->assertTrue(Hash::check('secret123', $user->fresh()->password));

        $this->actingAs($user)->put('/faculty/account', $payload + ['current_password' => 'secret123'])
            ->assertSessionHasNoErrors();
        $this->assertTrue(Hash::check('new-secret-9', $user->fresh()->password));

        auth()->logout();
        $this->post('/login', ['email' => $user->email, 'password' => 'new-secret-9'])
            ->assertRedirect(route('faculty.dashboard'));
    }

    public function test_changing_email_needs_the_current_password_and_must_be_unique()
    {
        $user = $this->faculty();
        $taken = User::where('role', 'admin')->value('email');
        $base = ['first_name' => 'Ada', 'last_name' => 'Lovelace'];

        $this->actingAs($user)->put('/faculty/account', $base + ['email' => 'ada@new.test'])
            ->assertSessionHasErrors('current_password');
        $this->actingAs($user)->put('/faculty/account', $base + ['email' => $taken, 'current_password' => 'secret123'])
            ->assertSessionHasErrors('email');

        $this->actingAs($user)->put('/faculty/account', $base + ['email' => 'Ada@New.test', 'current_password' => 'secret123'])
            ->assertSessionHasNoErrors();
        $this->assertSame('ada@new.test', $user->fresh()->email);
    }

    public function test_admins_cannot_use_the_faculty_account_page()
    {
        $this->actingAs(User::where('role', 'admin')->first())->get('/faculty/account')
            ->assertRedirect(route('dashboard'));
    }

    // ---- Admin view of remote unlocks -----------------------------------------------------

    public function test_admin_logs_label_remote_unlocks_with_role_ip_and_outcome()
    {
        $this->mainController();
        $this->actingAs($this->faculty())->post('/faculty/unlock');
        $this->travel(70)->seconds();
        Cache::flush();

        $this->flushSession();
        $this->actingAs(User::where('role', 'admin')->first())->get(route('logs.index'))
            ->assertOk()
            ->assertSee('Remote Unlock (Admin / Faculty)')
            ->assertSee('Not delivered')
            ->assertSee('Faculty')
            ->assertSee('IP 127.0.0.1');
    }
}
