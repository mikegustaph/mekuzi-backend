<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class AccessCode extends Notification implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public function __construct(private string $code, private ?string $restaurant = null)
    {
        $this->afterCommit();
    }

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = new MailMessage;
        if ($this->restaurant !== null) {
            return $mail->subject('Restaurant workspace invitation')
                ->line("You have been invited to join {$this->restaurant}.")
                ->line('Use this invitation code when registering or in Your restaurants.')
                ->line($this->code)
                ->line('This code expires in 48 hours.');
        }

        return $mail->subject('Reset your Smart Restaurant Manager password')
            ->line('Open Smart Restaurant Manager and choose Forgot password, then Enter a reset code.')
            ->line($this->code)
            ->line('If you did not request this reset, you can ignore this email.');
    }
}
