<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ShowPasswordTest extends TestCase
{
    use RefreshDatabase;

    public function test_registration_and_reset_can_show_both_password_fields()
    {
        $this->withoutVite();

        foreach (['/register', '/reset-password/some-token?email=ada@faculty.test'] as $url) {
            $html = $this->get($url)->assertOk()->getContent();
            $this->assertSame(2, substr_count($html, 'aria-label="Show or hide password"'), $url);
            foreach (['password', 'password_confirmation'] as $id) {
                $this->assertStringContainsString('type="password" name="' . $id . '"', $html); // hidden by default
                $this->assertStringContainsString("getElementById('{$id}')", $html);
            }
        }
    }
}
