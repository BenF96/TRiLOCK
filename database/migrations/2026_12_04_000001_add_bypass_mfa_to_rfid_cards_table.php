<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Admin-designated "bypass" RFID cards: a card flagged bypass_mfa unlocks the door on a
 * tap alone, skipping the fingerprint + PIN factors. Off by default for every card.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('rfid_cards', 'bypass_mfa')) {
            Schema::table('rfid_cards', function (Blueprint $table) {
                $table->boolean('bypass_mfa')->default(false)->after('status');
            });
        }

        // Postgres carries a CHECK constraint on access_logs.authentication_method (see
        // database/supabase_schema.sql) - widen it for the bypass methods.
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE access_logs DROP CONSTRAINT IF EXISTS access_logs_authentication_method_check');
            DB::statement("ALTER TABLE access_logs ADD CONSTRAINT access_logs_authentication_method_check CHECK (authentication_method IN ('rfid', 'fingerprint', 'rfid_fingerprint', 'pin', 'multi_factor', 'multi_factor_offline', 'rfid_bypass', 'rfid_bypass_offline', 'triple_auth', 'unauthorized', 'manual_remote'))");
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE access_logs DROP CONSTRAINT IF EXISTS access_logs_authentication_method_check');
            DB::statement("ALTER TABLE access_logs ADD CONSTRAINT access_logs_authentication_method_check CHECK (authentication_method IN ('rfid', 'fingerprint', 'rfid_fingerprint', 'pin', 'multi_factor', 'multi_factor_offline', 'triple_auth', 'unauthorized', 'manual_remote')) NOT VALID");
        }

        if (Schema::hasColumn('rfid_cards', 'bypass_mfa')) {
            Schema::table('rfid_cards', function (Blueprint $table) {
                $table->dropColumn('bypass_mfa');
            });
        }
    }
};
