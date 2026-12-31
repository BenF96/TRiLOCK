<?php

namespace App\Support;

use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Set / reset password links. An account has one working link at a time: sending another
 * cancels the one before, so people opening an older email find it dead.
 */
final class PasswordLink
{
    /**
     * When each address was sent the link that still works; addresses without one are absent.
     *
     * @param  iterable<string>  $emails
     * @return Collection<string, Carbon>
     */
    public static function liveSentAt(iterable $emails): Collection
    {
        return DB::table(config('auth.passwords.users.table'))
            ->whereIn('email', collect($emails)->all())
            ->where('created_at', '>', now()->subMinutes(config('auth.passwords.users.expire')))
            ->pluck('created_at', 'email')
            ->map(fn ($at) => Carbon::parse($at));
    }

    /** Dated subject, so mail apps don't fold several links into one conversation. */
    public static function subject(string $subject): string
    {
        return $subject.' (link sent '.now()->format('M j, g:i:s A').')';
    }
}
