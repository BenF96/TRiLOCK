<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** The Privacy Policy and Terms pages were removed: no page may still link to them. */
class NoLegalPagesTest extends TestCase
{
    use RefreshDatabase;

    public function test_pages_are_gone_and_nothing_links_to_them()
    {
        $this->withoutVite();
        $this->seed(\Database\Seeders\TriLockTestSeeder::class);

        $this->get('/privacy')->assertNotFound();
        $this->get('/terms')->assertNotFound();

        $clean = fn ($url) => $this->get($url)->assertOk()->assertDontSee('Privacy')->assertDontSee('Terms');
        foreach (['/login', '/register', '/forgot-password', '/reset-password/token'] as $url) {
            $clean($url);
        }
        $this->actingAs(User::where('role', 'admin')->firstOrFail());
        $clean(route('dashboard'));
        $this->flushSession(); // a session is tied to one account's password
        $this->actingAs(User::create(['employee_student_id' => 'FAC-1', 'first_name' => 'Ada', 'last_name' => 'Lovelace', 'name' => 'Ada Lovelace',
            'email' => 'ada@faculty.test', 'password' => 'engine1843', 'role' => 'faculty', 'status' => 'active']));
        $clean(route('faculty.dashboard'));
        $clean(route('faculty.account'));
    }
}
