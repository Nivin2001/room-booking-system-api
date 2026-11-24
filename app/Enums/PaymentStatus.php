<?php

namespace App\Enums;

    enum PaymentStatus: string
{
    case Pending = 'pending';
    case Processing = 'processing';
    case Paid = 'paid';
    case Failed = 'failed';
    case Refunded = 'refunded';
    case PartiallyRefunded = 'partially_refunded';
    case Disputed = 'disputed';

    public function hasSuccessfulCharge(): bool
    {
        return in_array($this, [
            self::Paid,
            self::Refunded,
            self::PartiallyRefunded,
            self::Disputed,
        ], true);
    }
}
