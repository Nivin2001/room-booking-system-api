<?php

namespace App\Notifications;

use App\Notifications\Concerns\HasStableDatabaseNotificationKey;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use App\Models\Booking;
use App\Models\RefundOperation;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class RefundFailedNotification extends Notification implements ShouldQueue
{
    use Queueable, HasStableDatabaseNotificationKey;

    public function databaseNotificationKey(): ?string
    {
        return 'refund:'.$this->refundOperation->getKey();
    }
    public function __construct(
        public Booking $booking,
        public RefundOperation $refundOperation,
        public string $audience,
    ) {}

    public function via($notifiable): array
    {
        return ['database', 'mail'];
    }

    private function message(): string
    {
        $outcome = $this->refundOperation->status->value === 'canceled' ? 'was canceled' : 'failed';

        return $this->audience === 'customer'
            ? "Your refund {$outcome}. Please contact support for an update."
            : "A refund {$outcome}. Please review the refund operation.";
    }

    public function toDatabase($notifiable): array
    {
        return [
            'title' => 'Refund not completed',
            'message' => $this->message(),
            'booking_id' => $this->booking->id,
            'refund_id' => $this->refundOperation->id,
            'status' => $this->refundOperation->status->value,
        ];
    }

    public function toMail($notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Refund not completed')
            ->line($this->message())
            ->line('Booking ID: '.$this->booking->id);
    }
}
