<?php

namespace Tests\Feature;

use App\Models\User;
use App\Notifications\EmailChangedNotification;
use App\Notifications\PasswordChangedNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use RuntimeException;
use Tests\TestCase;

/**
 * Changing the password or sign-in email from the admin profile gets the same protections
 * as a password reset: remember-me tokens are rotated, other sessions are logged out, and
 * the owner is emailed (the OLD address, for an email change).
 */
class AdminProfileSecurityTest extends TestCase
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

    private function form(array $overrides = []): array
    {
        return array_merge([
            'first_name' => $this->admin->first_name,
            'last_name'  => $this->admin->last_name,
            'email'      => $this->admin->email,
        ], $overrides);
    }

    private function changePassword(array $extra = [])
    {
        return $this->actingAs($this->admin)->put('/profile', $this->form(array_merge([
            'password'              => 'new-admin-pass',
            'password_confirmation' => 'new-admin-pass',
            'current_password'      => 'admin1234',
        ], $extra)));
    }

    public function test_password_change_emails_the_owner_and_rotates_remember_token()
    {
        Notification::fake();
        $this->admin->forceFill(['remember_token' => 'stolen-remember-token'])->save();

        $this->changePassword()->assertSessionHasNoErrors();

        $fresh = $this->admin->fresh();
        $this->assertTrue(Hash::check('new-admin-pass', $fresh->password));
        $this->assertNotSame('stolen-remember-token', $fresh->remember_token);

        Notification::assertSentTo($this->admin, PasswordChangedNotification::class, function ($n) {
            return str_contains(implode(' ', $n->toMail($this->admin)->introLines), 'profile page');
        });
        Notification::assertNotSentTo(new AnonymousNotifiable, EmailChangedNotification::class);
    }

    public function test_password_change_logs_out_other_sessions_but_keeps_the_current_one()
    {
        $oldHash = Auth::guard('web')->hashPasswordForCookie($this->admin->password);

        $this->changePassword(['current_password' => 'admin1234'])->assertSessionHasNoErrors();

        // The session that made the change carries on
        $this->actingAs($this->admin->fresh())->get(route('dashboard'))->assertOk();

        // Another session, signed in with the old password hash, is logged out
        $this->actingAs($this->admin->fresh())
            ->withSession(['password_hash_web' => $oldHash])
            ->get(route('dashboard'))->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_email_change_notifies_the_old_address()
    {
        Notification::fake();
        $oldEmail = $this->admin->email;
        $oldRemember = $this->admin->remember_token;

        $this->actingAs($this->admin)->put('/profile', $this->form([
            'email'            => 'new.admin@example.com',
            'current_password' => 'admin1234',
        ]))->assertSessionHasNoErrors();

        $this->assertSame('new.admin@example.com', $this->admin->fresh()->email);

        Notification::assertSentOnDemand(EmailChangedNotification::class, function ($n, $channels, $notifiable) use ($oldEmail) {
            $lines = implode(' ', $n->toMail($notifiable)->introLines);

            return $notifiable->routes['mail'] === $oldEmail
                && str_contains($lines, 'n***@example.com')
                && !str_contains($lines, 'new.admin@example.com');
        });
        // Email only - no password-changed mail, remember token untouched
        Notification::assertNotSentTo($this->admin, PasswordChangedNotification::class);
        $this->assertSame($oldRemember, $this->admin->fresh()->remember_token);
    }

    public function test_changing_both_sends_both_notices()
    {
        Notification::fake();
        $oldEmail = $this->admin->email;

        $this->changePassword(['email' => 'new.admin@example.com'])->assertSessionHasNoErrors();

        Notification::assertSentTo($this->admin->fresh(), PasswordChangedNotification::class);
        Notification::assertSentOnDemand(EmailChangedNotification::class,
            fn ($n, $c, $notifiable) => $notifiable->routes['mail'] === $oldEmail);
    }

    public function test_email_case_change_is_not_an_email_change()
    {
        Notification::fake();

        $this->actingAs($this->admin)->put('/profile', $this->form([
            'email' => strtoupper($this->admin->email),
        ]))->assertSessionHasNoErrors();

        Notification::assertNothingSent();
    }

    public function test_name_only_change_sends_nothing()
    {
        Notification::fake();

        $this->actingAs($this->admin)->put('/profile', $this->form(['first_name' => 'Renamed']))
            ->assertSessionHasNoErrors();

        $this->assertSame('Renamed', $this->admin->fresh()->first_name);
        Notification::assertNothingSent();
    }

    public function test_rejected_change_sends_nothing()
    {
        Notification::fake();

        $this->changePassword(['current_password' => 'wrong-password'])->assertSessionHasErrors('current_password');

        $this->assertTrue(Hash::check('admin1234', $this->admin->fresh()->password));
        Notification::assertNothingSent();
    }

    public function test_mail_failure_does_not_undo_the_change()
    {
        Notification::shouldReceive('route')->andThrow(new RuntimeException('mail down'));
        $this->mock(\Illuminate\Contracts\Notifications\Dispatcher::class)
            ->shouldReceive('send')->andThrow(new RuntimeException('mail down'));

        $this->changePassword(['email' => 'new.admin@example.com'])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success');

        $fresh = $this->admin->fresh();
        $this->assertSame('new.admin@example.com', $fresh->email);
        $this->assertTrue(Hash::check('new-admin-pass', $fresh->password));
    }
}
