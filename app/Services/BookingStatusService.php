<?php
namespace App\Services;

use App\Enums\BookingStatus;
use App\Events\BookingAwaitingStaffApproval;
use App\Events\BookingCancelled;
use App\Models\Booking;
use Illuminate\Support\Facades\DB;

class BookingStatusService
{
    public static function changeStatus(
        Booking $booking,
        BookingStatus $newStatus,
        array $attributes = []
    ): void {
        $currentStatus = $booking->status;

        if (! $currentStatus->canTransitionTo($newStatus)) {
            throw new \DomainException(
                "Invalid booking status transition: {$currentStatus->value} -> {$newStatus->value}"
            );
        }

        $updated = $booking->update(array_merge([
            'status' => $newStatus,
        ], $attributes));

        if (! $updated) {
            return;
        }

        if ($newStatus === BookingStatus::PendingStaffApproval) {
            DB::afterCommit(function () use ($booking) {
                $freshBooking = $booking->fresh();

                if ($freshBooking) {
                    event(new BookingAwaitingStaffApproval($freshBooking));
                }
            });
        }

        if (
            $newStatus === BookingStatus::Cancelled &&
            $booking->status === BookingStatus::Cancelled
        ) {
            DB::afterCommit(fn () => event(new BookingCancelled($booking)));
        }
    }
}
