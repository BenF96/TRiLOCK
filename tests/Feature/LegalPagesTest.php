<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Public Privacy Policy / Terms pages, and consent on faculty registration. */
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

    public function test_sign_in_and_registration_link_to_both()
    {
        foreach (['/login', '/register', '/forgot-password'] as $url) {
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

    public function test_registration_requires_agreeing_and_records_when()
    {
        $this->post('/register', $this->registration())->assertSessionHasErrors('accept_terms');
        $this->assertFalse(User::where('email', 'ada.tos@faculty.test')->exists());

        $this->freezeSecond();
        $this->post('/register', $this->registration(['accept_terms' => '1']))->assertSessionHasNoErrors();

        $this->assertEquals(now(), User::where('email', 'ada.tos@faculty.test')->value('terms_accepted_at'));
    }
}
