<?php

namespace Tests\Feature;

use App\Enums\RefundOperationEvidence;
use App\Enums\RefundOperationSource;
use App\Enums\RefundOperationStatus;
use App\Events\BookingCancelled;
use App\Events\RefundCompleted;
use App\Listeners\SendRefundCompletedEmail;
use App\Models\Booking;
use App\Models\Payment;
use App\Models\RefundOperation;
use App\Models\User;
use App\Notifications\RefundCompletedNotification;
use App\Services\BookingService;
use App\Services\RefundOperationService;
use App\Services\RefundOutcomeService;
use App\Services\RefundReconciliationService;
use App\Services\RefundSubmissionService;
use App\Services\stripe\StripeCheckoutService;
use App\Services\stripe\StripeRefundService;
use App\Services\stripe\StripeWebhookService;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;

class BookingRefundEventLifecycleTest extends TestCase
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
                'cache.stores.redis.driver' => 'redis',
                'session.driver' => 'array',
                'mail.default' => 'array',
                'queue.default' => 'sync',
                'demo.enabled' => false,
            ]);
        });
        $app->make(Kernel::class)->bootstrap();

        return $app;
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        foreach ([
            'CREATE TABLE users (id INTEGER PRIMARY KEY)',
            'CREATE TABLE spaces (id INTEGER PRIMARY KEY)',
            'CREATE TABLE bookings (id INTEGER PRIMARY KEY, user_id INTEGER, space_id INTEGER, status TEXT, start_time TEXT, cancelled_at TEXT, rejected_at TEXT, created_at TEXT, updated_at TEXT)',
            'CREATE TABLE payments (id INTEGER PRIMARY KEY, booking_id INTEGER, provider TEXT, payment_intent_id TEXT, status TEXT, amount NUMERIC, currency TEXT, created_at TEXT, updated_at TEXT)',
            'CREATE TABLE refund_operations (id INTEGER PRIMARY KEY AUTOINCREMENT, payment_id INTEGER, source TEXT, requested_by INTEGER, status TEXT, amount_minor INTEGER, currency TEXT, idempotency_key TEXT UNIQUE, stripe_refund_id TEXT, active_key TEXT, attempt_count INTEGER, last_error TEXT, requested_at TEXT, recovery_eligible_at TEXT, submission_started_at TEXT, last_checked_at TEXT, completed_at TEXT, created_at TEXT, updated_at TEXT)',
            'CREATE TABLE payment_transactions (id INTEGER PRIMARY KEY AUTOINCREMENT, payment_id INTEGER, refund_operation_id INTEGER UNIQUE, type TEXT, amount NUMERIC, currency TEXT, meta TEXT, created_at TEXT, updated_at TEXT)',
            'CREATE TABLE webhook_logs (id INTEGER PRIMARY KEY AUTOINCREMENT, provider TEXT, event_id TEXT UNIQUE, event_type TEXT, payload TEXT, processed_at TEXT, attempts INTEGER, last_error TEXT, created_at TEXT, updated_at TEXT)',
        ] as $sql) {
            DB::statement($sql);
        }
        DB::table('users')->insert(['id' => 1]);
        DB::table('spaces')->insert(['id' => 1]);
        DB::table('bookings')->insert([
            'id' => 1, 'user_id' => 1, 'space_id' => 1, 'status' => 'confirmed', 'start_time' => now()->addDay(),
        ]);
        DB::table('payments')->insert([
            'id' => 1, 'booking_id' => 1, 'provider' => 'stripe', 'payment_intent_id' => 'pi_fixture',
            'status' => 'paid', 'amount' => 35, 'currency' => 'USD',
        ]);
        Event::fake([BookingCancelled::class, RefundCompleted::class]);
        $this->app->instance(StripeRefundService::class, $this->mock(StripeRefundService::class));
    }

    private function operation(): RefundOperation
    {
        return app(RefundOperationService::class)->reserve(
            Payment::findOrFail(1), RefundOperationSource::CustomerCancel, User::findOrFail(1), 'fixture-key',
        );
    }

    private function refund(RefundOperation $operation, string $status = 'succeeded'): object
    {
        return (object) [
            'id' => 're_fixture', 'payment_intent' => 'pi_fixture', 'amount' => 3500,
            'currency' => 'usd', 'status' => $status,
            'metadata' => (object) ['refund_operation_id' => (string) $operation->id],
        ];
    }

    public function test_unpaid_cancellation_dispatches_only_after_commit_and_not_on_failure(): void
    {
        DB::table('bookings')->where('id', 1)->update(['status' => 'pending_payment']);
        DB::table('payments')->where('id', 1)->update(['status' => 'pending']);
        $service = app(BookingService::class);
        $user = User::findOrFail(1);
        DB::beginTransaction();
        $service->cancelBooking($user, 1);
        Event::assertNotDispatched(BookingCancelled::class);
        DB::rollBack();
        Event::assertNotDispatched(BookingCancelled::class);
        $service->cancelBooking($user, 1);
        Event::assertDispatchedTimes(BookingCancelled::class, 1);
        $this->assertSame('cancelled', Booking::findOrFail(1)->status->value);

        try {
            $service->cancelBooking($user, 1);
            $this->fail('A repeated cancellation without a matching refund must fail.');
        } catch (\DomainException) {
            Event::assertDispatchedTimes(BookingCancelled::class, 1);
        }
    }

    public function test_failed_cancellation_does_not_dispatch(): void
    {
        DB::table('bookings')->where('id', 1)->update(['status' => 'pending_staff_approval']);
        $this->expectException(\DomainException::class);
        try {
            app(BookingService::class)->cancelBooking(User::findOrFail(1), 1);
        } finally {
            Event::assertNotDispatched(BookingCancelled::class);
            Event::assertNotDispatched(RefundCompleted::class);
        }
    }

    public function test_direct_success_dispatches_once_after_actual_cancellation(): void
    {
        $operation = $this->operation();
        app(StripeRefundService::class)->shouldReceive('refund')->once()->andReturn($this->refund($operation));
        $service = app(RefundSubmissionService::class);
        $service->submit($operation);
        $service->submit($operation);
        app(RefundOutcomeService::class)->recordStripeRefundObject(
            $operation, $this->refund($operation), RefundOperationEvidence::Webhook,
        );
        Event::assertDispatchedTimes(RefundCompleted::class, 1);
        Event::assertDispatchedTimes(BookingCancelled::class, 1);
        Event::assertDispatched(RefundCompleted::class, fn ($event) => $event->refundOperation->id === $operation->id);
        $this->assertSame('refunded', Payment::findOrFail(1)->status->value);
    }

    public function test_webhook_success_and_duplicate_event_dispatch_once(): void
    {
        $operation = $this->operation();
        $operation->update(['status' => RefundOperationStatus::Unknown]);
        $this->app->instance(StripeCheckoutService::class, $this->mock(StripeCheckoutService::class));
        $event = (object) [
            'id' => 'evt_fixture', 'type' => 'refund.updated', 'livemode' => false,
            'data' => (object) ['object' => $this->refund($operation)],
        ];
        $webhooks = app(StripeWebhookService::class);
        $this->assertSame(200, $webhooks->processEvent($event)->getStatusCode());
        $this->assertSame(200, $webhooks->processEvent($event)->getStatusCode());
        Event::assertDispatchedTimes(RefundCompleted::class, 1);
        Event::assertDispatchedTimes(BookingCancelled::class, 1);
    }

    public function test_reconciliation_success_dispatches_once(): void
    {
        $operation = $this->operation();
        $operation->update(['status' => RefundOperationStatus::Unknown]);
        app(StripeRefundService::class)->shouldReceive('listRefundsForPaymentIntent')->once()->with('pi_fixture')
            ->andReturn([$this->refund($operation)]);
        $store = new Repository(new ArrayStore);
        Cache::shouldReceive('store')->with('redis')->andReturn($store);
        $service = app(RefundReconciliationService::class);
        $service->reconcile($operation);
        $service->reconcile($operation->fresh());
        Event::assertDispatchedTimes(RefundCompleted::class, 1);
        Event::assertDispatchedTimes(BookingCancelled::class, 1);
    }

    public function test_pending_and_failed_do_not_dispatch_completion_or_cancel(): void
    {
        $operation = $this->operation();
        $operation->update(['status' => RefundOperationStatus::Processing]);
        $outcomes = app(RefundOutcomeService::class);
        $outcomes->recordStripeRefundObject($operation, $this->refund($operation, 'pending'), RefundOperationEvidence::ProviderResponse);
        Event::assertNotDispatched(RefundCompleted::class);
        Event::assertNotDispatched(BookingCancelled::class);
        $outcomes->recordStripeRefundObject($operation, $this->refund($operation, 'failed'), RefundOperationEvidence::Webhook);
        Event::assertNotDispatched(RefundCompleted::class);
        Event::assertNotDispatched(BookingCancelled::class);
        $this->assertSame('confirmed', Booking::findOrFail(1)->status->value);
        $this->assertSame('paid', Payment::findOrFail(1)->status->value);
    }

    public function test_database_notification_uses_refund_operation_id(): void
    {
        $operation = $this->operation();
        $operation->forceFill(['id' => 42])->save();
        $booking = Booking::findOrFail(1);
        $payment = Payment::findOrFail(1);
        Notification::fake();
        (new SendRefundCompletedEmail)->handle(new RefundCompleted($payment, $booking, $operation));
        Notification::assertSentTo($booking->user, RefundCompletedNotification::class, function ($notification) use ($operation) {
            $this->assertSame($operation->id, $notification->toDatabase(null)['refund_id']);
            $this->assertNotSame(1, $notification->toDatabase(null)['refund_id']);

            return true;
        });
    }
}
