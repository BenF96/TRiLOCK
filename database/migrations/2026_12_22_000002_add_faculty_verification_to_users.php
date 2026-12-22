<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Faculty verification: a self-registered faculty account is 'pending' until the
 * registrant verifies their email AND an admin approves it on the Faculty Approvals page
 * (or 'rejected'). This keeps "awaiting approval" apart from 'inactive', which now only
 * means an admin suspended an account. Who approved / rejected it, when and why is kept.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            if (!Schema::hasColumn('users', 'approved_at')) {
                $table->timestamp('approved_at')->nullable();
                $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('rejected_at')->nullable();
                $table->string('rejection_reason', 500)->nullable();
            }
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE users DROP CONSTRAINT IF EXISTS users_status_check');
            DB::statement("ALTER TABLE users ADD CONSTRAINT users_status_check CHECK (status IN ('active', 'inactive', 'pending', 'rejected'))");
        }

        // Registrations used to wait as 'inactive' - move inactive faculty into the new
        // queue. A faculty account an admin had suspended lands there too; it simply
        // needs approving again, which is a deliberate admin decision either way.
        // They registered before email verification existed, so they count as verified
        // (decided with the owner) - otherwise none of them could be approved until each
        // clicked a fresh link.
        DB::table('users')->where('role', 'faculty')->where('status', 'inactive')->whereNull('email_verified_at')
            ->update(['email_verified_at' => now()]);
        DB::table('users')->where('role', 'faculty')->where('status', 'inactive')->update(['status' => 'pending']);
    }

    public function down(): void
    {
        DB::table('users')->whereIn('status', ['pending', 'rejected'])->update(['status' => 'inactive']);

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE users DROP CONSTRAINT IF EXISTS users_status_check');
            DB::statement("ALTER TABLE users ADD CONSTRAINT users_status_check CHECK (status IN ('active', 'inactive'))");
        }

        Schema::table('users', function (Blueprint $table) {
            if (Schema::hasColumn('users', 'approved_at')) {
                $table->dropConstrainedForeignId('approved_by');
                $table->dropColumn(['approved_at', 'rejected_at', 'rejection_reason']);
            }
        });
    }
};
