<?php

namespace Tests\Feature;

use App\Models\User;
use App\Notifications\FacultyDecisionNotification;
use App\Notifications\FacultyRegisteredNotification;
use App\Notifications\VerifyFacultyEmailNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

/**
 * Faculty self-registration: pending until the registrant verifies their email AND an
 * admin approves it on Manage Faculty. Covers the registrant, the admin page, and the
 * Users page not being a way around it.
 */
class FacultyVerificationTest extends TestCase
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

    private function registrant(array $attrs = []): User
    {
        static $n = 0;
        $n++;

        return User::create(array_merge([
            'employee_student_id' => "FAC-V{$n}",
            'first_name'          => 'Grace',
            'last_name'           => 'Hopper',
            'name'                => 'Grace Hopper',
            'email'               => "grace{$n}@faculty.test",
            'password'            => 'cobol1959',
            'role'                => 'faculty',
            'status'              => 'pending',
        ], $attrs));
    }

    private function verified(array $attrs = []): User
    {
        $u = $this->registrant($attrs);
        $u->forceFill(['email_verified_at' => now()])->save();

        return $u;
    }

    private function login(User $u)
    {
        return $this->from('/login')->post('/login', ['email' => $u->email, 'password' => 'cobol1959']);
    }

    // ---- Registrant ---------------------------------------------------------------------

    public function test_registration_emails_a_verification_link_and_tells_admins()
    {
        Notification::fake();

        $this->post('/register', [
            'employee_student_id' => 'FAC-NEW', 'first_name' => 'Ada', 'last_name' => 'Lovelace',
            'email' => 'ada@faculty.test', 'password' => 'engine1843', 'password_confirmation' => 'engine1843',
            'accept_terms' => '1',
        ])->assertRedirect(route('login'))->assertSessionHas('status', fn ($m) => str_contains($m, 'verification link'));

        $ada = User::where('email', 'ada@faculty.test')->firstOrFail();
        $this->assertSame('pending', $ada->status);
        $this->assertNull($ada->email_verified_at);

        Notification::assertSentTo($ada, VerifyFacultyEmailNotification::class);
        Notification::assertSentTo($this->admin, FacultyRegisteredNotification::class);
    }

    public function test_signed_link_verifies_the_email_but_does_not_activate()
    {
        $u = $this->registrant();

        $this->get(VerifyFacultyEmailNotification::urlFor($u))
            ->assertRedirect(route('login'))->assertSessionHas('status', fn ($m) => str_contains($m, 'administrator will now review'));

        $u->refresh();
        $this->assertNotNull($u->email_verified_at);
        $this->assertSame('pending', $u->status);
    }

    public function test_tampered_expired_or_stale_links_are_refused()
    {
        $u = $this->registrant();

        // Unsigned / tampered
        $this->get("/register/verify/{$u->id}/".sha1($u->email))->assertForbidden();
        $this->get(VerifyFacultyEmailNotification::urlFor($u).'x')->assertForbidden();

        // Expired
        $expired = URL::temporarySignedRoute('faculty.verify-email', now()->subMinute(), ['user' => $u->id, 'hash' => sha1($u->email)]);
        $this->get($expired)->assertForbidden();

        // Email changed since the link was sent
        $url = VerifyFacultyEmailNotification::urlFor($u);
        $u->update(['email' => 'changed@faculty.test']);
        $this->get($url)->assertRedirect(route('login'))->assertSessionHasErrors('email');

        $this->assertNull($u->fresh()->email_verified_at);
    }

    public function test_login_explains_each_state_and_never_signs_in()
    {
        $unverified = $this->registrant();
        $this->login($unverified)->assertSessionHasErrors(['email' => 'Please verify your email first - click the link we emailed you. An administrator reviews your registration after that.'])
            ->assertSessionHas('resend_verification', true);
        $this->assertGuest();

        $this->login($this->verified())->assertSessionHasErrors(['email' => 'Your registration is awaiting administrator approval. You will be emailed once it is reviewed.']);
        $this->login($this->verified(['status' => 'rejected']))->assertSessionHasErrors(['email' => 'Your faculty registration was not approved. Contact your system administrator if you think this is a mistake.']);
        $this->login($this->verified(['status' => 'inactive']))->assertSessionHasErrors(['email' => 'Access Denied: Your account is suspended. Contact your system administrator.']);
        $this->assertGuest();
    }

    public function test_resend_only_mails_unverified_pending_registrations_and_replies_the_same()
    {
        Notification::fake();
        config(['auth.passwords.users.min_response_ms' => 0]);
        $unverified = $this->registrant();
        $verified = $this->verified();

        foreach ([$unverified->email, $verified->email, 'nobody@faculty.test'] as $email) {
            $this->post('/register/verify/resend', ['email' => $email])
                ->assertRedirect(route('login'))->assertSessionHas('status', fn ($m) => str_starts_with($m, 'If that email belongs'));
        }

        Notification::assertSentTo($unverified, VerifyFacultyEmailNotification::class);
        Notification::assertNotSentTo($verified, VerifyFacultyEmailNotification::class);
        Notification::assertCount(1);
    }

    // ---- Manage Faculty -----------------------------------------------------------------

    public function test_page_lists_pending_registrations_with_counts_and_nav_badge()
    {
        $this->registrant(['first_name' => 'Pending', 'last_name' => 'Person']);
        $this->verified(['first_name' => 'Rejected', 'last_name' => 'One', 'status' => 'rejected']);

        $this->actingAs($this->admin)->get(route('faculty-manage.index'))
            ->assertOk()
            ->assertSee('Pending Person')->assertSee('Email not verified')->assertSee('Resend verification')
            ->assertDontSee('Rejected One')
            ->assertSee('Manage Faculty');

        $this->actingAs($this->admin)->get(route('faculty-manage.index', ['tab' => 'rejected']))->assertSee('Rejected One');
        $this->actingAs($this->admin)->get(route('faculty-manage.index', ['search' => 'nomatch']))->assertSee('No faculty match');
    }

    public function test_approval_requires_a_verified_email()
    {
        $u = $this->registrant();

        $this->actingAs($this->admin)->post(route('faculty-manage.approve', $u))->assertSessionHas('error');
        $this->assertSame('pending', $u->fresh()->status);
    }

    public function test_approving_records_the_decision_emails_and_allows_sign_in()
    {
        Notification::fake();
        $u = $this->verified();

        $this->actingAs($this->admin)->post(route('faculty-manage.approve', $u))->assertSessionHas('success');

        $u->refresh();
        $this->assertSame('active', $u->status);
        $this->assertSame($this->admin->id, $u->approved_by);
        $this->assertNotNull($u->approved_at);
        Notification::assertSentTo($u, FacultyDecisionNotification::class);

        auth()->logout();
        $this->login($u)->assertRedirect(route('faculty.dashboard'));
    }

    public function test_rejecting_records_the_reason_and_emails_it()
    {
        Notification::fake();
        $u = $this->verified();

        $this->actingAs($this->admin)->post(route('faculty-manage.reject', $u), ['reason' => 'Not on staff list'])->assertSessionHas('success');

        $u->refresh();
        $this->assertSame('rejected', $u->status);
        $this->assertSame('Not on staff list', $u->rejection_reason);
        $this->assertNotNull($u->rejected_at);
        Notification::assertSentTo($u, FacultyDecisionNotification::class,
            fn ($n) => str_contains(implode(' ', $n->toMail($u)->introLines), 'Not on staff list'));

        // A rejected registration can still be approved after all
        $this->actingAs($this->admin)->post(route('faculty-manage.approve', $u));
        $this->assertSame('active', $u->fresh()->status);
        $this->assertNull($u->fresh()->rejection_reason);
    }

    public function test_suspend_and_reactivate()
    {
        $u = $this->verified(['status' => 'active']);

        $this->actingAs($this->admin)->post(route('faculty-manage.suspend', $u));
        $this->assertSame('inactive', $u->fresh()->status);

        $this->actingAs($this->admin)->post(route('faculty-manage.reactivate', $u));
        $this->assertSame('active', $u->fresh()->status);
    }

    public function test_admin_can_resend_verification()
    {
        Notification::fake();
        $u = $this->registrant();

        $this->actingAs($this->admin)->post(route('faculty-manage.resend', $u))->assertSessionHas('success');
        Notification::assertSentTo($u, VerifyFacultyEmailNotification::class);
    }

    public function test_page_only_acts_on_faculty_and_only_admins_can_use_it()
    {
        $student = User::where('role', '!=', 'admin')->where('role', '!=', 'faculty')->first()
            ?? $this->registrant(['role' => 'student', 'status' => 'pending']);
        $this->actingAs($this->admin)->post(route('faculty-manage.approve', $student))->assertNotFound();

        // Fresh session: the admin's password hash would otherwise log the faculty out
        $this->flushSession();
        $faculty = $this->verified(['status' => 'active']);
        $this->actingAs($faculty)->get(route('faculty-manage.index'))->assertRedirect(route('faculty.dashboard'));
        $this->actingAs($faculty)->post(route('faculty-manage.approve', $this->verified()))->assertRedirect(route('faculty.dashboard'));
    }

    // ---- No way around it via the Users page --------------------------------------------

    public function test_users_page_cannot_activate_a_pending_registration()
    {
        $u = $this->verified();

        $this->actingAs($this->admin)->patch(route('users.toggle-status', $u))
            ->assertRedirect(route('faculty-manage.index', ['tab' => 'pending']));
        $this->assertSame('pending', $u->fresh()->status);

        $this->actingAs($this->admin)->put(route('users.update', $u), [
            'employee_student_id' => $u->employee_student_id, 'first_name' => 'Grace', 'last_name' => 'Hopper',
            'email' => $u->email, 'role' => 'faculty', 'status' => 'active',
        ])->assertSessionHasErrors('status');
        $this->assertSame('pending', $u->fresh()->status);

        // Editing other details still works
        $this->actingAs($this->admin)->put(route('users.update', $u), [
            'employee_student_id' => $u->employee_student_id, 'first_name' => 'Gracie', 'last_name' => 'Hopper',
            'email' => $u->email, 'role' => 'faculty',
        ])->assertSessionHasNoErrors();
        $this->assertSame('Gracie', $u->fresh()->first_name);
        $this->assertSame('pending', $u->fresh()->status);
    }
}
