<?php
namespace Tests\Feature;

use App\Enums\BookingStatus;
use App\Events\BookingAwaitingStaffApproval;
use App\Models\Booking;
use App\Models\Space;
use App\Models\User;
use App\Services\BookingStatusService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

class BookingStatusServiceNotificationTest extends TestCase
{
    public function test_transition_to_pending_staff_approval_dispatches_event_after_commit(): void
    {
        $booking = $this->createPendingPaymentBooking();

        Event::fake([BookingAwaitingStaffApproval::class]);

        DB::beginTransaction();

        BookingStatusService::changeStatus(
            $booking,
            BookingStatus::PendingStaffApproval
        );

        Event::assertNotDispatched(BookingAwaitingStaffApproval::class);

        DB::commit();

        Event::assertDispatched(
            BookingAwaitingStaffApproval::class,
            fn (BookingAwaitingStaffApproval $event) =>
                $event->booking->id === $booking->id
        );
    }

    public function test_transition_to_another_status_does_not_dispatch_staff_approval_event(): void
    {
        $booking = $this->createPendingPaymentBooking();

        Event::fake([BookingAwaitingStaffApproval::class]);

        BookingStatusService::changeStatus(
            $booking,
            BookingStatus::Cancelled
        );

        Event::assertNotDispatched(BookingAwaitingStaffApproval::class);
    }

    private function createPendingPaymentBooking(): Booking
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $customer = User::factory()->create(['role' => 'customer']);

        $space = Space::query()->create([
            'title' => 'Status Service Test Space',
            'price_per_hour' => 30,
            'capacity' => 8,
            'status' => 'available',
            'created_by' => $admin->id,
        ]);

        return Booking::query()->create([
            'user_id' => $customer->id,
            'space_id' => $space->id,
            'start_time' => now()->addDay(),
            'end_time' => now()->addDay()->addHour(),
            'total_amount' => 30,
            'currency' => 'USD',
            'status' => BookingStatus::PendingPayment,
            'reminder_sent' => false,
        ]);
    }
}
