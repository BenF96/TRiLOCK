<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Where a remote (admin/faculty) unlock was requested from. Remote unlocks work from
 * anywhere on the Internet, so the IP is the only trace of where one came from.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('access_logs', function (Blueprint $table) {
            $table->string('remote_ip', 45)->nullable()->after('device_id');
        });
    }

    public function down(): void
    {
        Schema::table('access_logs', function (Blueprint $table) {
            $table->dropColumn('remote_ip');
        });
    }
};
