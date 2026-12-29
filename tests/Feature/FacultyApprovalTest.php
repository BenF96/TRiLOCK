<?php

namespace Tests\Feature;

use App\Models\User;
use App\Notifications\FacultyDecisionNotification;
use App\Notifications\FacultyRegisteredNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * Faculty self-registration: pending until an admin approves it on Manage Faculty. Covers the registrant, the admin page, and the
 * Users page not being a way around it.
 */
class FacultyApprovalTest extends TestCase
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

    private function login(User $u)
    {
        return $this->from('/login')->post('/login', ['email' => $u->email, 'password' => 'cobol1959']);
    }

    // ---- Registrant ---------------------------------------------------------------------

    public function test_registration_waits_for_approval_and_only_emails_admins()
    {
        Notification::fake();

        $this->post('/register', [
            'employee_student_id' => 'FAC-NEW', 'first_name' => 'Ada', 'last_name' => 'Lovelace',
            'email' => 'ada@faculty.test', 'password' => 'engine1843', 'password_confirmation' => 'engine1843',
            'accept_terms' => '1',
        ])->assertRedirect(route('login'))->assertSessionHas('status', fn ($m) => str_contains($m, 'administrator will review'));

        $ada = User::where('email', 'ada@faculty.test')->firstOrFail();
        $this->assertSame('pending', $ada->status);

        Notification::assertNotSentTo($ada, FacultyRegisteredNotification::class);
        Notification::assertCount(1);
        Notification::assertSentTo($this->admin, FacultyRegisteredNotification::class);
    }

    public function test_login_explains_each_state_and_never_signs_in()
    {
        $this->login($this->registrant())->assertSessionHasErrors(['email' => 'Your registration is awaiting administrator approval. You will be emailed once it is reviewed.']);
        $this->login($this->registrant(['status' => 'rejected']))->assertSessionHasErrors(['email' => 'Your faculty registration was not approved. Contact your system administrator if you think this is a mistake.']);
        $this->login($this->registrant(['status' => 'inactive']))->assertSessionHasErrors(['email' => 'Access Denied: Your account is suspended. Contact your system administrator.']);
        $this->assertGuest();
    }

    // ---- Manage Faculty -----------------------------------------------------------------

    public function test_page_lists_pending_registrations_with_counts_and_nav_badge()
    {
        $this->registrant(['first_name' => 'Pending', 'last_name' => 'Person']);
        $this->registrant(['first_name' => 'Rejected', 'last_name' => 'One', 'status' => 'rejected']);

        $this->actingAs($this->admin)->get(route('faculty-manage.index'))
            ->assertOk()
            ->assertSee('Pending Person')->assertSee('Approve')->assertDontSee('verif')
            ->assertDontSee('Rejected One')
            ->assertSee('Manage Faculty');

        $this->actingAs($this->admin)->get(route('faculty-manage.index', ['tab' => 'rejected']))->assertSee('Rejected One');
        $this->actingAs($this->admin)->get(route('faculty-manage.index', ['search' => 'nomatch']))->assertSee('No faculty match');
    }

    public function test_approving_records_the_decision_emails_and_allows_sign_in()
    {
        Notification::fake();
        $u = $this->registrant();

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
        $u = $this->registrant();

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
        $u = $this->registrant(['status' => 'active']);

        $this->actingAs($this->admin)->post(route('faculty-manage.suspend', $u));
        $this->assertSame('inactive', $u->fresh()->status);

        $this->actingAs($this->admin)->post(route('faculty-manage.reactivate', $u));
        $this->assertSame('active', $u->fresh()->status);
    }

    public function test_admin_is_told_when_the_decision_email_cannot_be_sent()
    {
        config(['mail.default' => 'smtp', 'mail.mailers.smtp.host' => '127.0.0.1', 'mail.mailers.smtp.port' => 1]);
        Mail::purge('smtp');
        $this->actingAs($this->admin);

        // The decision still stands
        foreach (['approve' => 'active', 'reject' => 'rejected'] as $action => $status) {
            $u = $this->registrant();
            $this->post(route("faculty-manage.$action", $u))
                ->assertSessionHas('warning', fn ($m) => str_contains($m, 'could not be sent'));
            $this->assertSame($status, $u->fresh()->status);
        }
    }

    public function test_page_only_acts_on_faculty_and_only_admins_can_use_it()
    {
        $student = User::where('role', '!=', 'admin')->where('role', '!=', 'faculty')->first()
            ?? $this->registrant(['role' => 'student', 'status' => 'pending']);
        $this->actingAs($this->admin)->post(route('faculty-manage.approve', $student))->assertNotFound();

        // Fresh session: the admin's password hash would otherwise log the faculty out
        $this->flushSession();
        $faculty = $this->registrant(['status' => 'active']);
        $this->actingAs($faculty)->get(route('faculty-manage.index'))->assertRedirect(route('faculty.dashboard'));
        $this->actingAs($faculty)->post(route('faculty-manage.approve', $this->registrant()))->assertRedirect(route('faculty.dashboard'));
    }

    // ---- No way around it via the Users page --------------------------------------------

    public function test_users_page_cannot_activate_a_pending_registration()
    {
        $u = $this->registrant();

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
