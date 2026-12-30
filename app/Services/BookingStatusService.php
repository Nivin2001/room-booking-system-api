<?php
namespace App\Services;
use App\Enums\BookingStatus;
use App\Models\Booking;
use App\Events\BookingCancelled;
use Illuminate\Support\Facades\DB;

class BookingStatusService
{
  public static function changeStatus(
    Booking $booking,
    BookingStatus $newStatus,
    array $attributes = []
): void {

    // $currentStatus = BookingStatus::from($booking->status);
    $currentStatus = $booking->status;

    if (! $currentStatus->canTransitionTo($newStatus)) {
        throw new \DomainException(
            "Invalid booking status transition: {$currentStatus->value} -> {$newStatus->value}"
        );
    }

    $updated = $booking->update(array_merge([
        'status' => $newStatus,
    ], $attributes));

    if ($updated && $newStatus === BookingStatus::Cancelled && $booking->status === BookingStatus::Cancelled) {
        DB::afterCommit(fn () => event(new BookingCancelled($booking)));
    }
}
}
