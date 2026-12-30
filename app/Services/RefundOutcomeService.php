<?php

namespace App\Services;

use App\Enums\BookingStatus;
use App\Enums\PaymentStatus;
use App\Enums\RefundOperationEvidence;
use App\Enums\RefundOperationSource;
use App\Enums\RefundOperationStatus;
use App\Events\BookingRejected;
use App\Events\RefundCompleted;
use App\Events\RefundFailed;
use App\Models\Booking;
use App\Models\Payment;
use App\Models\PaymentTransaction;
use App\Models\RefundOperation;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class RefundOutcomeService
{
    public function __construct(private RefundOperationService $refundOperationService) {}

    /**
     * Record a direct Stripe Refund response or a signature-verified Refund
     * webhook only after it is matched to the local payment operation.
     */
    public function recordStripeRefundObject(
        RefundOperation $operation,
        mixed $refund,
        RefundOperationEvidence $evidence,
        ?User $customer = null,
        ?string $rejectionReason = null,
    ): RefundOperation {
        $operation = RefundOperation::query()->with('payment')->findOrFail($operation->getKey());

        // A late or reordered provider event cannot reopen a terminal operation.
        if ($operation->status->isTerminal()) {
            return $operation;
        }

        $refundId = data_get($refund, 'id');
        $paymentIntent = data_get($refund, 'payment_intent');
        if (is_object($paymentIntent)) {
            $paymentIntent = data_get($paymentIntent, 'id');
        }
        $amount = data_get($refund, 'amount');
        $currency = data_get($refund, 'currency');
        $metadataOperationId = data_get($refund, 'metadata.refund_operation_id');
        $hasKnownRefundId = is_string($refundId)
            && $refundId !== ''
            && $operation->stripe_refund_id === $refundId;
        $metadataMatches = is_scalar($metadataOperationId)
            && (string) $metadataOperationId === (string) $operation->getKey();
        $metadataAbsentForKnownRefund = ($metadataOperationId === null || $metadataOperationId === '')
            && $hasKnownRefundId;
        $identityMatches = is_string($refundId)
            && $refundId !== ''
            && ($operation->stripe_refund_id === null || $operation->stripe_refund_id === $refundId)
            && ($metadataMatches || $metadataAbsentForKnownRefund);
        $paymentMatches = is_string($paymentIntent)
            && $paymentIntent !== ''
            && $paymentIntent === $operation->payment?->payment_intent_id;
        $amountMatches = is_int($amount) && $amount === (int) $operation->amount_minor;
        $currencyMatches = is_string($currency)
            && strtoupper($currency) === strtoupper((string) $operation->currency);

        if (! $identityMatches || ! $paymentMatches || ! $amountMatches || ! $currencyMatches) {
            return $this->record(
                $operation,
                RefundOperationStatus::Unknown,
                null,
                'Stripe refund response did not match the local operation; reconciliation is required.',
                $evidence,
                $customer,
                $rejectionReason,
            );
        }

        $status = RefundOperationStatus::fromStripe(data_get($refund, 'status'));

        return $this->record(
            $operation,
            $status,
            $refundId,
            $status === RefundOperationStatus::Unknown
                ? 'Stripe returned an unsupported refund status; reconciliation is required.'
                : null,
            $evidence,
            $customer,
            $rejectionReason,
        );
    }

    public function record(
        RefundOperation $operation,
        RefundOperationStatus $status,
        ?string $stripeRefundId,
        ?string $lastError,
        RefundOperationEvidence $evidence,
        ?User $customer = null,
        ?string $rejectionReason = null,
    ): RefundOperation {
        return DB::transaction(function () use ($operation, $status, $stripeRefundId, $lastError, $evidence, $customer, $rejectionReason) {
            $operationSnapshot = RefundOperation::query()->with('payment')->findOrFail($operation->getKey());
            $paymentSnapshot = $operationSnapshot->payment;
            if (! $paymentSnapshot) {
                throw new \DomainException('Refund operation has no related payment.');
            }

            // Shared order: Space -> Booking -> Payment -> RefundOperation.
            // The helper performs the canonical Space -> Booking lock sequence;
            // re-check customer ownership after obtaining the locked row.
            [, $booking] = app(BookingLockService::class)->lockSpaceAndBooking($paymentSnapshot->booking_id);
            if ($customer !== null && (int) $booking->user_id !== (int) $customer->getKey()) {
                throw (new \Illuminate\Database\Eloquent\ModelNotFoundException)->setModel(Booking::class, [$booking->id]);
            }
            $payment = Payment::query()->lockForUpdate()->findOrFail($paymentSnapshot->getKey());
            if ((int) $payment->booking_id !== (int) $booking->id) {
                throw new \DomainException('Refund payment is no longer associated with its booking.');
            }
            $previousStatus = RefundOperation::query()
                ->where('payment_id', $payment->id)
                ->whereKey($operation->getKey())
                ->lockForUpdate()
                ->value('status');
            $operation = $this->refundOperationService->transition(
                $operation,
                $status,
                $evidence,
                $stripeRefundId,
                $lastError,
                providerChecked: true,
            );

            if (in_array($status, [RefundOperationStatus::Failed, RefundOperationStatus::Canceled], true)
                && $previousStatus !== $status->value
                && $operation->status === $status) {
                DB::afterCommit(fn () => event(new RefundFailed($booking->fresh(), $operation->fresh())));
            }

            if ($status === RefundOperationStatus::Succeeded) {
                if ($payment->status !== PaymentStatus::Paid && $payment->status !== PaymentStatus::Refunded) {
                    throw new \DomainException('Payment state changed before the confirmed refund could be recorded.');
                }

                $payment->update(['status' => PaymentStatus::Refunded]);
                PaymentTransaction::query()->firstOrCreate(
                    ['refund_operation_id' => $operation->id],
                    [
                        'payment_id' => $payment->id,
                        'type' => 'refund',
                        'amount' => number_format($operation->amount_minor / 100, 2, '.', ''),
                        'currency' => $operation->currency,
                        'meta' => ['stripe_refund_id' => $stripeRefundId, 'status' => $status->value],
                    ],
                );

                // LatePaymentConflict records the money outcome without changing
                // a booking that may belong to a different terminal/active flow.
                if ($operation->source !== RefundOperationSource::LatePaymentConflict) {
                    $targetBookingStatus = match ($operation->source) {
                        RefundOperationSource::StaffReject => BookingStatus::Rejected,
                        RefundOperationSource::LatePaymentExpired => BookingStatus::Expired,
                        default => BookingStatus::Cancelled,
                    };
                    $timestampAttribute = match ($operation->source) {
                        RefundOperationSource::StaffReject => 'rejected_at',
                        RefundOperationSource::LatePaymentExpired => null,
                        default => 'cancelled_at',
                    };

                    if ($booking->status !== $targetBookingStatus) {
                        $allowedSourceStatus = match ($operation->source) {
                            RefundOperationSource::StaffReject => BookingStatus::PendingStaffApproval,
                            RefundOperationSource::LatePaymentExpired => BookingStatus::PendingPayment,
                            default => BookingStatus::Confirmed,
                        };

                        if ($booking->status !== $allowedSourceStatus) {
                            throw new \DomainException('Booking state changed before the confirmed refund could be recorded.');
                        }

                        BookingStatusService::changeStatus($booking, $targetBookingStatus, $timestampAttribute === null ? [] : [
                            $timestampAttribute => now(),
                        ]);
                    }
                }

                if ($previousStatus !== RefundOperationStatus::Succeeded->value) {
                    DB::afterCommit(function () use ($operation, $payment, $booking, $rejectionReason, $evidence) {
                        $payment = $payment->fresh();
                        $booking = $booking->fresh();
                        event(new RefundCompleted($payment, $booking, $operation->fresh()));

                        if ($operation->source === RefundOperationSource::StaffReject
                            && in_array($evidence, [RefundOperationEvidence::Webhook, RefundOperationEvidence::Reconciliation], true)) {
                            event(new BookingRejected(
                                $booking,
                                blank($rejectionReason) ? null : trim($rejectionReason),
                            ));
                        }
                    });
                }
            }

            return $operation->fresh();
        }, 3);
    }
}
