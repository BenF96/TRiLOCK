<?php

namespace App\Providers;

use App\Support\PasswordLink;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Notifications\Messages\MailMessage;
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

        // Laravel's reset email, plus a dated subject and a note that older links are dead.
        ResetPassword::toMailUsing(fn ($notifiable, string $token) => (new MailMessage)
            ->subject(PasswordLink::subject('Reset your password'))
            ->line('You are receiving this email because we received a password reset request for your account.')
            ->action('Reset Password', route('password.reset', ['token' => $token, 'email' => $notifiable->getEmailForPasswordReset()]))
            ->line('This password reset link will expire in '.config('auth.passwords.users.expire').' minutes.')
            ->line('Only the newest link works: if you were sent more than one, use the latest email.')
            ->line('If you did not request a password reset, no further action is required.'));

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
