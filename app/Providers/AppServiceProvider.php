<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Symfony\Component\Mailer\Bridge\Brevo\Transport\BrevoTransportFactory;
use Symfony\Component\Mailer\Transport\Dsn;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // MAIL_MAILER=brevo: Brevo's HTTPS API (Symfony bridge), not SMTP - Render blocks
        // outbound SMTP ports, so an SMTP relay would never connect from production.
        // Pending-registration badge on the admin sidebar's Manage Faculty item
        View::composer('layouts.app', function ($view) {
            $view->with('pendingFacultyNavCount', auth()->check() ? \App\Models\User::pendingFaculty()->count() : 0);
        });

        Mail::extend('brevo', fn () => (new BrevoTransportFactory)->create(
            new Dsn('brevo+api', 'default', config('services.brevo.key'))
        ));

        if ($this->app->environment('production')) {
            URL::forceScheme('https');
        }

        // ESP32 devices poll frequently (heartbeat/enrollment status), so this is
        // generous per-device throughput rather than a login-style guard.
        RateLimiter::for('hardware-api', function ($request) {
            $key = $request->header('X-Device-Token') ?: $request->bearerToken() ?: $request->ip();

            return Limit::perMinute(120)->by($key);
        });
    }
}
