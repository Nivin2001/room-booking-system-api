<?php

namespace App\Enums;

enum RefundOperationSource: string
{
    case CustomerCancel = 'customer_cancel';
    case StaffReject = 'staff_reject';
    case LatePaymentCancellation = 'late_payment_cancellation';
    case LatePaymentExpired = 'late_payment_expired';
    case LatePaymentConflict = 'late_payment_conflict';
}
