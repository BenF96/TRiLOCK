<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class FacultyNavTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_faculty_page_has_the_menu_and_its_links_lead_somewhere()
    {
        $this->withoutVite();
        $ada = User::create(['employee_student_id' => 'FAC-1', 'first_name' => 'Ada', 'last_name' => 'Lovelace', 'name' => 'Ada Lovelace',
            'email' => 'ada@faculty.test', 'password' => 'engine1843', 'role' => 'faculty', 'status' => 'active']);
        $this->actingAs($ada);

        $pages = ['faculty.dashboard', 'faculty.unlocks', 'faculty.enrollment', 'faculty.camera', 'faculty.account'];
        foreach ($pages as $page) {
            $html = $this->get(route($page))->assertOk()->getContent();
            $this->assertStringContainsString('aria-controls="faculty-menu"', $html);
            // Every page is in the bar and in the burger menu, the current one marked in both
            foreach ($pages as $link) {
                $marked = preg_match_all('/href="' . preg_quote(route($link), '/') . '"[^>]*aria-current="page"/', $html);
                $this->assertSame($link === $page ? 2 : 0, $marked);
                $this->assertGreaterThanOrEqual(2, substr_count($html, 'href="' . route($link) . '"'));
            }
            $this->assertSame(2, substr_count($html, 'action="' . route('logout') . '"'));
        }
    }

    public function test_dashboard_shows_only_the_doors_and_the_remote_unlock()
    {
        $this->withoutVite();
        $ada = User::create(['employee_student_id' => 'FAC-1', 'first_name' => 'Ada', 'last_name' => 'Lovelace', 'name' => 'Ada Lovelace',
            'email' => 'ada@faculty.test', 'password' => 'engine1843', 'role' => 'faculty', 'status' => 'active']);

        $this->actingAs($ada)->get(route('faculty.dashboard'))->assertOk()->assertSee('Door Status')
            ->assertDontSee('My Recent Unlocks')->assertDontSee('My Door Enrollment')->assertDontSee('My Camera Feed');
        $this->getJson(route('faculty.status'))->assertOk()->assertExactJson(['devices' => $this->getJson(route('faculty.status'))->json('devices'), 'last_unlock' => null]);
    }

    public function test_the_new_pages_are_for_faculty_only()
    {
        foreach (['unlocks', 'enrollment', 'camera'] as $page) {
            $this->get(route("faculty.{$page}"))->assertRedirect(route('login'));
        }
    }
}
