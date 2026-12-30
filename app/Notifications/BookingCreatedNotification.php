<?php

namespace App\Notifications;

use App\Notifications\Concerns\HasStableDatabaseNotificationKey;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class  BookingCreatedNotification extends Notification implements ShouldQueue
{
    use Queueable, HasStableDatabaseNotificationKey;

        protected $booking;
    /**
     * Create a new notification instance.
     */
     public function __construct($booking)
    {
        $this->booking = $booking;
    }

    /**
     * Get the notification's delivery channels.
     *
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail','database'];
    }

    /**
     * Get the mail representation of the notification.
     */
      public function toMail($notifiable)
    {
        return (new \Illuminate\Notifications\Messages\MailMessage)
            ->subject('Booking Created ✅')
            ->line('Your booking has been created successfully.')
            ->line('Space ID: ' . $this->booking->space_id)
            ->line('Start: ' . $this->booking->start_time)
            ->line('End: ' . $this->booking->end_time)
            ->line('Thank you for using our app!');
    }
       public function toDatabase($notifiable)
    {
        return [
            'title' => 'Booking Created',
            'message' => 'Your booking has been created.',
            'booking_id' => $this->booking->id,
            'status' => $this->booking->status?->value,
            'space_id' => $this->booking->space_id,
            'time' => $this->booking->start_time,
            'start_time' => $this->booking->start_time,
            'end_time' => $this->booking->end_time,
        ];
    }


    /**
     * Get the array representation of the notification.
     *
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return $this->toDatabase($notifiable);
    }
}
