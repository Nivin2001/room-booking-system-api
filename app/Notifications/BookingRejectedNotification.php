<?php

namespace App\Notifications;

use App\Notifications\Concerns\HasStableDatabaseNotificationKey;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class BookingRejectedNotification extends Notification implements ShouldQueue
{
    use Queueable, HasStableDatabaseNotificationKey;

    /**
     * Create a new notification instance.
     */

     public function __construct(
        public $booking,
        public $reason
    ) {}

    public function via($notifiable)
    {
        return ['mail','database'];
    }

    public function toMail($notifiable)
    {
        $message = (new MailMessage)
            ->subject('Booking Rejected ❌')
            ->line('Your booking has been rejected.')
            ->line('Space ID: ' . $this->booking->space_id)
            ->line('Start: ' . $this->booking->start_time)
            ->line('End: ' . $this->booking->end_time);

        if (filled($this->reason)) {
            $message->line('Reason: '.$this->reason);
        }

        return $message;
    }

           public function toDatabase($notifiable)
    {
        return [
            'title' => 'Booking Rejected',
            'message' => 'Your booking has been rejected',
            'booking_id' => $this->booking->id,
            'status' => 'rejected',
            'space_id' => $this->booking->space_id,
            'time' => $this->booking->end_time,
            'start_time' => $this->booking->start_time,
            'end_time' => $this->booking->end_time,
            'reason' => $this->reason,
        ];
    }

    /**
     * Get the array representation of the notification.
     *
     * @return array<string, mixed>
     */
  public function toArray($notifiable)
{
    return $this->toDatabase($notifiable);
}
}
