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

        $ada = \App\Models\User::factory()->create(['role' => 'faculty', 'status' => 'active', 'email' => 'ada@faculty.test']);
        $token = \Illuminate\Support\Facades\Password::createToken($ada); // a dead link shows no form

        foreach (['/register', "/reset-password/{$token}?email=ada@faculty.test"] as $url) {
            $html = $this->get($url)->assertOk()->getContent();
            $this->assertSame(2, substr_count($html, 'aria-label="Show or hide password"'), $url);
            foreach (['password', 'password_confirmation'] as $id) {
                $this->assertStringContainsString('type="password" name="' . $id . '"', $html); // hidden by default
                $this->assertStringContainsString("getElementById('{$id}')", $html);
            }
        }
    }

    public function test_faculty_account_page_can_show_all_three_password_fields()
    {
        $this->withoutVite();
        $ada = \App\Models\User::create(['employee_student_id' => 'FAC-1', 'first_name' => 'Ada', 'last_name' => 'Lovelace', 'name' => 'Ada Lovelace',
            'email' => 'ada@faculty.test', 'password' => 'engine1843', 'role' => 'faculty', 'status' => 'active']);

        $html = $this->actingAs($ada)->get(route('faculty.account'))->assertOk()->getContent();
        $this->assertSame(3, substr_count($html, 'aria-label="Show or hide password"'));
        foreach (['password', 'password_confirmation', 'current_password'] as $id) {
            $this->assertStringContainsString('id="' . $id . '" type="password"', $html); // hidden by default
            $this->assertStringContainsString("getElementById('{$id}')", $html);
        }
    }
}
