<?php
namespace Tests\Feature;

use App\Enums\BookingStatus;
use App\Events\BookingAwaitingStaffApproval;
use App\Listeners\SendBookingAwaitingStaffApprovalNotification;
use App\Models\Booking;
use App\Models\Space;
use App\Models\User;
use App\Notifications\BookingAwaitingStaffApprovalNotification;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class BookingAwaitingStaffApprovalNotificationTest extends TestCase
{
    public function test_responsible_staff_receives_booking_notification(): void
    {
        $staff = User::factory()->create(['role' => 'staff']);
        $booking = $this->createBooking($staff);

        Notification::fake();

        app(SendBookingAwaitingStaffApprovalNotification::class)
            ->handle(new BookingAwaitingStaffApproval($booking));

        Notification::assertSentTo(
            $staff,
            BookingAwaitingStaffApprovalNotification::class
        );
    }

    public function test_other_staff_does_not_receive_booking_notification(): void
    {
        $responsibleStaff = User::factory()->create(['role' => 'staff']);
        $otherStaff = User::factory()->create(['role' => 'staff']);
        $booking = $this->createBooking($responsibleStaff);

        Notification::fake();

        app(SendBookingAwaitingStaffApprovalNotification::class)
            ->handle(new BookingAwaitingStaffApproval($booking));

        Notification::assertSentTo(
            $responsibleStaff,
            BookingAwaitingStaffApprovalNotification::class
        );

        Notification::assertNotSentTo(
            $otherStaff,
            BookingAwaitingStaffApprovalNotification::class
        );
    }

    public function test_no_notification_is_sent_when_space_has_no_responsible_staff(): void
    {
        $booking = $this->createBooking();

        Notification::fake();

        app(SendBookingAwaitingStaffApprovalNotification::class)
            ->handle(new BookingAwaitingStaffApproval($booking));

        Notification::assertNothingSent();
    }

    public function test_no_notification_is_sent_when_booking_has_another_status(): void
    {
        $staff = User::factory()->create(['role' => 'staff']);
        $booking = $this->createBooking($staff, BookingStatus::Confirmed);

        Notification::fake();

        app(SendBookingAwaitingStaffApprovalNotification::class)
            ->handle(new BookingAwaitingStaffApproval($booking));

        Notification::assertNothingSent();
    }

    private function createBooking(
        ?User $staff = null,
        BookingStatus $status = BookingStatus::PendingStaffApproval
    ): Booking {
        $admin = User::factory()->create(['role' => 'admin']);
        $customer = User::factory()->create(['role' => 'customer']);

        $space = Space::query()->create([
            'title' => 'Staff Notification Test Space',
            'price_per_hour' => 30,
            'capacity' => 8,
            'status' => 'available',
            'created_by' => $admin->id,
            'staff_id' => $staff?->id,
        ]);

        return Booking::query()->create([
            'user_id' => $customer->id,
            'space_id' => $space->id,
            'start_time' => now()->addDay(),
            'end_time' => now()->addDay()->addHour(),
            'total_amount' => 30,
            'currency' => 'USD',
            'status' => $status,
            'reminder_sent' => false,
        ]);
    }
}
