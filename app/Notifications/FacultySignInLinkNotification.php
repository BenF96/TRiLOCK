<?php

namespace App\Notifications;

use App\Support\PasswordLink;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Invites faculty an admin already enrolled to choose a password for the web dashboard. */
class FacultySignInLinkNotification extends Notification
{
    use Queueable;

    public function __construct(private readonly string $token) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject(PasswordLink::subject(config('app.name').': set your password'))
            ->greeting("Hello {$notifiable->first_name},")
            ->line('An administrator has given you access to the faculty dashboard, where you can unlock the door from your phone. Choose a password to start using it.')
            ->action('Set your password', route('password.reset', ['token' => $this->token, 'email' => $notifiable->email]))
            ->line('This link works for '.config('auth.passwords.users.expire').' minutes. If it has expired, use "Forgot password" on the sign-in page to get a new one.')
            ->line('Only the newest link works: if you were sent more than one, use the latest email.')
            ->line('Your card, fingerprints and PIN at the door stay the same.');
    }
}
