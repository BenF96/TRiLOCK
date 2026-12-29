<?php

namespace Tests\Feature;

use App\Models\AccessLog;
use App\Models\DoorLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Dates read "Dec 29, 2026" and times are 12-hour on every page that lists records. */
class DisplayFormatTest extends TestCase
{
    use RefreshDatabase;

    public function test_pages_and_export_use_the_readable_format()
    {
        $this->withoutVite();
        $this->seed(\Database\Seeders\TriLockTestSeeder::class);
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-12-29 14:42:30'));
        $ada = User::create(['employee_student_id' => 'FAC-1', 'first_name' => 'Ada', 'last_name' => 'Lovelace', 'name' => 'Ada Lovelace',
            'email' => 'ada@faculty.test', 'password' => 'engine1843', 'role' => 'faculty', 'status' => 'active']);
        $log = AccessLog::create(['user_id' => $ada->id, 'authentication_method' => 'manual_remote', 'access_type' => 'entry', 'door_status' => 'unlocked',
            'captured_image' => 'https://img.test/a.jpg', 'date' => '2026-12-29', 'time' => '14:42:30']);
        DoorLog::create(['status' => 'unlocked', 'opened_at' => now()]);

        $this->actingAs(User::where('role', 'admin')->firstOrFail());
        foreach (['dashboard', 'logs.index', 'camera.index', 'reports.index', 'faculty-manage.history', 'door.index'] as $page) {
            $this->get(route($page))->assertOk()->assertSee('Dec 29, 2026')->assertSee('2:42:30 PM')->assertDontSee('14:42:30');
        }
        foreach (['bypass.index', 'fingerprints.index', 'pins.index', 'rfid.index', 'faculty-manage.index'] as $page) {
            $this->get(route($page))->assertOk();
        }
        $csv = $this->get(route('reports.export-csv'))->assertOk()->streamedContent();
        $this->assertStringContainsString('"Dec 29, 2026","2:42:30 PM"', $csv);

        $this->flushSession();
        $this->actingAs($ada)->getJson(route('faculty.unlocks'))
            ->assertJsonPath('items.0.date', 'Dec 29, 2026')->assertJsonPath('items.0.at', '2:42:30 PM');
        $this->getJson(route('faculty.camera'))
            ->assertJsonPath('items.0.date', 'Dec 29, 2026')->assertJsonPath('items.0.at', '2:42:30 PM');

        // Stored values are untouched, so filters and sorting keep working
        $this->assertSame(['2026-12-29', '14:42:30'], [$log->fresh()->date, $log->fresh()->time]);
        // Midnight and noon
        $this->assertSame('12:05:00 AM', (new AccessLog(['time' => '00:05:00']))->time_label);
        $this->assertSame('12:05:00 PM', (new AccessLog(['time' => '12:05:00']))->time_label);
    }
}
