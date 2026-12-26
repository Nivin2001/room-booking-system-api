<?php

namespace Tests\Feature;

use App\Enums\RefundOperationStatus;
use App\Models\Booking;
use App\Models\User;
use App\Services\BookingApprovalService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;

class StaffRejectRefundNoticeTest extends TestCase
{
    public function createApplication()
    {
        $app = require dirname(__DIR__, 2).'/bootstrap/app.php';
        $app->afterBootstrapping(LoadConfiguration::class, function ($app): void {
            $app['config']->set([
                'app.key' => 'base64:'.base64_encode(str_repeat('t', 32)),
                'database.default' => 'sqlite',
                'database.connections' => ['sqlite' => [
                    'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '',
                ]],
                'cache.default' => 'array',
                'session.driver' => 'array',
                'mail.default' => 'array',
                'queue.default' => 'sync',
            ]);
        });
        $app->make(Kernel::class)->bootstrap();

        return $app;
    }

    public static function notices(): array
    {
        return [
            ['succeeded', 'auth_notice', 'تم رفض الحجز بعد تأكيد نتيجة الاسترداد.'],
            ['failed', 'payment_notice', 'لم ينجح الاسترداد، ولم يتم رفض الحجز. يرجى مراجعة حالة الدفع قبل المحاولة مجددًا.'],
            ['canceled', 'payment_notice', 'لم ينجح الاسترداد، ولم يتم رفض الحجز. يرجى مراجعة حالة الدفع قبل المحاولة مجددًا.'],
            ['pending', 'payment_notice', 'طلب الرفض ينتظر حسم نتيجة الاسترداد؛ بقي الحجز بانتظار الموافقة حتى تتأكد النتيجة.'],
            ['unknown', 'payment_notice', 'طلب الرفض ينتظر حسم نتيجة الاسترداد؛ بقي الحجز بانتظار الموافقة حتى تتأكد النتيجة.'],
            ['processing', 'payment_notice', 'طلب الرفض ينتظر حسم نتيجة الاسترداد؛ بقي الحجز بانتظار الموافقة حتى تتأكد النتيجة.'],
            ['requires_action', 'payment_notice', 'طلب الرفض ينتظر حسم نتيجة الاسترداد؛ بقي الحجز بانتظار الموافقة حتى تتأكد النتيجة.'],
            ['requested', 'payment_notice', 'لم تتأكد نتيجة الاسترداد بعد. يرجى مراجعة حالة الحجز والدفع.'],
            [null, 'payment_notice', 'لم تتأكد نتيجة الاسترداد بعد. يرجى مراجعة حالة الحجز والدفع.'],
        ];
    }

    #[DataProvider('notices')]
    public function test_staff_reject_shows_only_confirmed_refund_as_success(?string $status, string $notice, string $message): void
    {
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        DB::statement('CREATE TABLE spaces (id INTEGER PRIMARY KEY, staff_id INTEGER)');
        DB::statement('CREATE TABLE bookings (id INTEGER PRIMARY KEY, space_id INTEGER)');
        DB::table('spaces')->insert(['id' => 1, 'staff_id' => 2]);
        DB::table('bookings')->insert(['id' => 1, 'space_id' => 1]);

        $staff = new User;
        $staff->forceFill(['id' => 2, 'role' => 'staff']);
        $result = new Booking;
        $result->setAttribute('refund_operation_status', $status);
        $approval = $this->mock(BookingApprovalService::class);
        $approval->shouldReceive('reject')->once()->andReturn($result);

        $response = $this->withoutMiddleware()->actingAs($staff, 'web')
            ->post('/staff/bookings/1/reject', [
                'idempotency_key' => '123e4567-e89b-42d3-a456-426614174000',
                'reason' => 'Test reason',
            ]);

        $response->assertRedirect(route('staff.bookings.show', 1))->assertSessionHas($notice, $message);
        $response->assertSessionMissing($notice === 'auth_notice' ? 'payment_notice' : 'auth_notice');
    }
}
