<?php

namespace App\Notifications;

use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Notifications\Messages\MailMessage;

class VerifyEmailNotification extends VerifyEmail
{
    public function toMail($notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('تأكيد عنوان البريد الإلكتروني')
            ->greeting('مرحبًا،')
            ->line('يرجى تأكيد ملكية بريدك الإلكتروني لإتمام الحجوزات وبدء الدفع.')
            ->action('تأكيد البريد الإلكتروني', $this->verificationUrl($notifiable))
            ->line('إذا لم تنشئ هذا الحساب، يمكنك تجاهل هذه الرسالة.');
    }
}
