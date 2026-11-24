<?php

namespace App\Services;

use App\Models\Booking;
use App\Models\Space;

/** Shared lock root for operations that mutate booking slot state. */
class BookingLockService
{
    /** @return array{0:Space,1:Booking} */
    public function lockSpaceAndBooking(int|string $bookingId): array
    {
        return $this->tryLockSpaceAndBooking($bookingId)
            ?? throw (new \Illuminate\Database\Eloquent\ModelNotFoundException)->setModel(Booking::class, [$bookingId]);
    }

    /** @return array{0:Space,1:Booking}|null */
    public function tryLockSpaceAndBooking(int|string $bookingId): ?array
    {
        // Locator read only; decisions must use the rows locked below.
        $locator = Booking::query()->find($bookingId);
        if (! $locator) {
            return null;
        }
        $space = Space::query()->lockForUpdate()->findOrFail($locator->space_id);
        $booking = Booking::query()->lockForUpdate()->find($bookingId);
        if (! $booking) {
            return null;
        }

        if ((int) $booking->space_id !== (int) $space->getKey()) {
            throw new \DomainException('Booking space changed while acquiring its slot lock.');
        }

        return [$space, $booking];
    }
}
