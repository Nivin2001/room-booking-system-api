<?php

namespace App\Console\Commands;

use App\Services\PendingBookingExpiryService;
use Illuminate\Console\Command;

class ReportExpiredBookingReviews extends Command
{
    protected $signature = 'bookings:expiry-review {--limit=100 : Maximum due bookings to inspect}';

    protected $description = 'List expired-due bookings held for payment recovery or manual review';

    public function handle(PendingBookingExpiryService $expiry): int
    {
        $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT);
        if ($limit === false || $limit < 1 || $limit > 1000) {
            $this->error('The --limit value must be between 1 and 1000.');

            return self::INVALID;
        }

        $rows = $expiry->dueBookingsNeedingReview($limit);
        if ($rows->isEmpty()) {
            $this->info('No due bookings require checkout recovery or review.');

            return self::SUCCESS;
        }

        $this->table(
            ['Booking ID', 'Booking expiry', 'Payment status', 'Checkout attempt', 'Reason'],
            $rows->map(static fn (array $row) => [
                $row['booking_id'],
                $row['expires_at'],
                $row['payment_status'] ?? 'none',
                $row['attempt_status'] ?? 'none',
                $row['reason'],
            ])->all(),
        );

        $this->comment('Read-only report. No Stripe requests or database updates were made.');

        return self::SUCCESS;
    }
}
