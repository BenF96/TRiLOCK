<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Tells a faculty registrant the admin's decision: approved (can sign in) or not. */
class FacultyDecisionNotification extends Notification
{
    use Queueable;

    public function __construct(
        private readonly bool $approved,
        private readonly ?string $reason = null,
    ) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)->greeting("Hello {$notifiable->first_name},");

        if ($this->approved) {
            return $mail
                ->subject(config('app.name').': your faculty account is approved')
                ->line('An administrator has approved your faculty account. You can now sign in.')
                ->action('Sign in', route('login'));
        }

        $mail->subject(config('app.name').': your faculty registration was not approved')
            ->line('An administrator reviewed your faculty registration and did not approve it.');
        if ($this->reason) {
            $mail->line("Reason: {$this->reason}");
        }

        return $mail->line('If you think this is a mistake, contact your system administrator.');
    }
}
