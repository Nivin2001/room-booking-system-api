<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use App\Models\Booking;
use App\Enums\BookingStatus;
use App\Services\PendingBookingExpiryService;

class ExpirePendingBookings extends Command
{
    protected $signature = 'bookings:expire';

    protected $description = 'Expire unpaid bookings';

    public function handle(PendingBookingExpiryService $expiry): int
    {
        $candidateIds = Booking::query()
            ->where('status', BookingStatus::PendingPayment)
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', now())
            ->orderBy('expires_at')
            ->orderBy('id')
            ->pluck('id');

        $expired = 0;
        $deferred = 0;
        $skipped = 0;

        foreach ($candidateIds as $bookingId) {
            $result = $expiry->expireIfSafe((int) $bookingId);
            match ($result['state']) {
                'expired' => $expired++,
                'deferred' => $deferred++,
                default => $skipped++,
            };
        }

        $this->info(sprintf(
            '%d booking(s) expired; %d deferred for recovery/review; %d skipped.',
            $expired,
            $deferred,
            $skipped,
        ));

        return Command::SUCCESS;
    }

// class ExpirePendingBookings extends Command
// {
//     /**
//      * The name and signature of the console command.
//      *
//      * @var string
//      */
//     protected $signature = 'app:expire-pending-bookings';

//     /**
//      * The console command description.
//      *
//      * @var string
//      */
//     protected $description = 'Command description';

//     /**
//      * Execute the console command.
//      */
//     public function handle()
//     {
//         //
//     }
}
