<?php

namespace App\Services\stripe;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Classifies the timestamp of Stripe's successful Checkout event against the
 * booking deadline. This is provider event evidence, not a Stripe `paid_at`
 * field or the time at which Laravel received the webhook.
 */
class StripePaymentTimingEvaluator
{
    /** @return array{classification:string,basis:string,reason:?string,stripe_event_created_at_utc:?string,webhook_received_at_utc:string,booking_expires_at_utc:string} */
    public function assess(
        object $event,
        object $session,
        ?CarbonInterface $bookingExpiresAt,
        CarbonInterface $webhookReceivedAt,
    ): array {
        $receivedAt = CarbonImmutable::instance($webhookReceivedAt)->utc();
        $expiresAt = $bookingExpiresAt === null ? null : CarbonImmutable::instance($bookingExpiresAt)->utc();
        $eventCreated = data_get($event, 'created');
        $eventCreatedAt = is_int($eventCreated) && $eventCreated > 0
            ? CarbonImmutable::createFromTimestampUTC($eventCreated)
            : null;

        $assessment = [
            'classification' => 'requires_review',
            'basis' => 'stripe_success_event_created_at',
            'reason' => null,
            'stripe_event_created_at_utc' => $eventCreatedAt?->toIso8601String(),
            'webhook_received_at_utc' => $receivedAt->toIso8601String(),
            'booking_expires_at_utc' => $expiresAt?->toIso8601String(),
        ];

        $paymentIntent = data_get($session, 'payment_intent');
        if (is_object($paymentIntent)) {
            $paymentIntent = data_get($paymentIntent, 'id');
        }

        if (($event->type ?? null) !== 'checkout.session.completed'
            || data_get($session, 'mode') !== 'payment'
            || data_get($session, 'payment_status') !== 'paid'
            || ! is_string($paymentIntent)
            || $paymentIntent === '') {
            $assessment['reason'] = 'insufficient_success_evidence';

            return $assessment;
        }

        if ($eventCreatedAt === null) {
            $assessment['reason'] = 'missing_stripe_event_created';

            return $assessment;
        }

        if ($expiresAt === null) {
            $assessment['reason'] = 'missing_booking_expiration';

            return $assessment;
        }

        $sessionCreated = data_get($session, 'created');
        if ((is_int($sessionCreated) && $eventCreated < $sessionCreated)
            || $eventCreatedAt->greaterThan($receivedAt)) {
            $assessment['reason'] = 'contradictory_provider_or_local_time';

            return $assessment;
        }

        $assessment['classification'] = $eventCreatedAt->lessThanOrEqualTo($expiresAt)
            ? 'provider_success_event_before_or_at_expiry'
            : 'provider_success_event_after_expiry';

        return $assessment;
    }
}
