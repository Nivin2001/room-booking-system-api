<?php

namespace Tests\Feature;

use App\Enums\RefundOperationEvidence;
use App\Enums\RefundOperationSource;
use App\Enums\RefundOperationStatus;
use App\Events\RefundFailed;
use App\Listeners\SendRefundFailedNotification;
use App\Models\Booking;
use App\Models\Payment;
use App\Models\RefundOperation;
use App\Models\User;
use App\Notifications\RefundFailedNotification;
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
use PHPUnit\Framework\Attributes\DataProvider;

class RefundFailedNotificationTest extends TestCase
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
            'CREATE TABLE users (id INTEGER PRIMARY KEY, role TEXT)',
            'CREATE TABLE spaces (id INTEGER PRIMARY KEY, staff_id INTEGER)',
            'CREATE TABLE bookings (id INTEGER PRIMARY KEY, user_id INTEGER, space_id INTEGER, status TEXT, start_time TEXT, created_at TEXT, updated_at TEXT)',
            'CREATE TABLE payments (id INTEGER PRIMARY KEY, booking_id INTEGER, provider TEXT, payment_intent_id TEXT, status TEXT, amount NUMERIC, currency TEXT, created_at TEXT, updated_at TEXT)',
            'CREATE TABLE refund_operations (id INTEGER PRIMARY KEY AUTOINCREMENT, payment_id INTEGER, source TEXT, requested_by INTEGER, status TEXT, amount_minor INTEGER, currency TEXT, idempotency_key TEXT UNIQUE, stripe_refund_id TEXT, active_key TEXT, attempt_count INTEGER, last_error TEXT, requested_at TEXT, recovery_eligible_at TEXT, submission_started_at TEXT, last_checked_at TEXT, completed_at TEXT, created_at TEXT, updated_at TEXT)',
            'CREATE TABLE webhook_logs (id INTEGER PRIMARY KEY AUTOINCREMENT, provider TEXT, event_id TEXT UNIQUE, event_type TEXT, payload TEXT, processed_at TEXT, attempts INTEGER, last_error TEXT, created_at TEXT, updated_at TEXT)',
        ] as $sql) {
            DB::statement($sql);
        }
        DB::table('users')->insert([
            ['id' => 1, 'role' => 'customer'], ['id' => 2, 'role' => 'staff'],
            ['id' => 3, 'role' => 'staff'], ['id' => 4, 'role' => 'admin'],
            ['id' => 5, 'role' => 'customer'],
        ]);
        DB::table('spaces')->insert(['id' => 1, 'staff_id' => 2]);
        DB::table('bookings')->insert(['id' => 1, 'user_id' => 1, 'space_id' => 1, 'status' => 'confirmed', 'start_time' => now()->addDay()]);
        DB::table('payments')->insert([
            'id' => 1, 'booking_id' => 1, 'provider' => 'stripe', 'payment_intent_id' => 'pi_fixture',
            'status' => 'paid', 'amount' => 35, 'currency' => 'USD',
        ]);
        Event::fake([RefundFailed::class]);
        Notification::fake();
        $this->app->instance(StripeRefundService::class, $this->mock(StripeRefundService::class));
    }

    private function operation(): RefundOperation
    {
        return app(RefundOperationService::class)->reserve(
            Payment::findOrFail(1), RefundOperationSource::CustomerCancel, User::findOrFail(1), 'fixture-key',
        );
    }

    private function refund(RefundOperation $operation, string $status = 'failed'): object
    {
        return (object) [
            'id' => 're_fixture', 'payment_intent' => 'pi_fixture', 'amount' => 3500,
            'currency' => 'usd', 'status' => $status,
            'metadata' => (object) ['refund_operation_id' => (string) $operation->id],
        ];
    }

    private function assertFailedOnce(RefundOperation $operation, string $status = 'failed'): void
    {
        Event::assertDispatchedTimes(RefundFailed::class, 1);
        Event::assertDispatched(RefundFailed::class, fn ($event) => $event->refundOperation->id === $operation->id
            && $event->refundOperation->status->value === $status);
        $this->assertSame('paid', Payment::findOrFail(1)->status->value);
        $this->assertSame('confirmed', Booking::findOrFail(1)->status->value);
    }

    public function test_requested_does_not_dispatch_and_listener_is_discovered_once(): void
    {
        $operation = $this->operation();
        $this->assertSame(RefundOperationStatus::Requested, $operation->status);
        Event::assertNotDispatched(RefundFailed::class);
        $this->assertCount(1, Event::getFacadeRoot()->getListeners(RefundFailed::class));
    }

    public function test_direct_failure_and_replay_dispatch_once(): void
    {
        $operation = $this->operation();
        app(StripeRefundService::class)->shouldReceive('refund')->once()->andReturn($this->refund($operation));
        $service = app(RefundSubmissionService::class);
        $service->submit($operation);
        $service->submit($operation);
        $this->assertFailedOnce($operation);
    }

    public function test_webhook_failure_and_duplicate_dispatch_once(): void
    {
        $operation = $this->operation();
        $operation->update(['status' => RefundOperationStatus::Unknown]);
        $this->app->instance(StripeCheckoutService::class, $this->mock(StripeCheckoutService::class));
        $event = (object) [
            'id' => 'evt_fixture', 'type' => 'refund.failed', 'livemode' => false,
            'data' => (object) ['object' => $this->refund($operation)],
        ];
        $service = app(StripeWebhookService::class);
        $this->assertSame(200, $service->processEvent($event)->getStatusCode());
        $this->assertSame(200, $service->processEvent($event)->getStatusCode());
        $this->assertFailedOnce($operation);
    }

    public function test_reconciliation_failure_and_replay_dispatch_once(): void
    {
        $operation = $this->operation();
        $operation->update(['status' => RefundOperationStatus::Unknown]);
        app(StripeRefundService::class)->shouldReceive('listRefundsForPaymentIntent')->once()->with('pi_fixture')
            ->andReturn([$this->refund($operation)]);
        Cache::shouldReceive('store')->with('redis')->andReturn(new Repository(new ArrayStore));
        $service = app(RefundReconciliationService::class);
        $service->reconcile($operation);
        $service->reconcile($operation->fresh());
        $this->assertFailedOnce($operation);
    }

    public function test_canceled_has_a_distinct_message_and_correct_recipients(): void
    {
        $operation = $this->operation();
        $operation->update(['status' => RefundOperationStatus::Processing]);
        app(RefundOutcomeService::class)->recordStripeRefundObject($operation, $this->refund($operation, 'canceled'), RefundOperationEvidence::ProviderResponse);
        $this->assertFailedOnce($operation, 'canceled');
        $event = new RefundFailed(Booking::findOrFail(1), $operation->fresh());
        (new SendRefundFailedNotification)->handle($event);
        foreach ([1, 2, 4] as $id) {
            Notification::assertSentTo(User::findOrFail($id), RefundFailedNotification::class, function ($notification) {
                $this->assertStringContainsString('was canceled', $notification->toDatabase(null)['message']);

                return true;
            });
        }
        Notification::assertNotSentTo(User::findOrFail(3), RefundFailedNotification::class);
        Notification::assertNotSentTo(User::findOrFail(5), RefundFailedNotification::class);
        Notification::assertCount(3);
    }

    #[DataProvider('nonFinalStatuses')]
    public function test_non_final_states_do_not_notify(string $status): void
    {
        $operation = $this->operation();
        $operation->update(['status' => RefundOperationStatus::Processing]);
        app(RefundOutcomeService::class)->record($operation, RefundOperationStatus::from($status), null, null, RefundOperationEvidence::ProviderResponse);
        Event::assertNotDispatched(RefundFailed::class);
        $this->assertSame('paid', Payment::findOrFail(1)->status->value);
    }

    public static function nonFinalStatuses(): array
    {
        return [['processing'], ['unknown'], ['pending'], ['requires_action']];
    }

    public function test_rollback_does_not_dispatch(): void
    {
        $operation = $this->operation();
        $operation->update(['status' => RefundOperationStatus::Processing]);
        DB::beginTransaction();
        app(RefundOutcomeService::class)->recordStripeRefundObject($operation, $this->refund($operation), RefundOperationEvidence::ProviderResponse);
        Event::assertNotDispatched(RefundFailed::class);
        DB::rollBack();
        Event::assertNotDispatched(RefundFailed::class);
        $this->assertSame(RefundOperationStatus::Processing, $operation->fresh()->status);
        $this->assertSame('paid', Payment::findOrFail(1)->status->value);
    }
}
