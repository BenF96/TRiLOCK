<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/** Faculty who never had a web password: forgot password -> emailed link -> sign in. */
class FacultyFirstPasswordTest extends TestCase
{
    use RefreshDatabase;

    private const EMAIL = 'new.faculty@school.edu';
    private const NO_MATCH = 'The provided credentials do not match our records.';

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(\Database\Seeders\TriLockTestSeeder::class);
        $this->admin = User::where('role', 'admin')->firstOrFail();
        Notification::fake();
    }

    private function enrollByAdmin(): User
    {
        $this->actingAs($this->admin)->post(route('users.store'), [
            'employee_student_id' => 'FAC-9001', 'first_name' => 'New', 'middle_name' => '', 'last_name' => 'Faculty',
            'email' => self::EMAIL, 'role' => 'faculty', 'status' => 'active',
        ])->assertRedirect(route('users.index'))->assertSessionHasNoErrors();
        $this->post('/logout');
        $this->assertGuest();

        return User::where('email', self::EMAIL)->firstOrFail();
    }

    private function signIn(string $password)
    {
        return $this->post('/login', ['email' => self::EMAIL, 'password' => $password]);
    }

    private function requestLink(): void
    {
        $this->post('/forgot-password', ['email' => self::EMAIL])
            ->assertSessionHas('status')->assertSessionHasNoErrors();
    }

    /** Opens the link exactly as emailed, then submits the form it shows. */
    private function redeem(string $url, string $password)
    {
        $page = $this->get($url)->assertOk()->assertSee(self::EMAIL);
        preg_match('/name="token" value="([^"]+)"/', $page->getContent(), $m);

        return $this->post('/reset-password', [
            'token' => $m[1], 'email' => self::EMAIL,
            'password' => $password, 'password_confirmation' => $password,
        ]);
    }

    /** @return list<string> */
    private function emailedLinks(User $user): array
    {
        return Notification::sent($user, ResetPassword::class)
            ->map(fn ($n) => $n->toMail($user)->actionUrl)->values()->all();
    }

    public function test_enrolled_faculty_can_sign_in_after_setting_a_password_from_the_emailed_link()
    {
        $user = $this->enrollByAdmin();
        $this->signIn('my-new-pass1')->assertSessionHasErrors(['email' => self::NO_MATCH]);

        $this->requestLink();
        $this->redeem($this->emailedLinks($user)[0], 'my-new-pass1')
            ->assertRedirect(route('login'))->assertSessionHasNoErrors();

        $this->signIn('my-new-pass1')->assertRedirect(route('faculty.dashboard'));
        $this->assertAuthenticatedAs($user->fresh());
    }

    public function test_requesting_a_link_without_using_it_does_not_enable_sign_in()
    {
        $this->enrollByAdmin();
        $this->requestLink();

        $this->signIn('my-new-pass1')->assertSessionHasErrors(['email' => self::NO_MATCH]);
        $this->assertGuest();
    }

    public function test_only_the_newest_link_works()
    {
        $user = $this->enrollByAdmin();
        $this->requestLink();
        $this->travel(2)->minutes();
        $this->requestLink();
        [$first, $second] = $this->emailedLinks($user);

        // Said on opening it, before a password is typed
        $this->get($first)->assertOk()->assertSee('This link no longer works')->assertDontSee('name="password"', false);
        $this->post('/reset-password', [
            'token' => basename(parse_url($first, PHP_URL_PATH)), 'email' => self::EMAIL,
            'password' => 'my-new-pass1', 'password_confirmation' => 'my-new-pass1',
        ])->assertSessionHasErrors('email');
        $this->signIn('my-new-pass1')->assertSessionHasErrors(['email' => self::NO_MATCH]);

        $this->redeem($second, 'my-new-pass1')->assertSessionHasNoErrors();
        $this->signIn('my-new-pass1')->assertRedirect(route('faculty.dashboard'));
    }

    public function test_dead_link_page_does_not_reveal_whether_the_email_has_an_account()
    {
        $this->enrollByAdmin();
        $this->requestLink();

        $this->get('/login'); // shows, and so clears, the "link sent" banner

        $known = $this->get('/reset-password/bogus?email='.self::EMAIL)->assertSee('This link no longer works');
        $unknown = $this->get('/reset-password/bogus?email=nobody@school.edu');
        $this->assertSame($known->getContent(), $unknown->getContent());
        $this->get('/reset-password/bogus')->assertOk()->assertSee('This link no longer works');
        $this->get('/reset-password/bogus?email[]=x')->assertOk()->assertSee('This link no longer works');
    }

    public function test_each_email_has_its_own_subject()
    {
        $user = $this->enrollByAdmin();
        $subject = fn ($n) => $n->toMail($user)->subject;
        $links = [new ResetPassword('t'), new \App\Notifications\FacultySignInLinkNotification('t')];
        $before = array_map($subject, $links);
        $this->travel(2)->minutes();

        foreach ($links as $i => $link) {
            $this->assertStringContainsString('link sent', $before[$i]);
            $this->assertNotSame($before[$i], $subject($link));
        }
    }

    public function test_forgot_password_does_not_create_an_account()
    {
        $this->requestLink();

        Notification::assertNothingSent();
        $this->assertDatabaseMissing('users', ['email' => self::EMAIL]);
        $this->signIn('my-new-pass1')->assertSessionHasErrors(['email' => self::NO_MATCH]);
    }

    public function test_registered_faculty_gets_no_link_until_approved_then_signs_in_with_their_password()
    {
        $this->post(route('faculty.register.store'), [
            'employee_student_id' => 'FAC-9002', 'first_name' => 'New', 'last_name' => 'Faculty',
            'email' => self::EMAIL, 'password' => 'my-new-pass1', 'password_confirmation' => 'my-new-pass1',
        ])->assertRedirect(route('login'))->assertSessionHasNoErrors();
        $user = User::where('email', self::EMAIL)->firstOrFail();

        $this->requestLink();
        Notification::assertNotSentTo($user, ResetPassword::class);
        $this->signIn('my-new-pass1')->assertSessionHasErrors('email');
        $this->assertStringContainsString('awaiting administrator approval', session('errors')->first('email'));

        $this->actingAs($this->admin)->post(route('faculty-manage.approve', $user));
        $this->post('/logout');
        $this->signIn('my-new-pass1')->assertRedirect(route('faculty.dashboard'));
    }
}
