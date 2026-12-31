<?php

namespace App\Notifications;

use App\Models\Booking;
use App\Notifications\Concerns\HasStableDatabaseNotificationKey;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

class BookingAwaitingStaffApprovalNotification extends Notification implements ShouldQueue
{
    use Queueable, HasStableDatabaseNotificationKey;

    public function __construct(protected Booking $booking)
    {
    }

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toDatabase(object $notifiable): array
    {
        return [
            'title' => 'حجز جديد بانتظار موافقتك',
            'message' => 'يوجد حجز جديد مدفوع بانتظار مراجعتك والموافقة عليه.',
            'booking_id' => $this->booking->id,
            'status' => $this->booking->status?->value,
            'space_id' => $this->booking->space_id,
            'space_name' => $this->booking->space?->title,
            'time' => $this->booking->start_time,
            'start_time' => $this->booking->start_time,
            'end_time' => $this->booking->end_time,
        ];
    }

    public function toArray(object $notifiable): array
    {
        return $this->toDatabase($notifiable);
    }
}
