<?php

namespace Tests\Feature;

use App\Models\AccessPin;
use App\Models\Device;
use App\Models\Fingerprint;
use App\Models\RfidCard;
use App\Models\User;
use App\Services\EnrollmentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Enrolling door credentials onto an account that already exists (self-registered faculty). */
class ExistingUserEnrollmentTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $ada;
    private Device $door;
    private EnrollmentService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(\Database\Seeders\TriLockTestSeeder::class);
        Http::fake();
        $this->admin = User::where('role', 'admin')->first();
        Device::where('device_type', 'esp32_main')->delete();
        $this->door = Device::create(['device_name' => 'Lab Door', 'device_type' => 'esp32_main', 'status' => 'online', 'last_seen' => now()]);
        $this->ada = User::create(['employee_student_id' => 'FAC-ADA', 'first_name' => 'Ada', 'last_name' => 'Lovelace',
            'name' => 'Ada Lovelace', 'email' => 'ada@faculty.test', 'password' => 'engine1843', 'role' => 'faculty', 'status' => 'active']);
        $this->service = app(EnrollmentService::class);
        $this->actingAs($this->admin);
    }

    private function start(?User $user = null): string
    {
        return $this->postJson(route('enroll.session.start'), ['user_id' => ($user ?? $this->ada)->id])
            ->assertOk()->json('session_token');
    }

    private function scanFingers(string $token, int $a, int $b): void
    {
        foreach ([1 => $a, 2 => $b] as $finger => $slot) {
            $this->service->startFingerprintEnrollment($token, $finger);
            $this->service->receiveFingerprintResult($token, $slot);
        }
    }

    private function enrollAll(string $pin, int $a, int $b, string $card)
    {
        $token = $this->start();
        $this->service->receivePinResult($token, $pin);
        $this->scanFingers($token, $a, $b);
        $this->service->receiveRfidResult($token, $card);

        return $this->postJson(route('enroll.commit'), ['session_token' => $token])->assertOk();
    }

    private function door(string $pin, int $finger, string $card)
    {
        return $this->withHeader('X-Device-Token', config('trilock.device_api_key'))->postJson('/api/access', [
            'auth_method' => 'multi_factor', 'access_type' => 'entry', 'card_uid' => $card,
            'fingerprint_id' => $finger, 'pin_code' => $pin, 'device_id' => $this->door->id,
        ]);
    }

    public function test_registered_faculty_can_be_enrolled_and_then_open_the_door()
    {
        $this->get(route('faculty-manage.index', ['tab' => 'active']))->assertSee(route('enroll.wizard', ['user' => $this->ada->id]));
        $this->get(route('enroll.wizard', ['user' => $this->ada->id]))->assertOk()->assertSee('Enroll door access: Ada Lovelace');
        $users = User::count();

        $this->enrollAll('483920', 201, 202, 'AA BB CC 01')->assertJsonPath('user.id', $this->ada->id);

        $this->assertSame($users, User::count());
        $this->door('483920', 202, 'AA BB CC 01')->assertJsonPath('status', 'granted');
        $this->assertTrue(\Illuminate\Support\Facades\Hash::check('engine1843', $this->ada->fresh()->password)); // web sign-in untouched
    }

    public function test_enrolling_again_replaces_what_was_scanned_and_keeps_what_was_skipped()
    {
        $this->enrollAll('483920', 201, 202, 'AA BB CC 01');
        Cache::flush();

        // Lost card: new card and fingers, PIN skipped
        $this->ada->rfidCards()->update(['status' => 'lost']);
        $token = $this->start();
        $this->scanFingers($token, 203, 204);
        $this->service->receiveRfidResult($token, 'AA BB CC 02');
        $this->postJson(route('enroll.commit'), ['session_token' => $token])->assertOk();

        $this->assertSame(['AA BB CC 02'], $this->ada->rfidCards()->where('status', 'active')->pluck('card_uid')->all());
        $this->assertEqualsCanonicalizing([203, 204], $this->ada->fingerprints()->pluck('fingerprint_id')->all());
        $this->assertSame(1, $this->ada->accessPins()->where('status', 'active')->count());
        // The lock is told to wipe the replaced fingers
        $this->assertEqualsCanonicalizing([201, 202], Cache::get("trilock_pending_sync_{$this->door->id}")['deleted_fingerprint_ids']);

        $this->door('483920', 203, 'AA BB CC 02')->assertJsonPath('status', 'granted');
        $this->door('483920', 203, 'AA BB CC 01')->assertJsonPath('status', 'denied');
    }

    public function test_new_pin_replaces_the_old_one_and_reusing_their_own_is_fine()
    {
        $this->enrollAll('483920', 201, 202, 'AA BB CC 01');

        $this->ada->rfidCards()->update(['status' => 'disabled']); // incomplete, so enrolling is allowed
        foreach (['483920', '771204'] as $pin) {
            $token = $this->start();
            $this->service->receivePinResult($token, $pin);
            $this->postJson(route('enroll.commit'), ['session_token' => $token])->assertOk();
        }
        $this->ada->rfidCards()->update(['status' => 'active']);
        $this->assertSame(1, $this->ada->accessPins()->where('status', 'active')->count());
        $this->door('771204', 201, 'AA BB CC 01')->assertJsonPath('status', 'granted');
        $this->door('483920', 201, 'AA BB CC 01')->assertJsonPath('status', 'denied');

        // Someone else's PIN is still refused
        $other = User::create(['employee_student_id' => 'FAC-G', 'first_name' => 'Grace', 'last_name' => 'Hopper', 'name' => 'Grace Hopper',
            'email' => 'grace@faculty.test', 'password' => 'cobol1959', 'role' => 'faculty', 'status' => 'active']);
        $token = $this->start($other);
        $this->expectExceptionMessage('PIN collision');
        $this->service->receivePinResult($token, '771204');
    }

    public function test_cancelling_never_deletes_the_account_or_its_credentials()
    {
        $this->enrollAll('483920', 201, 202, 'AA BB CC 01');

        $this->ada->accessPins()->update(['status' => 'disabled']);
        $token = $this->start();
        $this->service->receiveRfidResult($token, 'AA BB CC 09');
        $this->postJson(route('enroll.cancel'), ['session_token' => $token])->assertOk();

        $this->assertNotNull($this->ada->fresh());
        $this->assertSame('AA BB CC 01', $this->ada->fresh()->activeRfidCard->card_uid);
        $this->assertFalse(RfidCard::where('card_uid', 'AA BB CC 09')->exists());
    }

    public function test_abandoned_or_misused_sessions_leave_the_account_alone()
    {
        $token = $this->start();

        // The new-user step must not swap the account out
        $this->postJson(route('enroll.user'), ['session_token' => $token, 'employee_student_id' => 'X-1', 'first_name' => 'X',
            'last_name' => 'Y', 'email' => 'x@y.test', 'role' => 'student', 'status' => 'active'])->assertStatus(422);
        // Nothing scanned: nothing to save
        $this->postJson(route('enroll.commit'), ['session_token' => $token])->assertStatus(500)
            ->assertJsonPath('message', fn ($m) => str_contains($m, 'Nothing was enrolled'));

        $this->travel(3)->hours();
        Cache::flush();
        $this->service->pruneAbandonedSessions();
        $this->assertNotNull($this->ada->fresh());
    }

    public function test_fully_enrolled_accounts_are_blocked_until_something_is_missing()
    {
        $this->enrollAll('483920', 201, 202, 'AA BB CC 01');
        $wizard = route('enroll.wizard', ['user' => $this->ada->id]);
        $list = route('faculty-manage.index', ['tab' => 'active']);

        $this->get($list)->assertDontSee($wizard)->assertSee('Enrolled');
        $this->get($wizard)->assertRedirect($list)->assertSessionHas('warning', fn ($m) => str_contains($m, 'already enrolled'));
        $this->postJson(route('enroll.session.start'), ['user_id' => $this->ada->id])->assertStatus(500)
            ->assertJsonPath('message', 'Ada Lovelace is already enrolled at the door.');

        foreach (['rfidCards', 'accessPins', 'fingerprints'] as $credential) {
            $this->ada->$credential()->update(['status' => 'disabled']);
            $this->get($wizard)->assertOk();
            $this->get($list)->assertSee($wizard);
            $this->ada->$credential()->update(['status' => 'active']);
        }
    }

    public function test_admin_can_delete_faculty_together_with_their_enrollment()
    {
        $this->enrollAll('483920', 201, 202, 'AA BB CC 01');
        $this->door('483920', 201, 'AA BB CC 01')->assertJsonPath('status', 'granted');
        $log = \App\Models\AccessLog::where('user_id', $this->ada->id)->firstOrFail();
        Cache::flush();
        $id = $this->ada->id;
        $delete = fn (User $u) => $this->delete(route('faculty-manage.destroy', $u));

        $this->get(route('faculty-manage.index', ['tab' => 'active']))->assertSee('Delete for good');

        // Not reachable by faculty, and never deletes anyone who isn't faculty
        $this->actingAs($this->ada)->delete(route('faculty-manage.destroy', $this->ada));
        $this->assertNotNull(User::find($id));
        $this->actingAs($this->admin);
        $delete($this->admin)->assertNotFound();
        $this->assertNotNull($this->admin->fresh());

        $delete($this->ada)->assertRedirect()->assertSessionHas('success');

        $this->assertNull(User::find($id));
        $this->assertSame(0, RfidCard::where('user_id', $id)->count() + Fingerprint::where('user_id', $id)->count() + AccessPin::where('user_id', $id)->count());
        $this->assertEqualsCanonicalizing([201, 202], Cache::get("trilock_pending_sync_{$this->door->id}")['deleted_fingerprint_ids']);
        $this->assertNull($log->fresh()->user_id); // the entry itself is kept
        $this->door('483920', 201, 'AA BB CC 01')->assertJsonPath('status', 'denied');

        // The same card, fingers and PIN can be given to someone else
        $this->assertFalse(RfidCard::where('card_uid', 'AA BB CC 01')->exists());
    }

    public function test_only_active_accounts_can_be_enrolled()
    {
        $this->ada->update(['status' => 'pending']);

        $this->get(route('enroll.wizard', ['user' => $this->ada->id]))->assertRedirect()->assertSessionHas('error');
        $this->postJson(route('enroll.session.start'), ['user_id' => $this->ada->id])->assertStatus(500)->assertJsonPath('status', 'error');
        $this->assertSame(0, Fingerprint::where('user_id', $this->ada->id)->count() + AccessPin::where('user_id', $this->ada->id)->count());
    }

    public function test_the_wizard_still_creates_new_users()
    {
        $this->get(route('enroll.wizard'))->assertOk()->assertSee('Hardware-Required User Enrollment');
    }
}
