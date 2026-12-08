<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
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
}
