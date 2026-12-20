<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lowercase the "email" field of every web form before validation sees it.
 *
 * Postgres compares strings case-sensitively, so without this "Juan@School.edu" and
 * "juan@school.edu" are different accounts: sign-in and password-reset lookups miss, and
 * the unique:users,email rule lets a second account in with different casing. User also
 * lowercases on save (see User::email()); this keeps the validators and the lookups in
 * step with what is stored.
 */
class NormalizeEmailInput
{
    public function handle(Request $request, Closure $next): Response
    {
        $email = $request->input('email');

        if (is_string($email)) {
            $request->merge(['email' => Str::lower(trim($email))]);
        }

        return $next($request);
    }
}
