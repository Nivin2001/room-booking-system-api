<?php

namespace Tests\Feature;

use App\Enums\BookingStatus;
use App\Models\Booking;
use App\Models\User;
use App\Services\BookingService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;

class CustomerBookingCancellationNoticeTest extends TestCase
{
    public function createApplication()
    {
        $app = require dirname(__DIR__, 2).'/bootstrap/app.php';
        $app->afterBootstrapping(LoadConfiguration::class, function ($app): void {
            $app['config']->set([
                'app.key' => 'base64:'.base64_encode(str_repeat('t', 32)),
                'database.default' => 'sqlite',
                'database.connections' => ['sqlite' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']],
                'cache.default' => 'array',
                'session.driver' => 'array',
                'mail.default' => 'array',
                'queue.default' => 'sync',
            ]);
        });
        $app->make(Kernel::class)->bootstrap();

        return $app;
    }

    public static function displayCases(): array
    {
        return [
            [BookingStatus::Confirmed, true, true, false, false],
            [BookingStatus::Confirmed, false, false, true, false],
            [BookingStatus::PendingStaffApproval, true, false, false, true],
            [BookingStatus::PendingPayment, true, true, false, false],
            [BookingStatus::PendingPayment, false, false, false, false],
            [BookingStatus::Cancelled, true, false, false, false],
        ];
    }

    #[DataProvider('displayCases')]
    public function test_details_show_cancellation_only_when_available(BookingStatus $status, bool $future, bool $button, bool $pastNotice, bool $approvalNotice): void
    {
        $this->withoutVite();
        $this->travelTo(Carbon::parse('2030-06-01 12:00:00'));
        $booking = new Booking;
        $booking->forceFill([
            'id' => 12, 'status' => $status, 'start_time' => now()->addHours($future ? 1 : -1),
            'end_time' => now()->addHours(2), 'created_at' => now(), 'total_amount' => 35, 'currency' => 'USD',
        ]);
        $booking->setRelation('space', null)->setRelation('payment', null);
        $booking->setAttribute('can_start_checkout', false);

        $view = $this->view('bookings.show', [
            'booking' => $booking, 'checkoutSchemaReady' => true,
            'errors' => new \Illuminate\Support\ViewErrorBag,
            'checkoutUnavailableReason' => null, 'cancellationRequestKey' => '123e4567-e89b-42d3-a456-426614174000',
        ]);
        $button ? $view->assertSee('طلب إلغاء الحجز') : $view->assertDontSee('طلب إلغاء الحجز');
        $pastNotice ? $view->assertSee('لا يمكن إلغاء الحجز بعد بدء الموعد.') : $view->assertDontSee('لا يمكن إلغاء الحجز بعد بدء الموعد.');
        $approvalNotice ? $view->assertSee('إلغاء الحجوزات بانتظار موافقة الموظف غير متاح.') : $view->assertDontSee('إلغاء الحجوزات بانتظار موافقة الموظف غير متاح.');
    }

    #[DataProvider('displayCases')]
    public function test_list_shows_cancellation_only_when_available(BookingStatus $status, bool $future, bool $button, bool $pastNotice, bool $approvalNotice): void
    {
        $this->withoutVite();
        $this->travelTo(Carbon::parse('2030-06-01 12:00:00'));
        $booking = (new Booking)->forceFill([
            'id' => 12, 'status' => $status, 'start_time' => now()->addHours($future ? 1 : -1),
            'end_time' => now()->addHours(2), 'total_amount' => 35, 'currency' => 'USD',
            'can_start_checkout' => false, 'checkout_unavailable_reason' => null,
            'cancellation_request_key' => '123e4567-e89b-42d3-a456-426614174000',
        ]);
        $booking->setRelation('space', null)->setRelation('payment', null);
        $view = $this->view('bookings.index', [
            'bookings' => new \Illuminate\Pagination\LengthAwarePaginator([$booking], 1, 10),
            'checkoutSchemaReady' => true, 'errors' => new \Illuminate\Support\ViewErrorBag,
        ]);
        $action = 'action="'.route('customer.bookings.cancel', 12).'"';
        $button ? $view->assertSeeHtml($action) : $view->assertDontSee($action, false);
        $pastNotice ? $view->assertSee('لا يمكن إلغاء الحجز بعد بدء الموعد.') : $view->assertDontSee('لا يمكن إلغاء الحجز بعد بدء الموعد.');
        $approvalNotice ? $view->assertSee('إلغاء الحجوزات بانتظار موافقة الموظف غير متاح.') : $view->assertDontSee('إلغاء الحجوزات بانتظار موافقة الموظف غير متاح.');
    }

    public function test_started_booking_error_is_explained(): void
    {
        $service = $this->mock(BookingService::class);
        $service->shouldReceive('cancelBooking')->once()->andThrow(new \DomainException('Cannot cancel a past or ongoing booking.'));

        $this->withoutMiddleware()->actingAs($this->customer(), 'web')
            ->post('/my-bookings/12/cancel', ['idempotency_key' => '123e4567-e89b-42d3-a456-426614174000'])
            ->assertRedirect(route('customer.bookings.show', 12))
            ->assertSessionHasErrors(['cancellation' => 'لا يمكن إلغاء الحجز بعد بدء الموعد.']);
    }

    public function test_unexpected_error_is_logged_without_exposing_its_message(): void
    {
        Log::shouldReceive('error')->once()->with('Customer booking cancellation failed.', [
            'booking_id' => 12, 'exception_type' => \RuntimeException::class,
        ]);
        $service = $this->mock(BookingService::class);
        $service->shouldReceive('cancelBooking')->once()->andThrow(new \RuntimeException('internal detail'));

        $this->withoutMiddleware()->actingAs($this->customer(), 'web')
            ->post('/my-bookings/12/cancel', ['idempotency_key' => '123e4567-e89b-42d3-a456-426614174000'])
            ->assertSessionHasErrors(['cancellation' => 'تعذر إلغاء الحجز. تحقق من حالة الحجز أو تواصل مع الدعم.']);
    }

    public static function refundResults(): array
    {
        return [
            ['failed', true], ['canceled', true], ['pending', false],
            ['unknown', false], ['succeeded', false],
        ];
    }

    #[DataProvider('refundResults')]
    public function test_refund_result_notice(string $status, bool $failed): void
    {
        $result = (new Booking)->setAttribute('refund_operation_status', $status);
        $service = $this->mock(BookingService::class);
        $service->shouldReceive('cancelBooking')->once()->andReturn($result);

        $response = $this->withoutMiddleware()->actingAs($this->customer(), 'web')
            ->post('/my-bookings/12/cancel', ['idempotency_key' => '123e4567-e89b-42d3-a456-426614174000']);
        if ($failed) {
            $response->assertSessionHasErrors('cancellation')->assertSessionMissing('payment_notice');
        } else {
            $response->assertSessionHas('payment_notice', $status === 'succeeded'
                ? 'تم تسجيل طلب الإلغاء.'
                : 'طلب الإلغاء محفوظ، لكن نتيجة الاسترداد لم تُحسم بعد. لا تعاود المحاولة بمفتاح جديد.');
        }
    }

    private function customer(): User
    {
        return (new User)->forceFill(['id' => 7, 'role' => 'customer']);
    }
}
