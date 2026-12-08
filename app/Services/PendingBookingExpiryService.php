<?php

namespace App\Services;

use App\Enums\BookingStatus;
use App\Enums\CheckoutAttemptStatus;
use App\Enums\PaymentStatus;
use App\Models\Booking;
use App\Models\Payment;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class PendingBookingExpiryService
{
    public function __construct(private BookingLockService $bookingLocks) {}

    /**
     * Try to expire one due booking. Lock order: Space -> Booking -> Payment -> CheckoutAttempt.
     *
     * @return array{state:string,reason:?string}
     */
    public function expireIfSafe(int $bookingId): array
    {
        return DB::transaction(function () use ($bookingId): array {
            $locked = $this->bookingLocks->tryLockSpaceAndBooking($bookingId);
            if ($locked === null) {
                return ['state' => 'skipped', 'reason' => null];
            }
            [, $booking] = $locked;
            if (! $booking
                || $booking->status !== BookingStatus::PendingPayment
                || $booking->expires_at === null
                || $booking->expires_at->isFuture()) {
                return ['state' => 'skipped', 'reason' => null];
            }

            $payment = Payment::query()
                ->where('booking_id', $booking->id)
                ->lockForUpdate()
                ->first();

            $attempts = $payment
                ? $payment->checkoutAttempts()
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get()
                : collect();

            $reason = $this->unresolvedReason($payment, $attempts);
            if ($reason !== null) {
                return ['state' => 'deferred', 'reason' => $reason];
            }

            BookingStatusService::changeStatus($booking, BookingStatus::Expired);

            return ['state' => 'expired', 'reason' => null];
        }, 3);
    }

    /**
     * Opportunistically expire only safe, overdue bookings overlapping one
     * requested space/range. Each candidate uses the same locked path as the
     * scheduled command. This method never contacts Stripe.
     *
     * @return array{examined:int,expired:int,deferred:int,skipped:int}
     */
    public function expireDueForSpace(
        int $spaceId,
        DateTimeInterface $rangeStart,
        DateTimeInterface $rangeEnd,
        int $limit = 100,
    ): array {
        if ($limit < 1 || $limit > 100) {
            throw new \InvalidArgumentException('On-demand expiry limit must be between 1 and 100.');
        }

        $heldAttemptStatuses = $this->heldAttemptStatuses();
        $reviewablePaymentStatuses = [
            PaymentStatus::Processing->value,
            PaymentStatus::Paid->value,
            PaymentStatus::Refunded->value,
            PaymentStatus::PartiallyRefunded->value,
            PaymentStatus::Disputed->value,
        ];

        $candidateIds = Booking::query()
            ->where('space_id', $spaceId)
            ->where('status', BookingStatus::PendingPayment)
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', now())
            ->where('start_time', '<', $rangeEnd->format('Y-m-d H:i:s'))
            ->where('end_time', '>', $rangeStart->format('Y-m-d H:i:s'))
            // Avoid repeatedly taking locks for cases already known to need
            // recovery/review. expireIfSafe rechecks under lock for races.
            ->whereDoesntHave('payment', function (Builder $query) use ($heldAttemptStatuses, $reviewablePaymentStatuses): void {
                $query->whereIn('status', $reviewablePaymentStatuses)
                    ->orWhereHas('checkoutAttempts', fn (Builder $attempts) => $attempts->whereIn('status', $heldAttemptStatuses));
            })
            ->orderBy('expires_at')
            ->orderBy('id')
            ->limit($limit)
            ->pluck('id');

        $summary = ['examined' => 0, 'expired' => 0, 'deferred' => 0, 'skipped' => 0];
        foreach ($candidateIds as $bookingId) {
            $summary['examined']++;
            $result = $this->expireIfSafe((int) $bookingId);
            $summary[$result['state']]++;
        }

        return $summary;
    }

    /**
     * Read-only report of due bookings that must remain reserved pending
     * checkout recovery or operator review. This method never calls Stripe.
     *
     * @return Collection<int, array{booking_id:int,expires_at:string,payment_status:?string,attempt_status:?string,reason:string}>
     */
    public function dueBookingsNeedingReview(int $limit = 100): Collection
    {
        $heldAttemptStatuses = $this->heldAttemptStatuses();
        $reviewablePaymentStatuses = [
            PaymentStatus::Processing->value,
            PaymentStatus::Paid->value,
            PaymentStatus::Refunded->value,
            PaymentStatus::PartiallyRefunded->value,
            PaymentStatus::Disputed->value,
        ];

        return Booking::query()
            ->with(['payment.checkoutAttempts' => fn ($query) => $query
                ->whereIn('status', $heldAttemptStatuses)
                ->orderBy('id')])
            ->where('status', BookingStatus::PendingPayment)
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', now())
            ->where(function ($query) use ($heldAttemptStatuses, $reviewablePaymentStatuses): void {
                $query->whereHas('payment', fn ($payment) => $payment->whereIn('status', $reviewablePaymentStatuses))
                    ->orWhereHas('payment.checkoutAttempts', fn ($attempt) => $attempt->whereIn('status', $heldAttemptStatuses));
            })
            ->orderBy('expires_at')
            ->orderBy('id')
            ->limit($limit)
            ->get()
            ->map(function (Booking $booking): ?array {
                $payment = $booking->payment;
                $attempt = $payment?->checkoutAttempts->first();
                $reason = $this->unresolvedReason($payment, $payment?->checkoutAttempts ?? collect());

                if ($reason === null) {
                    return null;
                }

                return [
                    'booking_id' => (int) $booking->id,
                    'expires_at' => $booking->expires_at->toIso8601String(),
                    'payment_status' => $payment?->status?->value,
                    'attempt_status' => $attempt?->status?->value,
                    'reason' => $reason,
                ];
            })
            ->filter()
            ->values();
    }

    /** @param Collection<int, \App\Models\CheckoutAttempt> $attempts */
    private function unresolvedReason(?Payment $payment, Collection $attempts): ?string
    {
        if ($payment?->status === PaymentStatus::Processing) {
            return 'payment_processing';
        }
        if ($payment?->status?->hasSuccessfulCharge()) {
            return 'payment_success_needs_review';
        }

        foreach ($attempts as $attempt) {
            if ($attempt->status->holdsPaymentSlot() || $attempt->status === CheckoutAttemptStatus::Succeeded) {
                return 'checkout_attempt_'.$attempt->status->value;
            }
        }

        return null;
    }

    /** @return list<string> */
    private function heldAttemptStatuses(): array
    {
        return array_map(
            static fn (CheckoutAttemptStatus $status) => $status->value,
            array_filter(
                CheckoutAttemptStatus::cases(),
                static fn (CheckoutAttemptStatus $status) => $status->holdsPaymentSlot()
                    || $status === CheckoutAttemptStatus::Succeeded,
            ),
        );
    }
}
