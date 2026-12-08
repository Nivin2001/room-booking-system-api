<?php

namespace Tests\Feature;

use App\Enums\BookingStatus;
use App\Enums\PaymentStatus;
use App\Enums\RefundOperationSource;
use App\Enums\RefundOperationStatus;
use App\Models\Booking;
use App\Models\Payment;
use App\Models\RefundOperation;
use App\Models\Space;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\TestCase as LaravelTestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;

class MyBookingsWebFlowMySqlTest extends LaravelTestCase
{
    private bool $transactionStarted = false;

    public function createApplication()
    {
        $app = require dirname(__DIR__, 2).'/bootstrap/app.php';
        $app->make(Kernel::class)->bootstrap();

        return $app;
    }

    protected function setUp(): void
    {
        parent::setUp();

        if ($this->app->configurationIsCached()) {
            throw new RuntimeException('Config cache prevents verifying the isolated test database.');
        }

        $mysql = config('database.connections.mysql');
        if (! is_array($mysql) || empty($mysql['port'])) {
            throw new RuntimeException('Configured MySQL port is unavailable.');
        }

        config([
            'database.default' => 'mysql',
            'database.connections.mysql.driver' => 'mysql',
            'database.connections.mysql.host' => 'localhost',
            'database.connections.mysql.database' => 'room_booking_refund_test',
            'database.connections.mysql.url' => null,
            'session.driver' => 'array',
            'cache.default' => 'array',
        ]);
        DB::purge('mysql');

        if (DB::connection('mysql')->getDriverName() !== 'mysql'
            || DB::connection('mysql')->selectOne('SELECT DATABASE() AS db')->db !== 'room_booking_refund_test') {
            throw new RuntimeException('The active test connection is not room_booking_refund_test.');
        }

        foreach (['users', 'spaces', 'bookings', 'payments', 'refund_operations'] as $table) {
            if (! Schema::connection('mysql')->hasTable($table)) {
                throw new RuntimeException("Required test table is missing: {$table}.");
            }
        }

        DB::connection('mysql')->beginTransaction();
        $this->transactionStarted = true;
    }

    protected function tearDown(): void
    {
        if ($this->transactionStarted && DB::connection('mysql')->transactionLevel() > 0) {
            DB::connection('mysql')->rollBack();
        }

        DB::disconnect('mysql');
        parent::tearDown();
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $this->get(route('customer.bookings.index'))
            ->assertRedirect(route('login'))
            ->assertSessionHas('url.intended', route('customer.bookings.index'));
    }

    public function test_customer_only_sees_their_own_bookings_and_can_open_details(): void
    {
        [$customer, $booking] = $this->makeBooking();
        [, $otherBooking] = $this->makeBooking();

        $this->actingAs($customer, 'web')
            ->get(route('customer.bookings.index'))
            ->assertOk()
            ->assertSee('حجوزاتي')
            ->assertSee('حجز #'.$booking->id)
            ->assertDontSee('حجز #'.$otherBooking->id)
            ->assertSee(route('customer.bookings.show', $booking->id));

        $this->actingAs($customer, 'web')
            ->get(route('spaces.bookings.confirmation', $otherBooking->id))
            ->assertNotFound();
    }

    public function test_customer_with_no_bookings_sees_empty_state(): void
    {
        $customer = $this->makeUser();

        $this->actingAs($customer, 'web')
            ->get(route('customer.bookings.index'))
            ->assertOk()
            ->assertSee('لا توجد حجوزات حتى الآن')
            ->assertSee('استعراض المساحات');
    }

    public function test_booking_and_payment_statuses_are_shown_separately(): void
    {
        [$customer, $booking] = $this->makeBooking(BookingStatus::PendingPayment);
        $payment = $this->makePayment($booking, PaymentStatus::Failed);
        $payment->update(['provider' => 'demo']);

        $this->actingAs($customer, 'web')
            ->get(route('customer.bookings.index'))
            ->assertOk()
            ->assertSee('حالة الحجز:')
            ->assertSee('بانتظار الدفع')
            ->assertSee('حالة الدفع:')
            ->assertSee('فشل الدفع')
            ->assertSee('بيانات دفع تجريبية · ليست تحصيلًا فعليًا');

        $this->get(route('customer.bookings.show', $booking->id))
            ->assertOk()
            ->assertSee('بيانات دفع تجريبية · ليست تحصيلًا فعليًا');

        $this->get(route('spaces.bookings.confirmation', $booking->id))
            ->assertOk()
            ->assertSee('بيانات دفع تجريبية · ليست تحصيلًا فعليًا');
    }

    public function test_checkout_button_appears_only_for_an_eligible_owned_booking(): void
    {
        [$customer, $eligibleBooking] = $this->makeBooking(BookingStatus::PendingPayment);
        [, $paidBooking] = $this->makeBookingFor($customer, BookingStatus::PendingPayment);
        $this->makePayment($paidBooking, PaymentStatus::Paid);
        [, $confirmedBooking] = $this->makeBookingFor($customer, BookingStatus::Confirmed);
        $this->makePayment($confirmedBooking, PaymentStatus::Pending);
        [, $processingBooking] = $this->makeBookingFor($customer, BookingStatus::PendingPayment);
        $this->makePayment($processingBooking, PaymentStatus::Processing);
        [, $startedBooking] = $this->makeBookingFor($customer, BookingStatus::PendingPayment);
        $startedBooking->update(['start_time' => now()->subMinute()]);
        $this->makePayment($startedBooking, PaymentStatus::Pending);
        [, $expiredBooking] = $this->makeBookingFor($customer, BookingStatus::PendingPayment);
        $expiredBooking->update(['expires_at' => now()->subSecond()]);
        $this->makePayment($expiredBooking, PaymentStatus::Pending);

        $this->actingAs($customer, 'web')
            ->get(route('customer.bookings.index'))
            ->assertOk()
            ->assertSee(route('spaces.bookings.checkout', $eligibleBooking->id))
            ->assertDontSee(route('spaces.bookings.checkout', $paidBooking->id))
            ->assertDontSee(route('spaces.bookings.checkout', $confirmedBooking->id))
            ->assertDontSee(route('spaces.bookings.checkout', $processingBooking->id))
            ->assertDontSee(route('spaces.bookings.checkout', $startedBooking->id))
            ->assertDontSee(route('spaces.bookings.checkout', $expiredBooking->id));
    }

    public function test_paid_booking_waiting_for_staff_approval_shows_paid_message_without_checkout_unavailable_copy(): void
    {
        [$customer, $booking] = $this->makeBooking(BookingStatus::PendingStaffApproval);
        $payment = $this->makePayment($booking, PaymentStatus::Paid);

        $this->actingAs($customer, 'web')
            ->get(route('customer.bookings.index'))
            ->assertOk()
            ->assertSee('تم الدفع بنجاح، وحجزك بانتظار موافقة الموظف')
            ->assertDontSee('لا يمكن بدء الدفع')
            ->assertDontSee(route('spaces.bookings.checkout', $booking->id));

        $this->assertSame(PaymentStatus::Paid, $payment->fresh()->status);
    }

    public function test_cancelled_refunded_booking_shows_success_only_after_refund_operation_succeeds(): void
    {
        [$customer, $booking] = $this->makeBooking(BookingStatus::Cancelled);
        $payment = $this->makePayment($booking, PaymentStatus::Refunded);
        $this->makeRefundOperation($payment, RefundOperationStatus::Succeeded, RefundOperationSource::CustomerCancel);

        $this->actingAs($customer, 'web')
            ->get(route('customer.bookings.index'))
            ->assertOk()
            ->assertSee('تم إلغاء الحجز واسترداد المبلغ بنجاح')
            ->assertDontSee('لا يمكن بدء الدفع');

        $this->get(route('customer.bookings.show', $booking->id))
            ->assertOk()
            ->assertSee('تم إلغاء الحجز واسترداد المبلغ بنجاح');

        $this->get(route('spaces.bookings.confirmation', $booking->id))
            ->assertOk()
            ->assertSee('تم إلغاء الحجز واسترداد المبلغ بنجاح');

        $this->assertSame(PaymentStatus::Refunded, $payment->fresh()->status);
    }

    public function test_rejected_refunded_booking_shows_refund_success(): void
    {
        [$customer, $booking] = $this->makeBooking(BookingStatus::Rejected);
        $payment = $this->makePayment($booking, PaymentStatus::Refunded);
        $this->makeRefundOperation($payment, RefundOperationStatus::Succeeded, RefundOperationSource::StaffReject);

        $this->actingAs($customer, 'web')
            ->get(route('customer.bookings.show', $booking->id))
            ->assertOk()
            ->assertSee('تم رفض الحجز واسترداد المبلغ بنجاح')
            ->assertDontSee('لا يمكن بدء الدفع');
    }

    public function test_refund_in_progress_is_not_described_as_successful(): void
    {
        [$customer, $booking] = $this->makeBooking(BookingStatus::Cancelled);
        $payment = $this->makePayment($booking, PaymentStatus::Refunded);
        $this->makeRefundOperation($payment, RefundOperationStatus::Pending, RefundOperationSource::CustomerCancel);

        $this->actingAs($customer, 'web')
            ->get(route('customer.bookings.show', $booking->id))
            ->assertOk()
            ->assertSee('استرداد المبلغ قيد المعالجة')
            ->assertDontSee('استرداد المبلغ بنجاح');
    }

    public function test_confirmed_paid_booking_has_a_clear_status_message_without_checkout_copy(): void
    {
        [$customer, $booking] = $this->makeBooking(BookingStatus::Confirmed);
        $this->makePayment($booking, PaymentStatus::Paid);

        $this->actingAs($customer, 'web')
            ->get(route('customer.bookings.show', $booking->id))
            ->assertOk()
            ->assertSee('تم تأكيد الحجز والدفع بنجاح')
            ->assertDontSee('لا يمكن بدء الدفع');
    }

    public function test_cancelled_unpaid_booking_is_described_without_changing_payment_status(): void
    {
        [$customer, $booking] = $this->makeBooking(BookingStatus::Cancelled);
        $payment = $this->makePayment($booking, PaymentStatus::Pending);
        $description = 'لم يتم الدفع — أُلغي الحجز قبل الدفع';

        $this->actingAs($customer, 'web')
            ->get(route('customer.bookings.index'))
            ->assertOk()
            ->assertSee($description);

        $this->get(route('customer.bookings.show', $booking->id))
            ->assertOk()
            ->assertSee($description)
            ->assertDontSee('لا يمكن بدء الدفع');

        $this->get(route('spaces.bookings.confirmation', $booking->id))
            ->assertOk()
            ->assertSee($description);

        $this->assertSame(PaymentStatus::Pending, $payment->fresh()->status);
        $this->assertSame(BookingStatus::Cancelled, $booking->fresh()->status);
    }

    public function test_non_customer_role_cannot_open_my_bookings(): void
    {
        $staff = $this->makeUser('staff');

        $this->actingAs($staff, 'web')
            ->get(route('customer.bookings.index'))
            ->assertForbidden();
    }

    public function test_customer_can_cancel_unpaid_booking_but_pending_staff_approval_stays_blocked(): void
    {
        [$customer, $unpaidBooking] = $this->makeBooking(BookingStatus::PendingPayment);
        [, $approvalBooking] = $this->makeBookingFor($customer, BookingStatus::PendingStaffApproval);

        $this->actingAs($customer, 'web')
            ->get(route('customer.bookings.show', $approvalBooking))
            ->assertOk()
            ->assertDontSee(route('customer.bookings.cancel', $approvalBooking));

        $this->post(route('customer.bookings.cancel', $approvalBooking), ['idempotency_key' => (string) Str::uuid()])
            ->assertRedirect(route('customer.bookings.show', $approvalBooking))
            ->assertSessionHasErrors('cancellation');
        $this->assertSame(BookingStatus::PendingStaffApproval, $approvalBooking->fresh()->status);

        $this->post(route('customer.bookings.cancel', $unpaidBooking), ['idempotency_key' => (string) Str::uuid()])
            ->assertRedirect(route('customer.bookings.show', $unpaidBooking));
        $this->assertSame(BookingStatus::Cancelled, $unpaidBooking->fresh()->status);
    }

    public function test_bookings_are_paginated_ten_per_page(): void
    {
        [$customer, $oldestBooking] = $this->makeBooking();
        $bookings = [];
        for ($index = 0; $index < 11; $index++) {
            [, $bookings[]] = $this->makeBookingFor($customer);
        }

        $firstPage = $this->actingAs($customer, 'web')
            ->get(route('customer.bookings.index'))
            ->assertOk()
            ->assertSee('page=2');

        $this->assertSame(10, $firstPage->viewData('bookings')->count());

        $secondPage = $this->get(route('customer.bookings.index', ['page' => 2]))
            ->assertOk();
        $this->assertSame(2, $secondPage->viewData('bookings')->count());
        $this->assertTrue($secondPage->viewData('bookings')->getCollection()->contains('id', $oldestBooking->id));
    }

    private function makeBooking(BookingStatus $status = BookingStatus::PendingPayment): array
    {
        return $this->makeBookingFor($this->makeUser(), $status);
    }

    private function makeBookingFor(User $customer, BookingStatus $status = BookingStatus::PendingPayment): array
    {
        $token = bin2hex(random_bytes(6));
        $space = Space::query()->create([
            'title' => 'My bookings test space '.$token,
            'price_per_hour' => 32,
            'status' => 'available',
            'created_by' => $customer->id,
        ]);
        $booking = Booking::query()->create([
            'user_id' => $customer->id,
            'space_id' => $space->id,
            'start_time' => now()->addDays(4),
            'end_time' => now()->addDays(4)->addHour(),
            'total_amount' => 32,
            'currency' => 'USD',
            'status' => $status,
        ]);

        return [$customer, $booking];
    }

    private function makeUser(string $role = 'customer'): User
    {
        $token = bin2hex(random_bytes(8));

        return User::query()->create([
            'name' => 'My bookings test customer '.$token,
            'email' => 'my-bookings-'.$token.'@example.test',
            'password' => Hash::make('VerySecure123!'),
            'role' => $role,
        ]);
    }

    private function makePayment(Booking $booking, PaymentStatus $status): Payment
    {
        return Payment::query()->create([
            'booking_id' => $booking->id,
            'provider' => 'stripe',
            'status' => $status,
            'amount' => $booking->total_amount,
            'currency' => 'usd',
        ]);
    }

    private function makeRefundOperation(Payment $payment, RefundOperationStatus $status, RefundOperationSource $source): RefundOperation
    {
        return RefundOperation::query()->create([
            'payment_id' => $payment->id,
            'source' => $source,
            'status' => $status,
            'amount_minor' => (int) round((float) $payment->amount * 100),
            'currency' => $payment->currency,
            'idempotency_key' => 'ux-test-refund-'.Str::uuid(),
            'stripe_refund_id' => $status === RefundOperationStatus::Succeeded ? 're_ux_'.Str::uuid() : null,
            'requested_at' => now(),
            'completed_at' => $status === RefundOperationStatus::Succeeded ? now() : null,
        ]);
    }
}
