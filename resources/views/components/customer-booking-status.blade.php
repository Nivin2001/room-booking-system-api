@props(['booking', 'reason' => null])

@php
    $paymentStatus = $booking->payment?->status;
    $refunds = $booking->payment?->refundOperations ?? collect();
    $refundSucceeded = $refunds->contains(fn ($refund) => $refund->status === \App\Enums\RefundOperationStatus::Succeeded);
    $refundPending = $refunds->contains(fn ($refund) => in_array($refund->status, [
        \App\Enums\RefundOperationStatus::Requested,
        \App\Enums\RefundOperationStatus::Processing,
        \App\Enums\RefundOperationStatus::Unknown,
        \App\Enums\RefundOperationStatus::Pending,
        \App\Enums\RefundOperationStatus::RequiresAction,
    ], true));
    $refundFailed = $refunds->contains(fn ($refund) => in_array($refund->status, [
        \App\Enums\RefundOperationStatus::Failed,
        \App\Enums\RefundOperationStatus::Canceled,
    ], true));
    $bookingStatus = $booking->status;
    $isCancelled = $bookingStatus === \App\Enums\BookingStatus::Cancelled;
    $isRejected = $bookingStatus === \App\Enums\BookingStatus::Rejected;
    $isExpired = $bookingStatus === \App\Enums\BookingStatus::Expired;
    $message = null;
    $level = 'info';

    if ($isCancelled || $isRejected || $isExpired) {
        $verb = $isRejected ? 'رُفض' : ($isCancelled ? 'أُلغي' : 'انتهت صلاحية');

        if ($paymentStatus === \App\Enums\PaymentStatus::Refunded && $refundSucceeded) {
            $message = $isRejected
                ? 'تم رفض الحجز واسترداد المبلغ بنجاح.'
                : ($isCancelled ? 'تم إلغاء الحجز واسترداد المبلغ بنجاح.' : 'انتهت صلاحية الحجز وتم استرداد المبلغ بنجاح.');
            $level = 'success';
        } elseif ($paymentStatus === \App\Enums\PaymentStatus::PartiallyRefunded && $refundSucceeded) {
            $message = "تم {$verb} الحجز واسترداد جزء من المبلغ بنجاح.";
            $level = 'success';
        } elseif ($refundPending) {
            $message = "تم {$verb} الحجز، واسترداد المبلغ قيد المعالجة. لن نعتبره مكتملًا حتى تأكيده.";
            $level = 'warning';
        } elseif ($refundFailed) {
            $message = "تم {$verb} الحجز، لكن تعذر إكمال الاسترداد. يرجى التواصل مع الدعم.";
            $level = 'danger';
        } elseif ($paymentStatus === \App\Enums\PaymentStatus::Processing) {
            $message = "تم {$verb} الحجز، ونتيجة الدفع قيد التحقق. لا تحاول الدفع مرة أخرى حتى تتضح النتيجة.";
            $level = 'warning';
        } elseif ($paymentStatus === \App\Enums\PaymentStatus::Paid
            || $paymentStatus === \App\Enums\PaymentStatus::Refunded
            || $paymentStatus === \App\Enums\PaymentStatus::PartiallyRefunded
            || $paymentStatus === \App\Enums\PaymentStatus::Disputed) {
            $message = "تم {$verb} الحجز، لكن لم يتأكد اكتمال استرداد المبلغ بعد. لن نعرضه كمسترد قبل التأكيد.";
            $level = 'warning';
        } elseif ($isCancelled && ($paymentStatus === null || $paymentStatus === \App\Enums\PaymentStatus::Pending || $paymentStatus === \App\Enums\PaymentStatus::Failed)) {
            $message = $paymentStatus === \App\Enums\PaymentStatus::Failed
                ? 'أُلغي الحجز ولم تكتمل عملية الدفع.'
                : 'لم يتم الدفع — أُلغي الحجز قبل الدفع.';
        } elseif ($isRejected) {
            $message = 'تم رفض الحجز.';
        } else {
            $message = 'انتهت صلاحية الحجز، ولا يمكن بدء الدفع لهذا الموعد.';
            $level = 'warning';
        }
    } elseif ($bookingStatus === \App\Enums\BookingStatus::PendingStaffApproval
        && $paymentStatus === \App\Enums\PaymentStatus::Paid) {
        $message = 'تم الدفع بنجاح، وحجزك بانتظار موافقة الموظف.';
        $level = 'success';
    } elseif ($bookingStatus === \App\Enums\BookingStatus::Confirmed
        && $paymentStatus === \App\Enums\PaymentStatus::Paid) {
        $message = 'تم تأكيد الحجز والدفع بنجاح.';
        $level = 'success';
    } elseif ($bookingStatus === \App\Enums\BookingStatus::PendingStaffApproval) {
        $message = 'الحجز بانتظار مراجعة الموظف. لا تبدأ محاولة دفع جديدة من هذه الصفحة.';
        $level = 'warning';
    } elseif ($bookingStatus === \App\Enums\BookingStatus::Confirmed) {
        $message = 'الحجز مؤكد، ولا يمكن بدء دفعة جديدة من هذه الصفحة.';
        $level = 'info';
    } elseif ($bookingStatus === \App\Enums\BookingStatus::PaymentFailed) {
        $message = 'لم تكتمل عملية الدفع، وهذا الحجز غير متاح لمحاولة دفع جديدة.';
        $level = 'warning';
    } elseif ($paymentStatus === \App\Enums\PaymentStatus::Processing) {
        $message = 'نتيجة الدفع قيد التحقق. لا تحاول الدفع مرة أخرى حتى تتضح النتيجة.';
        $level = 'warning';
    } elseif ($paymentStatus === \App\Enums\PaymentStatus::Refunded) {
        $message = $refundSucceeded
            ? 'تم استرداد المبلغ بنجاح.'
            : 'حالة الدفع تشير إلى الاسترداد، لكن تأكيد اكتماله قيد المراجعة.';
        $level = $refundSucceeded ? 'success' : 'warning';
    } elseif ($paymentStatus === \App\Enums\PaymentStatus::PartiallyRefunded) {
        $message = $refundSucceeded
            ? 'تم استرداد جزء من المبلغ بنجاح.'
            : 'حالة الاسترداد الجزئي قيد المراجعة.';
        $level = 'warning';
    } elseif ($paymentStatus === \App\Enums\PaymentStatus::Disputed) {
        $message = 'الدفع قيد مراجعة نزاع؛ لا تبدأ عملية دفع أخرى لهذا الحجز.';
        $level = 'warning';
    } elseif ($paymentStatus === \App\Enums\PaymentStatus::Failed) {
        $message = 'لم تكتمل عملية الدفع، ولا يمكن بدء محاولة جديدة بهذه الحالة.';
        $level = 'warning';
    } elseif ($paymentStatus === \App\Enums\PaymentStatus::Paid) {
        $message = 'تم تسجيل الدفع بنجاح.';
        $level = 'success';
    } else {
        $message = match ($reason) {
            'booking_started' => 'بدأ موعد الحجز، ولم يعد الدفع متاحًا لهذا الموعد.',
            'booking_expired' => 'انتهت صلاحية الحجز، ولا يمكن بدء الدفع لهذا الموعد.',
            'missing_start_time' => 'موعد الحجز غير مكتمل؛ يرجى التواصل مع الدعم.',
            'checkout_unavailable' => 'الدفع غير متاح مؤقتًا في هذه البيئة.',
            'checkout_attempt_unavailable' => 'نتيجة محاولة الدفع السابقة غير محسومة. لا تبدأ محاولة دفع جديدة الآن.',
            'different_provider' => 'توجد وسيلة دفع أخرى مسجلة لهذا الحجز؛ لا تبدأ دفعة جديدة من هذه الصفحة.',
            'payment_ineligible' => 'حالة الدفع الحالية لا تسمح ببدء محاولة جديدة.',
            default => 'لا يمكن بدء الدفع لأن حالة الحجز لا تسمح بالدفع الآن.',
        };
        $level = in_array($reason, ['booking_expired', 'booking_started', 'checkout_attempt_unavailable'], true)
            ? 'warning'
            : 'info';
    }
@endphp

<p {{ $attributes->class(['alert', 'alert-'.$level, 'mb-0']) }} role="status">{{ $message }}</p>
