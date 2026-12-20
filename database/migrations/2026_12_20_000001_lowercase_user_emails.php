<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Lowercase stored emails to match User::setEmailAttribute() and NormalizeEmailInput.
 * Postgres compares case-sensitively, so a user saved as "Juan@School.edu" could not sign
 * in or get a reset link by typing "juan@school.edu".
 */
return new class extends Migration
{
    public function up(): void
    {
        // Oldest first, so on a collision the original account keeps the lowercase email
        $existing = DB::table('users')->whereNotNull('email')->orderBy('id')->pluck('email', 'id');
        $taken = array_flip($existing->all());

        foreach ($existing as $id => $email) {
            $lower = mb_strtolower(trim($email));
            if ($lower === $email) {
                continue;
            }

            // Two accounts differ only by case - leave this one for an admin to resolve
            // rather than violate the unique index.
            if (isset($taken[$lower])) {
                Log::warning("lowercase_user_emails: user #{$id} ({$email}) duplicates an existing {$lower} - left unchanged");
                continue;
            }

            DB::table('users')->where('id', $id)->update(['email' => $lower]);
            unset($taken[$email]);
            $taken[$lower] = $id;
        }

        // Outstanding reset tokens are keyed by the old spelling and expire within the
        // hour anyway; drop the mixed-case ones so they can't linger.
        DB::table('password_reset_tokens')->whereRaw('email <> LOWER(email)')->delete();
    }

    public function down(): void
    {
        // Lowercase emails are still valid; nothing to undo.
    }
};
