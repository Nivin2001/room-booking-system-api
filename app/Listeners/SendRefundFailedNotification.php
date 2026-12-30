<?php

namespace App\Listeners;

use App\Events\RefundFailed;
use App\Models\User;
use App\Notifications\RefundFailedNotification;
use Illuminate\Contracts\Queue\ShouldQueue;

class SendRefundFailedNotification implements ShouldQueue
{
    public $tries = 3;

    public $backoff = 5;

    public function handle(RefundFailed $event): void
    {
        $booking = $event->booking->fresh(['user', 'space']);
        $operation = $event->refundOperation->fresh();
        if (! $booking || ! $operation || ! in_array($operation->status->value, ['failed', 'canceled'], true)) {
            return;
        }

        if ($booking->user?->role === 'customer') {
            $booking->user->notify(new RefundFailedNotification($booking, $operation, 'customer'));
        }

        foreach (User::query()->where('role', 'admin')->get() as $admin) {
            $admin->notify(new RefundFailedNotification($booking, $operation, 'admin'));
        }

        // BookingPolicy grants reject access to the staff member assigned to the space.
        if ($booking->space?->staff_id !== null) {
            $staff = User::query()->where('role', 'staff')->find($booking->space->staff_id);
            if ($staff && $staff->can('reject', $booking)) {
                $staff->notify(new RefundFailedNotification($booking, $operation, 'staff'));
            }
        }
    }
}
