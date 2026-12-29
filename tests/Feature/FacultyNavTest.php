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

        foreach (['faculty.dashboard', 'faculty.account'] as $page) {
            $html = $this->get(route($page))->assertOk()->getContent();
            $this->assertStringContainsString('aria-controls="faculty-menu"', $html);
            // In the bar and in the burger menu, with the current page marked in both
            foreach (['#unlocks', '#enrollment', '#camera'] as $section) {
                $this->assertSame(2, substr_count($html, route('faculty.dashboard') . $section . '"'));
            }
            $this->assertSame(2, substr_count($html, 'action="' . route('logout') . '"'));
            $this->assertSame(2, preg_match_all('/href="' . preg_quote(route($page), '/') . '"[^>]*aria-current="page"/', $html));
        }

        $dashboard = $this->get(route('faculty.dashboard'))->getContent();
        foreach (['unlocks', 'enrollment', 'camera'] as $id) {
            $this->assertSame(1, substr_count($dashboard, 'id="' . $id . '"'));
        }
    }
}
