<?php

namespace App\Services\stripe;

use DomainException;

class StripeModeGuard
{
    public function assertOutboundAllowed(): void
    {
        if (! $this->outboundAllowed()) {
            throw new DomainException('Demo Mode requires Stripe Test Mode credentials.');
        }
    }

    public function outboundAllowed(): bool
    {
        if (! config('demo.enabled')) {
            return true;
        }

        $secret = config('services.stripe.secret');

        return is_string($secret) && preg_match('/^(?:sk|rk)_test_/', $secret) === 1;
    }

    public function allowsWebhook(object $event): bool
    {
        return ! config('demo.enabled') || data_get($event, 'livemode') === false;
    }
}
