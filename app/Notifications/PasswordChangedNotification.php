<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Tells the account owner their password was just reset, so a reset they didn't make
 * (a takeover) doesn't go unnoticed.
 */
class PasswordChangedNotification extends Notification
{
    use Queueable;

    public function __construct(
        private readonly string $ip,
        private readonly string $when,
    ) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject(config('app.name').': your password was changed')
            ->line('The password for your '.config('app.name').' account was just reset using a password reset link.')
            ->line("When: {$this->when}")
            ->line("From IP address: {$this->ip}")
            ->line('Your other signed-in sessions have been logged out.')
            ->line('If you did not do this, contact your system administrator immediately - someone else may have access to your email.')
            ->action('Sign in', route('login'));
    }
}
