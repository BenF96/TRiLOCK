<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Disabling a card used to leave its bypass_mfa flag set, so re-enabling it quietly
 * restored bypass (skipping the admin limit) and the dead card kept using a bypass slot.
 * Cards are now un-flagged when disabled; this clears the flag on cards already
 * disabled or lost. Not reversible - which cards had the stale flag isn't recorded.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('rfid_cards')
            ->where('bypass_mfa', true)
            ->where('status', '!=', 'active')
            ->update(['bypass_mfa' => false]);
    }

    public function down(): void
    {
        // Intentionally empty
    }
};
