<?php

namespace App\Services;

use App\Enums\BookingStatus;
use App\Models\Booking;
use App\Models\Space;
use DateTimeInterface;
use DomainException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use LogicException;
use Illuminate\Support\Carbon;

class AvailabilityService
{
    /**
     * Return one-hour slots in the application's local timezone. Past slots
     * are omitted; occupied future slots remain in the result with available=false.
     *
     * @return array<int, array{time: string, start: string, end: string, available: bool}>
     */
    public function getSlots(int|string $spaceId, string $date): array
    {
        $space = Space::query()->findOrFail($spaceId);
        $timezone = config('app.timezone', 'UTC');
        $localDate = $this->parseDate($date, $timezone);

        if ($localDate === null) {
            return [];
        }

        [$opening, $closing] = $this->operatingBounds($space, $localDate->toDateString(), $timezone);
        app(PendingBookingExpiryService::class)->expireDueForSpace($space->id, $opening, $closing);
        $now = Carbon::now($timezone);
        $slots = [];

        for ($start = $opening->copy(); $start->copy()->addHour()->lessThanOrEqualTo($closing); $start->addHour()) {
            $end = $start->copy()->addHour();

            // A start equal to now is not bookable. No additional lead-time is imposed.
            if (! $start->greaterThan($now)) {
                continue;
            }

            $slots[] = [
                'time' => $start->format('H:i'),
                'start' => $start->format('Y-m-d H:i:s'),
                'end' => $end->format('Y-m-d H:i:s'),
                'available' => $this->isAvailable($space->id, $start, $end),
            ];
        }

        return $slots;
    }

    /**
     * Normalize a requested range into the app timezone and reject invalid,
     * past, or out-of-hours ranges. MySQL DATETIME columns store these local
     * wall-clock values without timezone metadata.
     *
     * @return array{0: Carbon, 1: Carbon}
     */
    public function validateTimeRange(Space $space, mixed $start, mixed $end): array
    {
        $timezone = config('app.timezone', 'UTC');
        $start = $this->parseDateTime($start, $timezone);
        $end = $this->parseDateTime($end, $timezone);

        if (! $end->greaterThan($start)) {
            throw new DomainException('Booking end time must be after its start time.');
        }

        if (! $start->greaterThan(Carbon::now($timezone))) {
            throw new DomainException('Booking start time must be in the future.');
        }

        if ($start->toDateString() !== $end->toDateString()) {
            throw new DomainException('A booking must remain within one local operating day.');
        }

        [$opening, $closing] = $this->operatingBounds($space, $start->toDateString(), $timezone);

        if ($start->lessThan($opening) || $end->greaterThan($closing)) {
            throw new DomainException('Booking time must be within the space operating hours.');
        }

        return [$start, $end];
    }

    public function isAvailable(
        int|string $spaceId,
        mixed $start,
        mixed $end,
        ?int $excludeBookingId = null,
    ): bool {
        $space = Space::query()->findOrFail($spaceId);

        return $this->isAvailableForSpace($space, $start, $end, $excludeBookingId, false);
    }

    /**
     * Availability check for a booking mutation after the caller has locked
     * the Space row. The overlap query is a locking/current read on the same
     * connection and transaction, so a transaction that waited on the Space
     * lock sees the booking committed by the transaction ahead of it.
     */
    public function isAvailableForBooking(
        Space $lockedSpace,
        mixed $start,
        mixed $end,
        ?int $excludeBookingId = null,
    ): bool {
        $connectionName = $lockedSpace->getConnectionName() ?: config('database.default');

        if (DB::connection($connectionName)->transactionLevel() < 1) {
            throw new LogicException('Booking availability current reads require an active transaction.');
        }

        return $this->isAvailableForSpace($lockedSpace, $start, $end, $excludeBookingId, true);
    }

    /**
     * Return whether a locked Space has an overlapping booking using a
     * current read. Callers must already hold the Space row lock and remain
     * in the same transaction; the Space lock serializes empty-range checks.
     */
    public function hasOverlappingBookingsCurrentRead(
        Space $lockedSpace,
        DateTimeInterface $start,
        DateTimeInterface $end,
        ?int $excludeBookingId = null,
    ): bool {
        $connectionName = $lockedSpace->getConnectionName() ?: config('database.default');

        if (DB::connection($connectionName)->transactionLevel() < 1) {
            throw new LogicException('Booking overlap current reads require an active transaction.');
        }

        return $this->overlappingBookingsQuery(
            $lockedSpace,
            $start->format('Y-m-d H:i:s'),
            $end->format('Y-m-d H:i:s'),
            $excludeBookingId,
            $connectionName,
        )->lockForUpdate()->first(['id']) !== null;
    }

    private function isAvailableForSpace(
        Space $space,
        mixed $start,
        mixed $end,
        ?int $excludeBookingId,
        bool $lockOverlappingBookings,
    ): bool {
        try {
            [$start, $end] = $this->validateTimeRange($space, $start, $end);
        } catch (DomainException|\InvalidArgumentException $exception) {
            return false;
        }

        if ($lockOverlappingBookings) {
            return ! $this->hasOverlappingBookingsCurrentRead($space, $start, $end, $excludeBookingId);
        }

        $connectionName = $space->getConnectionName() ?: config('database.default');

        return ! $this->overlappingBookingsQuery(
            $space,
            $start->format('Y-m-d H:i:s'),
            $end->format('Y-m-d H:i:s'),
            $excludeBookingId,
            $connectionName,
        )->exists();
    }

    private function overlappingBookingsQuery(
        Space $space,
        string $start,
        string $end,
        ?int $excludeBookingId,
        string $connectionName,
    ): Builder {
        $query = Booking::on($connectionName)
            ->where('space_id', $space->id)
            ->whereIn('status', [
                BookingStatus::PendingPayment->value,
                BookingStatus::PendingStaffApproval->value,
                BookingStatus::Confirmed->value,
            ])
            ->where('start_time', '<', $end)
            ->where('end_time', '>', $start);

        if ($excludeBookingId !== null) {
            $query->where('id', '<>', $excludeBookingId);
        }

        return $query;
    }

    private function parseDate(string $date, string $timezone): ?Carbon
    {
        try {
            $parsed = Carbon::createFromFormat('!Y-m-d', $date, $timezone);
        } catch (\Throwable) {
            return null;
        }

        return $parsed && $parsed->format('Y-m-d') === $date ? $parsed : null;
    }

    private function parseDateTime(mixed $value, string $timezone): Carbon
    {
        if ($value instanceof DateTimeInterface) {
            return Carbon::instance($value)->setTimezone($timezone);
        }

        if (! is_string($value) || trim($value) === '') {
            throw new DomainException('Booking time is invalid.');
        }

        try {
            return Carbon::parse($value, $timezone)->setTimezone($timezone);
        } catch (\Throwable $exception) {
            throw new DomainException('Booking time is invalid.', previous: $exception);
        }
    }

    /** @return array{0: Carbon, 1: Carbon} */
    private function operatingBounds(Space $space, string $date, string $timezone): array
    {
        $opening = $this->operatingTime($date, $space->opening_hour ?: '08:00', $timezone);
        $closing = $this->operatingTime($date, $space->closing_hour ?: '23:00', $timezone);

        if (! $closing->greaterThan($opening)) {
            throw new DomainException('Space operating hours are invalid.');
        }

        return [$opening, $closing];
    }

    private function operatingTime(string $date, string $time, string $timezone): Carbon
    {
        if (! preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $time)) {
            throw new DomainException('Space operating hours are invalid.');
        }

        return Carbon::createFromFormat('!Y-m-d H:i', $date.' '.$time, $timezone);
    }
}
