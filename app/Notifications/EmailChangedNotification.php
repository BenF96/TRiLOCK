<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Sent to the OLD address when an account's login email is changed. Without it, someone
 * holding a signed-in session could move the email to an address they control and then
 * take the account over with a password reset - and the owner would never hear of it.
 */
class EmailChangedNotification extends Notification
{
    use Queueable;

    public function __construct(
        private readonly string $newEmail,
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
            ->subject(config('app.name').': your sign-in email was changed')
            ->line('The sign-in email for your '.config('app.name').' account was just changed from this address to '.self::mask($this->newEmail).'.')
            ->line("When: {$this->when}")
            ->line("From IP address: {$this->ip}")
            ->line('Password reset links now go to the new address, not this one.')
            ->line('If you did not do this, contact your system administrator immediately - someone else may have access to your account.');
    }

    /** "jdoe@example.com" -> "j***@example.com": enough to recognise, not to harvest. */
    private static function mask(string $email): string
    {
        [$local, $domain] = array_pad(explode('@', $email, 2), 2, '');

        return mb_substr($local, 0, 1).'***@'.$domain;
    }
}
