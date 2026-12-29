<?php

namespace Tests\Feature;

use App\Models\User;
use App\Notifications\FacultySignInLinkNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/** Faculty an admin enrolled at the door, who never registered, getting web access. */
class FacultySignInLinkTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $ada;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(\Database\Seeders\TriLockTestSeeder::class);
        $this->admin = User::where('role', 'admin')->firstOrFail();
        $this->ada = User::create(['employee_student_id' => 'FAC-ADA', 'first_name' => 'Ada', 'last_name' => 'Lovelace', 'name' => 'Ada Lovelace',
            'email' => 'ada@faculty.test', 'password' => 'unknown-random', 'role' => 'faculty', 'status' => 'active']);
    }

    private function send(User $user)
    {
        return $this->actingAs($this->admin)->post(route('faculty-manage.sign-in-link', $user));
    }

    public function test_enrolled_faculty_can_set_a_password_from_the_emailed_link_and_sign_in()
    {
        Notification::fake();
        $url = null;
        $this->send($this->ada)->assertSessionHas('success');
        Notification::assertSentTo($this->ada, FacultySignInLinkNotification::class, function ($n) use (&$url) {
            $url = $n->toMail($this->ada)->actionUrl;

            return true;
        });
        auth()->logout();

        $this->get($url)->assertOk()->assertSee('ada@faculty.test');
        $token = basename(parse_url($url, PHP_URL_PATH));
        $this->post(route('password.update'), ['token' => $token, 'email' => 'ada@faculty.test',
            'password' => 'engine1843', 'password_confirmation' => 'engine1843'])->assertRedirect(route('login'));
        $this->post('/login', ['email' => 'ada@faculty.test', 'password' => 'engine1843'])->assertRedirect(route('faculty.dashboard'));
    }

    public function test_button_shows_only_for_faculty_an_admin_added()
    {
        $page = fn () => $this->actingAs($this->admin)->get(route('faculty-manage.index', ['tab' => 'active']));
        $page()->assertSee(route('faculty-manage.sign-in-link', $this->ada));
        $this->ada->forceFill(['approved_at' => now()])->save();
        $page()->assertDontSee(route('faculty-manage.sign-in-link', $this->ada));
    }

    public function test_only_active_faculty_get_a_link_and_not_twice_in_a_row()
    {
        Notification::fake();
        $this->send($this->admin)->assertNotFound();
        foreach (['pending', 'inactive', 'rejected'] as $status) {
            $this->ada->forceFill(['status' => $status])->save();
            $this->send($this->ada)->assertSessionHas('warning');
        }
        Notification::assertNothingSent();

        $this->ada->forceFill(['status' => 'active'])->save();
        $this->send($this->ada)->assertSessionHas('success');
        $this->send($this->ada)->assertSessionHas('warning', fn ($m) => str_contains($m, 'just sent'));
        Notification::assertCount(1);

        $this->actingAs($this->ada)->post(route('faculty-manage.sign-in-link', $this->ada));
        Notification::assertCount(1); // faculty can't use the admin action
    }

    public function test_a_mail_failure_is_reported_and_can_be_retried_at_once()
    {
        Mail::extend('broken', fn () => throw new \RuntimeException('mail down'));
        config(['mail.default' => 'broken', 'mail.mailers.broken' => ['transport' => 'broken']]);

        $this->send($this->ada)->assertSessionHas('error');
        $this->assertSame(0, DB::table('password_reset_tokens')->count());
    }

    public function test_registering_again_points_to_setting_a_password()
    {
        $this->get('/register')->assertSee('Already enrolled at the door')->assertSee(route('password.request'), false);

        $this->post('/register', ['employee_student_id' => 'FAC-ADA', 'first_name' => 'Ada', 'last_name' => 'Lovelace',
            'email' => 'ada@faculty.test', 'password' => 'engine1843', 'password_confirmation' => 'engine1843'])
            ->assertSessionHasErrors([
                'email' => 'This email already has an account. If an administrator enrolled you, use "Set your password" below instead of registering.',
                'employee_student_id',
            ]);
    }
}
