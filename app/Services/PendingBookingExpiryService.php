<?php

namespace App\Services;

use App\Enums\BookingStatus;
use App\Enums\CheckoutAttemptStatus;
use App\Enums\PaymentStatus;
use App\Models\Booking;
use App\Models\Payment;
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
