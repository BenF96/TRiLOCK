<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\URL;

/**
 * Sent on faculty self-registration: the signed link proves the registrant owns the
 * address before an admin can approve the account (password resets go to it).
 */
class VerifyFacultyEmailNotification extends Notification
{
    use Queueable;

    public const EXPIRES_HOURS = 24;

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public static function urlFor(object $notifiable): string
    {
        return URL::temporarySignedRoute('faculty.verify-email', now()->addHours(self::EXPIRES_HOURS), [
            'user' => $notifiable->getKey(),
            'hash' => sha1($notifiable->email),
        ]);
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject(config('app.name').': verify your email address')
            ->greeting("Hello {$notifiable->first_name},")
            ->line('Thanks for registering a faculty account. Please confirm this is your email address.')
            ->action('Verify email address', self::urlFor($notifiable))
            ->line('This link expires in '.self::EXPIRES_HOURS.' hours.')
            ->line('After you verify, an administrator will review your registration. You can sign in once it is approved.')
            ->line('If you did not register, you can ignore this email.');
    }
}
