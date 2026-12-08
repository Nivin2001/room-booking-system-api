<?php

namespace Tests\Unit;

use App\Models\Payment;
use App\Models\RefundOperation;
use App\Services\stripe\StripeModeGuard;
use App\Services\stripe\StripeRefundService;
use DomainException;
use Tests\TestCase;

class StripeModeGuardTest extends TestCase
{
    public function test_demo_mode_requires_a_test_mode_stripe_secret(): void
    {
        config(['demo.enabled' => true, 'services.stripe.secret' => 'sk_live_placeholder']);

        $this->expectException(DomainException::class);
        app(StripeModeGuard::class)->assertOutboundAllowed();
    }

    public function test_demo_mode_accepts_test_keys_and_normal_mode_preserves_existing_key_support(): void
    {
        config(['demo.enabled' => true, 'services.stripe.secret' => 'sk_test_placeholder']);
        $this->assertTrue(app(StripeModeGuard::class)->outboundAllowed());

        config(['demo.enabled' => false, 'services.stripe.secret' => 'sk_live_placeholder']);
        $this->assertTrue(app(StripeModeGuard::class)->outboundAllowed());
    }

    public function test_refund_transport_rejects_live_key_in_demo_before_network_access(): void
    {
        config(['demo.enabled' => true, 'services.stripe.secret' => 'sk_live_placeholder']);

        $this->expectException(DomainException::class);
        (new StripeRefundService)->refund(new Payment, new RefundOperation);
    }

    public function test_demo_webhooks_require_explicit_test_mode(): void
    {
        config(['demo.enabled' => true]);
        $guard = app(StripeModeGuard::class);

        $this->assertTrue($guard->allowsWebhook((object) ['livemode' => false]));
        $this->assertFalse($guard->allowsWebhook((object) ['livemode' => true]));
        $this->assertFalse($guard->allowsWebhook((object) []));
    }
}
