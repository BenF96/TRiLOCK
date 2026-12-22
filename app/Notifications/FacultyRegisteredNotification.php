<?php

namespace App\Notifications;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Tells active admins a faculty registration is waiting on the Manage Faculty page. */
class FacultyRegisteredNotification extends Notification
{
    use Queueable;

    public function __construct(private readonly User $faculty) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject(config('app.name').': new faculty registration to review')
            ->line("{$this->faculty->full_name} registered a faculty account and is waiting for approval.")
            ->line("Employee ID: {$this->faculty->employee_student_id}")
            ->line("Email: {$this->faculty->email} (approval is possible once they verify it)")
            ->action('Review on Manage Faculty', route('faculty-manage.index'))
            ->line('Check the employee ID against your records before approving: an approved faculty account can unlock the door remotely.');
    }
}
