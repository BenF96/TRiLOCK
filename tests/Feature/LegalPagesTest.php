<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Public Privacy Policy / Terms pages. Registration itself doesn't ask for agreement. */
class LegalPagesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    public function test_pages_are_public_and_show_a_placeholder_until_configured()
    {
        config(['trilock.organization' => null, 'trilock.privacy_contact' => null]);

        $this->get('/privacy')->assertOk()->assertSee('Privacy Policy')
            ->assertSee('set TRILOCK_ORGANIZATION')->assertSee('set TRILOCK_PRIVACY_CONTACT')
            ->assertSee('never uploaded'); // fingerprint templates stay on the sensor
        $this->get('/terms')->assertOk()->assertSee('Terms &amp; Conditions', false)->assertSee('Acceptable use');
    }

    public function test_pages_use_the_configured_school_and_contact()
    {
        config(['trilock.organization' => 'Sample State University', 'trilock.privacy_contact' => 'dpo@sample.edu']);

        $this->get('/privacy')->assertSee('Sample State University')->assertSee('mailto:dpo@sample.edu', false)
            ->assertDontSee('set TRILOCK_ORGANIZATION');
        $this->get('/terms')->assertSee('Sample State University');
    }

    public function test_sign_in_pages_link_to_both()
    {
        foreach (['/login', '/forgot-password'] as $url) {
            $this->get($url)->assertOk()
                ->assertSee(route('legal.privacy'), false)->assertSee(route('legal.terms'), false);
        }
    }

    private function registration(array $extra = []): array
    {
        return array_merge([
            'employee_student_id' => 'FAC-TOS', 'first_name' => 'Ada', 'last_name' => 'Lovelace',
            'email' => 'ada.tos@faculty.test', 'password' => 'engine1843', 'password_confirmation' => 'engine1843',
        ], $extra);
    }

    public function test_registration_does_not_mention_or_require_the_terms()
    {
        $this->get('/register')->assertOk()->assertDontSee('accept_terms')
            ->assertDontSee(route('legal.privacy'), false)->assertDontSee(route('legal.terms'), false);

        $this->post('/register', $this->registration())->assertSessionHasNoErrors();
        $this->assertNull(User::where('email', 'ada.tos@faculty.test')->firstOrFail()->terms_accepted_at);
    }
}
