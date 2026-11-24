<?php

namespace App\Services;

use App\Enums\BookingStatus;
use App\Models\Booking;
use App\Enums\PaymentStatus;
use App\Enums\RefundOperationEvidence;
use App\Enums\RefundOperationSource;
use App\Enums\RefundOperationStatus;
use App\Events\BookingApproved;
use App\Events\BookingRejected;
use App\Models\Payment;
use App\Models\RefundOperation;
use App\Models\User;
use App\Services\RefundOperationService;
use App\Services\RefundOutcomeService;
use App\Services\stripe\StripeRefundService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class BookingApprovalService
{
    public function __construct(
        protected StripeRefundService $stripeRefundService,
        protected RefundOperationService $refundOperationService,
        protected RefundOutcomeService $refundOutcomeService,
        protected RefundSubmissionService $refundSubmissionService,
    ) {}

   public function approve($bookingId): Booking
{
    $lock = Cache::lock("booking:{$bookingId}:state", 10);

    if (! $lock->get()) {
        throw new \Exception(
            'This booking is currently being processed. Please try again.'
        );
    }

    try {
            $booking = DB::transaction(function () use ($bookingId) {

            [$space, $booking] = app(BookingLockService::class)->lockSpaceAndBooking($bookingId);
            $payment = Payment::query()
                ->where('booking_id', $booking->id)
                ->lockForUpdate()
                ->first();

            if ($booking->status !== BookingStatus::PendingStaffApproval) {
                throw new \DomainException(
                    'Booking is not awaiting staff approval.'
                );
            }

            if (! $payment || (int) $payment->booking_id !== (int) $booking->id
                || $payment->status !== PaymentStatus::Paid) {
                throw new \DomainException(
                    'Booking approval requires a related payment in paid status.'
                );
            }

            $overlap = Booking::query()
                ->where('space_id', $space->id)
                ->whereKeyNot($booking->id)
                ->whereIn('status', [
                    BookingStatus::PendingPayment->value,
                    BookingStatus::PendingStaffApproval->value,
                    BookingStatus::Confirmed->value,
                ])
                ->where('start_time', '<', $booking->end_time)
                ->where('end_time', '>', $booking->start_time)
                ->exists();

            if ($overlap) {
                throw new \DomainException('Booking cannot be approved because its time slot is no longer available.');
            }

            BookingStatusService::changeStatus(
                $booking,
                BookingStatus::Confirmed,
                [
                    'approved_by' => Auth::id(),
                    'approved_at' => now(),
                ]
            );

            return $booking->fresh();
        }, 3);

        DB::afterCommit(function () use ($booking) {
            event(new BookingApproved($booking));
        });

        return $booking;

    } finally {
        $lock->release();
    }
}
public function reject($bookingId, ?string $requestKey = null, ?string $reason = null): Booking
{
    $staff = Auth::user();
    if (! $staff instanceof User) {
        throw new \Illuminate\Auth\AuthenticationException('Authentication is required to reject a booking.');
    }

    if (blank($requestKey)) {
        throw new \DomainException('The Idempotency-Key header is required for a staff rejection.');
    }

    $lock = Cache::lock("booking:{$bookingId}:state", 10);

    if (! $lock->get()) {
        throw new \Exception(
            'This booking is currently being processed. Please try again.'
        );
    }

    try {
        [$booking, $payment, $operation, $shouldSubmit] = DB::transaction(function () use ($bookingId, $staff, $requestKey) {
            [, $booking] = app(BookingLockService::class)->lockSpaceAndBooking($bookingId);
            if (! $staff->can('reject', $booking)) {
                throw new \Exception('Not authorized to reject this booking');
            }

            $payment = Payment::query()->where('booking_id', $booking->id)->lockForUpdate()->first();
            if (! $payment) {
                throw new \Exception('No payment found for this booking');
            }

            if (! $payment->payment_intent_id) {
                throw new \Exception('Payment intent is missing, refund cannot be processed');
            }

            $operation = $this->refundOperationService->findExistingRequest(
                $payment,
                RefundOperationSource::StaffReject,
                $staff,
                $requestKey,
            );

            if ($booking->status === BookingStatus::Rejected) {
                if ($operation?->status === RefundOperationStatus::Succeeded) {
                    return [$booking, $payment, $operation, false];
                }

                throw new \DomainException('Booking has already been rejected.');
            }

            if ($booking->status !== BookingStatus::PendingStaffApproval) {
                throw new \DomainException('Booking is not awaiting staff approval.');
            }

            // The webhook only moves a booking to staff approval after marking its payment paid.
            if ($payment->status !== PaymentStatus::Paid) {
                throw new \DomainException('A booking awaiting staff approval must have a paid payment before rejection.');
            }

            if ($operation === null) {
                $operation = $this->refundOperationService->reserve(
                    $payment,
                    RefundOperationSource::StaffReject,
                    $staff,
                    $requestKey,
                );
            }

            $shouldSubmit = $operation->status === RefundOperationStatus::Requested;

            return [$booking, $payment, $operation, $shouldSubmit];
        }, 3);

        if (! $shouldSubmit) {
            return $this->withRefundOperation($booking, $operation);
        }

        $operation = $this->refundSubmissionService->submit($operation);

        $booking = $booking->fresh(['space', 'payment']);
        if ($operation->status === RefundOperationStatus::Succeeded) {
            event(new BookingRejected($booking, blank($reason) ? null : trim($reason)));
        }

        return $this->withRefundOperation($booking, $operation);

    } finally {
        $lock->release();
    }
}

private function withRefundOperation(Booking $booking, RefundOperation $operation): Booking
{
    return $booking->setAttribute('refund_operation_id', $operation->id)
        ->setAttribute('refund_operation_status', $operation->status->value);
}
}
