<?php

namespace Tests\Feature;

use App\Models\User;
use App\Notifications\PasswordChangedNotification;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Timebox;
use RuntimeException;
use Tests\TestCase;

class PasswordResetTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(\Database\Seeders\TriLockTestSeeder::class);
        $this->admin = User::where('role', 'admin')->firstOrFail();
    }

    public function test_login_page_links_to_forgot_password()
    {
        $this->get('/login')->assertOk()->assertSee(route('password.request'));
        $this->get('/forgot-password')->assertOk()->assertSee('Send Reset Link');
    }

    public function test_active_admin_receives_reset_link()
    {
        Notification::fake();

        $this->post('/forgot-password', ['email' => $this->admin->email])
            ->assertSessionHas('status');

        Notification::assertSentTo($this->admin, ResetPassword::class);
    }

    public function test_non_admin_and_unknown_emails_get_same_reply_but_no_mail()
    {
        Notification::fake();
        $user = User::factory()->create(['role' => 'user', 'status' => 'active']);
        $inactiveAdmin = User::factory()->create(['role' => 'admin', 'status' => 'inactive']);

        foreach ([$user->email, $inactiveAdmin->email, 'nobody@example.com'] as $email) {
            $this->post('/forgot-password', ['email' => $email])
                ->assertSessionHas('status')
                ->assertSessionHasNoErrors();
        }

        Notification::assertNothingSent();
    }

    public function test_admin_can_reset_password_with_valid_token()
    {
        $token = Password::createToken($this->admin);

        $this->get("/reset-password/{$token}?email=".urlencode($this->admin->email))
            ->assertOk()->assertSee($token);

        $this->post('/reset-password', [
            'token' => $token,
            'email' => $this->admin->email,
            'password' => 'brand-new-pass',
            'password_confirmation' => 'brand-new-pass',
        ])->assertRedirect(route('login'))->assertSessionHas('status');

        $this->assertTrue(Hash::check('brand-new-pass', $this->admin->fresh()->password));

        $this->post('/login', ['email' => $this->admin->email, 'password' => 'brand-new-pass'])
            ->assertRedirect(route('dashboard'));
    }

    public function test_invalid_token_is_rejected()
    {
        $old = $this->admin->password;

        $this->post('/reset-password', [
            'token' => 'bogus',
            'email' => $this->admin->email,
            'password' => 'brand-new-pass',
            'password_confirmation' => 'brand-new-pass',
        ])->assertSessionHasErrors('email');

        $this->assertSame($old, $this->admin->fresh()->password);
    }

    public function test_token_cannot_be_reused()
    {
        $token = Password::createToken($this->admin);
        $payload = [
            'token' => $token,
            'email' => $this->admin->email,
            'password' => 'brand-new-pass',
            'password_confirmation' => 'brand-new-pass',
        ];

        $this->post('/reset-password', $payload)->assertSessionHasNoErrors();
        $this->post('/reset-password', ['password' => 'another-pass', 'password_confirmation' => 'another-pass'] + $payload)
            ->assertSessionHasErrors('email');

        $this->assertTrue(Hash::check('brand-new-pass', $this->admin->fresh()->password));
    }

    // ---- Faculty ----------------------------------------------------------------------

    private function faculty(string $status): User
    {
        return User::factory()->create(['role' => 'faculty', 'status' => $status]);
    }

    public function test_active_faculty_receives_reset_link()
    {
        Notification::fake();
        $faculty = $this->faculty('active');

        $this->post('/forgot-password', ['email' => $faculty->email])
            ->assertSessionHas('status')
            ->assertSessionHasNoErrors();

        Notification::assertSentTo($faculty, ResetPassword::class);
    }

    public function test_faculty_awaiting_approval_gets_generic_reply_but_no_mail()
    {
        Notification::fake();
        $pending = $this->faculty('inactive');

        $this->post('/forgot-password', ['email' => $pending->email])
            ->assertSessionHas('status')
            ->assertSessionHasNoErrors();

        Notification::assertNothingSent();
    }

    public function test_faculty_can_reset_password_and_lands_on_faculty_dashboard()
    {
        $faculty = $this->faculty('active');
        $token = Password::createToken($faculty);

        $this->post('/reset-password', [
            'token' => $token,
            'email' => $faculty->email,
            'password' => 'faculty-new-pass',
            'password_confirmation' => 'faculty-new-pass',
        ])->assertRedirect(route('login'))->assertSessionHas('status');

        $this->assertTrue(Hash::check('faculty-new-pass', $faculty->fresh()->password));

        $this->post('/login', ['email' => $faculty->email, 'password' => 'faculty-new-pass'])
            ->assertRedirect(route('faculty.dashboard'));
    }

    public function test_pending_faculty_cannot_redeem_a_reset_token()
    {
        $pending = $this->faculty('inactive');
        $old = $pending->password;
        $token = Password::createToken($pending);

        $this->post('/reset-password', [
            'token' => $token,
            'email' => $pending->email,
            'password' => 'sneaky-new-pass',
            'password_confirmation' => 'sneaky-new-pass',
        ])->assertSessionHasErrors('email');

        $this->assertSame($old, $pending->fresh()->password);
    }

    public function test_signed_in_faculty_visiting_forgot_password_goes_to_their_dashboard()
    {
        $this->actingAs($this->faculty('active'))
            ->get('/forgot-password')
            ->assertRedirect(route('faculty.dashboard'));
    }

    // ---- No account enumeration -------------------------------------------------------

    public function test_repeat_request_for_a_real_account_gets_the_same_generic_reply()
    {
        Notification::fake();

        foreach ([1, 2] as $_) {
            $this->post('/forgot-password', ['email' => $this->admin->email])
                ->assertSessionHas('status')
                ->assertSessionHasNoErrors();
        }

        // The broker still throttles: only the first request sent mail.
        Notification::assertSentToTimes($this->admin, ResetPassword::class, 1);
    }

    public function test_mail_failure_still_gets_the_generic_reply()
    {
        Password::shouldReceive('sendResetLink')->once()->andThrow(new RuntimeException('SMTP down'));

        $this->post('/forgot-password', ['email' => $this->admin->email])
            ->assertRedirect()
            ->assertSessionHas('status')
            ->assertSessionHasNoErrors();
    }

    public function test_forgot_password_reply_is_padded_to_the_configured_minimum()
    {
        config(['auth.passwords.users.min_response_ms' => 2000]);
        $timebox = new class extends Timebox {
            public ?int $minimum = null;

            public function call(callable $callback, int $microseconds)
            {
                $this->minimum = $microseconds;

                return parent::call($callback, 0);
            }
        };
        $this->app->instance(Timebox::class, $timebox);

        $this->post('/forgot-password', ['email' => 'nobody@example.com'])->assertSessionHas('status');

        $this->assertSame(2_000_000, $timebox->minimum);
    }

    // ---- Email casing -----------------------------------------------------------------

    public function test_emails_are_stored_lowercase()
    {
        $user = User::factory()->create(['email' => '  Juan.Dela@School.EDU ']);

        $this->assertSame('juan.dela@school.edu', $user->fresh()->email);
    }

    public function test_mixed_case_email_still_gets_a_reset_link_and_can_reset()
    {
        Notification::fake();
        $faculty = User::factory()->create(['role' => 'faculty', 'status' => 'active', 'email' => 'maria@school.edu']);

        $this->post('/forgot-password', ['email' => 'Maria@School.EDU'])->assertSessionHasNoErrors();
        Notification::assertSentTo($faculty, ResetPassword::class);

        $token = Password::createToken($faculty);
        $this->post('/reset-password', [
            'token' => $token,
            'email' => ' MARIA@school.edu ',
            'password' => 'mixed-case-pass',
            'password_confirmation' => 'mixed-case-pass',
        ])->assertRedirect(route('login'))->assertSessionHasNoErrors();

        $this->assertTrue(Hash::check('mixed-case-pass', $faculty->fresh()->password));
    }

    public function test_sign_in_ignores_email_case()
    {
        $this->post('/reset-password', [
            'token' => Password::createToken($this->admin),
            'email' => $this->admin->email,
            'password' => 'brand-new-pass',
            'password_confirmation' => 'brand-new-pass',
        ]);

        $this->post('/login', ['email' => strtoupper($this->admin->email), 'password' => 'brand-new-pass'])
            ->assertRedirect(route('dashboard'));
    }

    public function test_migration_lowercases_existing_emails_but_skips_case_duplicates()
    {
        $now = now();
        $row = fn (string $email) => DB::table('users')->insertGetId([
            'name' => 'Legacy', 'email' => $email, 'password' => 'x', 'role' => 'faculty',
            'status' => 'active', 'created_at' => $now, 'updated_at' => $now,
        ]);
        $mixed = $row('Old.Faculty@School.edu');
        $original = $row('dup@school.edu');
        $duplicate = $row('DUP@school.edu');
        DB::table('password_reset_tokens')->insert(['email' => 'Old.Faculty@School.edu', 'token' => 'x', 'created_at' => $now]);

        (require database_path('migrations/2026_12_20_000001_lowercase_user_emails.php'))->up();

        $this->assertSame('old.faculty@school.edu', DB::table('users')->where('id', $mixed)->value('email'));
        $this->assertSame('dup@school.edu', DB::table('users')->where('id', $original)->value('email'));
        $this->assertSame('DUP@school.edu', DB::table('users')->where('id', $duplicate)->value('email'));
        $this->assertSame(0, DB::table('password_reset_tokens')->count());
    }

    // ---- Expiry, sessions, notification -----------------------------------------------

    public function test_expired_token_is_rejected()
    {
        $old = $this->admin->password;
        $token = Password::createToken($this->admin);

        $this->travel(61)->minutes();

        $this->post('/reset-password', [
            'token' => $token,
            'email' => $this->admin->email,
            'password' => 'brand-new-pass',
            'password_confirmation' => 'brand-new-pass',
        ])->assertSessionHasErrors('email');

        $this->assertSame($old, $this->admin->fresh()->password);
    }

    public function test_reset_logs_out_other_signed_in_sessions()
    {
        $faculty = $this->faculty('active');
        // A session that signed in before the reset carries the old password hash.
        $oldSession = ['password_hash_web' => Auth::guard('web')->hashPasswordForCookie($faculty->password)];

        $this->actingAs($faculty)->withSession($oldSession)
            ->get(route('faculty.dashboard'))->assertOk();

        $this->post('/reset-password', [
            'token' => Password::createToken($faculty),
            'email' => $faculty->email,
            'password' => 'faculty-new-pass',
            'password_confirmation' => 'faculty-new-pass',
        ])->assertSessionHasNoErrors();

        // Next request from that session: the user is reloaded with the new hash.
        $this->actingAs($faculty->fresh())->withSession($oldSession)
            ->get(route('faculty.dashboard'))->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_owner_is_told_their_password_was_changed()
    {
        Notification::fake();

        $this->post('/reset-password', [
            'token' => Password::createToken($this->admin),
            'email' => $this->admin->email,
            'password' => 'brand-new-pass',
            'password_confirmation' => 'brand-new-pass',
        ]);

        Notification::assertSentTo($this->admin, PasswordChangedNotification::class);
    }

    public function test_no_password_changed_mail_for_a_failed_reset()
    {
        Notification::fake();

        $this->post('/reset-password', [
            'token' => 'bogus',
            'email' => $this->admin->email,
            'password' => 'brand-new-pass',
            'password_confirmation' => 'brand-new-pass',
        ])->assertSessionHasErrors('email');

        Notification::assertNothingSent();
    }
}
