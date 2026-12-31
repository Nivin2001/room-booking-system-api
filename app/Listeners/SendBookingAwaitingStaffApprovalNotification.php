<?php

namespace App\Listeners;

use App\Enums\BookingStatus;
use App\Events\BookingAwaitingStaffApproval;
use App\Notifications\BookingAwaitingStaffApprovalNotification;
use Illuminate\Contracts\Queue\ShouldQueue;

class SendBookingAwaitingStaffApprovalNotification implements ShouldQueue
{
    public int $tries = 3;

    public int $backoff = 5;

    public function handle(BookingAwaitingStaffApproval $event): void
    {
        $booking = $event->booking->fresh([
            'space.responsibleStaff',
        ]);

        if (
            ! $booking ||
            $booking->status !== BookingStatus::PendingStaffApproval
        ) {
            return;
        }

        $staff = $booking->space?->responsibleStaff;

        if (! $staff || $staff->role !== 'staff') {
            return;
        }

        $staff->notify(
            new BookingAwaitingStaffApprovalNotification($booking)
        );
    }
}
