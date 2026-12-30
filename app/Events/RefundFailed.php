<?php

namespace App\Events;

use App\Models\Booking;
use App\Models\RefundOperation;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class RefundFailed
{
    use Dispatchable, SerializesModels;

    public function __construct(public Booking $booking, public RefundOperation $refundOperation) {}
}
