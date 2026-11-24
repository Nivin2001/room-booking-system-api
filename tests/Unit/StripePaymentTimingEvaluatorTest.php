<?php

namespace Tests\Unit;

use App\Services\stripe\StripePaymentTimingEvaluator;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

class StripePaymentTimingEvaluatorTest extends TestCase
{
    public function test_provider_success_event_before_expiry_remains_before_expiry_when_webhook_arrives_late(): void
    {
        $base = CarbonImmutable::parse('2026-11-22T10:00:00Z');
        $event = $this->event($base->addMinutes(8)->timestamp);
        $session = $this->session($base->addMinutes(7)->timestamp);

        $result = (new StripePaymentTimingEvaluator)->assess(
            $event,
            $session,
            $base->addMinutes(10),
            $base->addHour(),
        );

        $this->assertSame('provider_success_event_before_or_at_expiry', $result['classification']);
        $this->assertSame('2026-11-22T10:08:00+00:00', $result['stripe_event_created_at_utc']);
        $this->assertSame('2026-11-22T11:00:00+00:00', $result['webhook_received_at_utc']);
    }

    public function test_provider_success_event_after_expiry_is_classified_separately(): void
    {
        $base = CarbonImmutable::parse('2026-11-22T10:00:00Z');
        $result = (new StripePaymentTimingEvaluator)->assess(
            $this->event($base->addMinutes(11)->timestamp),
            $this->session($base->addMinutes(7)->timestamp),
            $base->addMinutes(10),
            $base->addMinutes(12),
        );

        $this->assertSame('provider_success_event_after_expiry', $result['classification']);
        $this->assertNull($result['reason']);
    }

    public function test_missing_or_inconsistent_timing_evidence_requires_review(): void
    {
        $base = CarbonImmutable::parse('2026-11-22T10:00:00Z');
        $evaluator = new StripePaymentTimingEvaluator;
        $session = $this->session($base->addMinute()->timestamp);

        $missing = $evaluator->assess(
            $this->event(null), $session, $base->addMinutes(10), $base->addMinutes(2),
        );
        $this->assertSame('requires_review', $missing['classification']);
        $this->assertSame('missing_stripe_event_created', $missing['reason']);

        $future = $evaluator->assess(
            $this->event($base->addMinutes(3)->timestamp), $session, $base->addMinutes(10), $base->addMinutes(2),
        );
        $this->assertSame('requires_review', $future['classification']);
        $this->assertSame('contradictory_provider_or_local_time', $future['reason']);

        $missingExpiry = $evaluator->assess(
            $this->event($base->addMinute()->timestamp), $session, null, $base->addMinutes(2),
        );
        $this->assertSame('requires_review', $missingExpiry['classification']);
        $this->assertSame('missing_booking_expiration', $missingExpiry['reason']);
    }

    private function event(?int $created): object
    {
        return (object) array_filter([
            'type' => 'checkout.session.completed',
            'created' => $created,
        ], static fn (mixed $value) => $value !== null);
    }

    private function session(int $created): object
    {
        return (object) [
            'created' => $created,
            'mode' => 'payment',
            'payment_status' => 'paid',
            'payment_intent' => 'pi_test_timing',
        ];
    }
}
