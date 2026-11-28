<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class VerifyEmail extends Notification implements ShouldQueue
{
    use Queueable;

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $verificationUrl = rtrim(config('app.frontend_url'), '/')
            . '/verify-email'
            . '?id=' . $notifiable->getKey()
            . '&hash=' . sha1($notifiable->getEmailForVerification());

        return (new MailMessage)
            ->subject('Confirma tu correo · 3dlapiz')
            ->view('emails.verify-email', [
                'name' => $notifiable->first_name ?? null,
                'verificationUrl' => $verificationUrl,
            ]);
    }
}
