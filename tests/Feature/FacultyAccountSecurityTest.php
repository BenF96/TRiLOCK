<?php

namespace Tests\Feature;

use App\Models\User;
use App\Notifications\EmailChangedNotification;
use App\Notifications\PasswordChangedNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * Faculty changing their own password or email from the account page get the same
 * protections as admins (AccountSecurity): remember-me rotated, other sessions logged
 * out, owner emailed - the OLD address for an email change.
 */
class FacultyAccountSecurityTest extends TestCase
{
    use RefreshDatabase;

    private User $faculty;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(\Database\Seeders\TriLockTestSeeder::class);

        $this->faculty = User::create([
            'employee_student_id' => 'FAC-SEC-1',
            'first_name'          => 'Ada',
            'last_name'           => 'Lovelace',
            'name'                => 'Ada Lovelace',
            'email'               => 'ada@faculty.test',
            'password'            => 'secret123',
            'role'                => 'faculty',
            'status'              => 'active',
        ]);
    }

    private function update(array $overrides = [])
    {
        return $this->actingAs($this->faculty)->put(route('faculty.account.update'), array_merge([
            'first_name' => 'Ada',
            'last_name'  => 'Lovelace',
            'email'      => 'ada@faculty.test',
        ], $overrides));
    }

    public function test_password_change_emails_the_owner_and_rotates_remember_token()
    {
        Notification::fake();
        $this->faculty->forceFill(['remember_token' => 'stolen-remember-token'])->save();

        $this->update([
            'password' => 'new-secret-9', 'password_confirmation' => 'new-secret-9', 'current_password' => 'secret123',
        ])->assertSessionHasNoErrors();

        $fresh = $this->faculty->fresh();
        $this->assertTrue(Hash::check('new-secret-9', $fresh->password));
        $this->assertNotSame('stolen-remember-token', $fresh->remember_token);
        Notification::assertSentTo($this->faculty, PasswordChangedNotification::class);
        Notification::assertSentOnDemandTimes(EmailChangedNotification::class, 0);
    }

    public function test_password_change_logs_out_other_sessions_but_keeps_the_current_one()
    {
        $oldHash = Auth::guard('web')->hashPasswordForCookie($this->faculty->password);

        $this->update([
            'password' => 'new-secret-9', 'password_confirmation' => 'new-secret-9', 'current_password' => 'secret123',
        ])->assertSessionHasNoErrors();

        $this->actingAs($this->faculty->fresh())->get(route('faculty.account'))->assertOk();

        $this->actingAs($this->faculty->fresh())
            ->withSession(['password_hash_web' => $oldHash])
            ->get(route('faculty.account'))->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_email_change_notifies_the_old_address()
    {
        Notification::fake();

        $this->update(['email' => 'ada.new@faculty.test', 'current_password' => 'secret123'])
            ->assertSessionHasNoErrors();

        $this->assertSame('ada.new@faculty.test', $this->faculty->fresh()->email);
        Notification::assertSentOnDemand(EmailChangedNotification::class,
            fn ($n, $c, $notifiable) => $notifiable->routes['mail'] === 'ada@faculty.test');
        Notification::assertNotSentTo($this->faculty, PasswordChangedNotification::class);
    }

    public function test_name_only_or_rejected_change_sends_nothing()
    {
        Notification::fake();

        $this->update(['first_name' => 'Augusta'])->assertSessionHasNoErrors();
        $this->update(['email' => 'thief@evil.test', 'current_password' => 'wrong'])
            ->assertSessionHasErrors('current_password');

        $this->assertSame('ada@faculty.test', $this->faculty->fresh()->email);
        Notification::assertNothingSent();
    }
}
