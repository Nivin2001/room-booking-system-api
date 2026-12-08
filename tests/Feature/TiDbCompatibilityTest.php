<?php

namespace Tests\Feature;

use App\Enums\BookingStatus;
use App\Enums\CheckoutAttemptStatus;
use App\Enums\PaymentStatus;
use App\Enums\RefundOperationSource;
use App\Models\Booking;
use App\Models\CheckoutAttempt;
use App\Models\Payment;
use App\Models\PaymentTransaction;
use App\Models\RefundOperation;
use App\Models\Space;
use App\Models\User;
use App\Services\BookingService;
use App\Services\AvailabilityService;
use App\Services\PendingBookingExpiryService;
use App\Services\RefundOperationService;
use App\Services\stripe\StripeCheckoutService;
use App\Services\stripe\StripeRefundService;
use App\Services\stripe\StripeWebhookService;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\TestCase as LaravelTestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Mockery;
use RuntimeException;

class TiDbCompatibilityTest extends LaravelTestCase
{
    private const TIDB_HOST = 'gateway01.eu-central-1.prod.aws.tidbcloud.com';
    private const DATABASE = 'room_booking_compat_test';
    private const PORT = '4000';

    private string $runTag = '';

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
            throw new RuntimeException('Refusing TiDB compatibility tests with cached Laravel configuration.');
        }

        $host = getenv('TIDB_COMPAT_HOST') ?: '';
        $port = getenv('TIDB_COMPAT_PORT') ?: '';
        $database = getenv('TIDB_COMPAT_DATABASE') ?: '';
        if ($host !== self::TIDB_HOST || $port !== self::PORT || $database !== self::DATABASE) {
            throw new RuntimeException('TiDB compatibility environment allowlist did not match; no test writes were attempted.');
        }

        $mysql = config('database.connections.mysql');
        if (! is_array($mysql) || blank(getenv('DB_USERNAME')) || getenv('DB_PASSWORD') === false) {
            throw new RuntimeException('Required TiDB test connection values are missing.');
        }

        $caPath = getenv('MYSQL_ATTR_SSL_CA') ?: '';
        if ($caPath === '' || ! is_file($caPath)) {
            throw new RuntimeException('A mounted TiDB CA certificate is required; no test writes were attempted.');
        }

        config([
            'database.default' => 'mysql',
            'database.connections.mysql' => array_replace($mysql, [
                'driver' => 'mysql',
                'host' => self::TIDB_HOST,
                'port' => self::PORT,
                'database' => self::DATABASE,
                'username' => getenv('DB_USERNAME'),
                'password' => getenv('DB_PASSWORD'),
                'url' => null,
                'unix_socket' => '',
            ]),
            'database.connections.mysql_verify' => array_replace($mysql, [
                'driver' => 'mysql',
                'host' => self::TIDB_HOST,
                'port' => self::PORT,
                'database' => self::DATABASE,
                'username' => getenv('DB_USERNAME'),
                'password' => getenv('DB_PASSWORD'),
                'url' => null,
                'unix_socket' => '',
            ]),
            'cache.default' => 'array',
            'session.driver' => 'array',
            'queue.default' => 'sync',
            'mail.default' => 'array',
            'services.stripe.secret' => 'sk_test_tidb_compat_mock_only',
        ]);

        DB::purge('mysql');
        DB::purge('mysql_verify');
        $this->assertSafeConnection('mysql');

        foreach ([
            'migrations', 'users', 'spaces', 'bookings', 'payments', 'payment_transactions',
            'refund_operations', 'checkout_attempts', 'webhook_logs',
        ] as $table) {
            if (! Schema::connection('mysql')->hasTable($table)) {
                throw new RuntimeException("Required migrated table is missing: {$table}.");
            }
        }

        $this->assertNoResidualSyntheticFixtures(getenv('TIDB_COMPAT_PREVIOUS_RUN_TAG') ?: '');

        $foreignKeyChecks = (string) DB::connection('mysql')->selectOne('SELECT @@foreign_key_checks AS enabled')->enabled;
        if ($foreignKeyChecks !== '1') {
            throw new RuntimeException('TiDB foreign_key_checks is not enabled; refusing integrity tests.');
        }

        $this->runTag = getenv('TIDB_COMPAT_RUN_TAG') ?: bin2hex(random_bytes(8));
        if (! preg_match('/^[a-f0-9]{16}$/', $this->runTag)) {
            throw new RuntimeException('Synthetic TiDB run marker is invalid; no test writes were attempted.');
        }
        fwrite(STDERR, '[TiDB compatibility fixture marker] '.$this->runTag.PHP_EOL);
        Event::fake();

        // These fakes make accidental provider calls fail inside the test process.
        $checkoutFake = Mockery::mock(StripeCheckoutService::class);
        $checkoutFake->shouldNotReceive('createCheckoutSession');
        $this->app->instance(StripeCheckoutService::class, $checkoutFake);

        $refundFake = Mockery::mock(StripeRefundService::class);
        $refundFake->shouldNotReceive('refund');
        $refundFake->shouldNotReceive('retrieveRefund');
        $refundFake->shouldNotReceive('listRefundsForPaymentIntent');
        $this->app->instance(StripeRefundService::class, $refundFake);
    }

    protected function tearDown(): void
    {
        if ($this->runTag !== '' && app()->bound('db')) {
            $this->deleteSyntheticRows();
        }

        DB::disconnect('mysql_verify');
        DB::disconnect('mysql');
        parent::tearDown();
    }

    public function test_transaction_rollback_is_visible_from_an_independent_connection(): void
    {
        $email = $this->email('rollback');

        try {
            DB::connection('mysql')->transaction(function () use ($email): void {
                User::query()->create([
                    'name' => 'TiDB rollback '.$this->runTag,
                    'email' => $email,
                    'password' => bcrypt(bin2hex(random_bytes(20))),
                    'role' => 'customer',
                    'email_verified_at' => now(),
                ]);

                throw new RuntimeException('intentional rollback fixture');
            });
            $this->fail('The deliberately aborted transaction was committed.');
        } catch (RuntimeException $exception) {
            $this->assertSame('intentional rollback fixture', $exception->getMessage());
        }

        $this->assertSafeConnection('mysql_verify');
        $this->assertFalse(DB::connection('mysql_verify')->table('users')->where('email', $email)->exists());
    }

    public function test_foreign_key_rejects_a_booking_with_a_missing_space(): void
    {
        $customer = $this->user('customer');
        $missingSpaceId = 900000000 + random_int(1, 90000000);

        try {
            DB::connection('mysql')->table('bookings')->insert([
                'user_id' => $customer->id,
                'space_id' => $missingSpaceId,
                'start_time' => now()->addDays(2)->setTime(10, 0)->toDateTimeString(),
                'end_time' => now()->addDays(2)->setTime(11, 0)->toDateTimeString(),
                'total_amount' => '25.00',
                'currency' => 'USD',
                'status' => BookingStatus::PendingPayment->value,
                'expires_at' => now()->addMinutes(10)->toDateTimeString(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $this->fail('TiDB accepted a booking whose space foreign key does not exist.');
        } catch (QueryException) {
            $this->assertFalse(DB::table('bookings')->where('user_id', $customer->id)->where('space_id', $missingSpaceId)->exists());
        }
    }

    public function test_unique_constraints_reject_duplicate_payment_and_event_keys(): void
    {
        $customer = $this->user('customer');
        $space = $this->space();
        $booking = $this->booking($customer, $space);
        $payment = $this->payment($booking, PaymentStatus::Pending);

        try {
            $this->payment($booking, PaymentStatus::Pending);
            $this->fail('TiDB accepted a second payment row for the same booking.');
        } catch (QueryException) {
            $this->assertSame(1, Payment::query()->where('booking_id', $booking->id)->count());
        }

        $eventId = $this->eventId('unique');
        $this->eventIds[] = $eventId;
        PaymentTransaction::query()->create([
            'payment_id' => $payment->id,
            'type' => 'payment',
            'amount' => '25.00',
            'currency' => 'USD',
            'stripe_event_id' => $eventId,
        ]);

        try {
            PaymentTransaction::query()->create([
                'payment_id' => $payment->id,
                'type' => 'payment',
                'amount' => '25.00',
                'currency' => 'USD',
                'stripe_event_id' => $eventId,
            ]);
            $this->fail('TiDB accepted a duplicate Stripe event id.');
        } catch (QueryException) {
            $this->assertSame(1, PaymentTransaction::query()->where('stripe_event_id', $eventId)->count());
        }
    }

    public function test_row_level_lock_is_observed_between_independent_connections(): void
    {
        $txnMode = strtolower((string) DB::connection('mysql')->selectOne('SELECT @@tidb_txn_mode AS mode')->mode);
        $this->assertSame('pessimistic', $txnMode, 'This lock test requires TiDB pessimistic transaction mode.');

        $space = $this->space();
        $holder = $this->startWorker('lock-holder', ['space_id' => $space->id]);
        $contender = null;
        $holderLocked = false;

        try {
            $this->assertWorkerSignal($holder, 'READY');
            $this->signalWorker($holder, 'GO');
            $this->assertWorkerSignal($holder, 'LOCK_HELD');
            $holderLocked = true;

            $contender = $this->startWorker('lock-contender', ['space_id' => $space->id]);
            $this->assertWorkerSignal($contender, 'READY');
            $this->signalWorker($contender, 'GO');
            $this->assertWorkerSignal($contender, 'LOCK_REQUESTED');

            $waitObserved = false;
            $deadline = microtime(true) + 6;
            do {
                $waitObserved = DB::connection('mysql')->selectOne(
                    "SELECT KEY_INFO FROM information_schema.DATA_LOCK_WAITS
                     WHERE JSON_UNQUOTE(JSON_EXTRACT(KEY_INFO, '$.table_name')) = 'spaces'
                       AND JSON_UNQUOTE(JSON_EXTRACT(KEY_INFO, '$.handle_value')) = ?
                     LIMIT 1",
                    [(string) $space->id],
                ) !== null;
                if ($waitObserved) {
                    break;
                }
                usleep(250_000);
            } while (microtime(true) < $deadline);

            $this->signalWorker($holder, 'RELEASE');
            $holderLocked = false;
            $this->assertWorkerSignal($contender, 'LOCK_ACQUIRED');
            $this->assertTrue($waitObserved, 'TiDB did not expose the expected row-lock wait in DATA_LOCK_WAITS.');
        } catch (QueryException $exception) {
            if ($holderLocked) {
                $this->signalWorker($holder, 'RELEASE');
            }
            $this->finishWorker($contender);
            $this->finishWorker($holder);
            $this->fail('Could not observe TiDB row-lock waits; verify DATA_LOCK_WAITS/PROCESS privilege.');
        } finally {
            if ($holderLocked) {
                $this->signalWorker($holder, 'RELEASE');
            }
            $this->finishWorker($contender);
            $this->finishWorker($holder);
        }
    }

    public function test_concurrent_booking_service_calls_allow_only_one_overlapping_booking(): void
    {
        $firstCustomer = $this->user('customer-a');
        $secondCustomer = $this->user('customer-b');
        $space = $this->space();
        $start = now()->addDays(3)->startOfDay()->setTime(10, 0);
        $end = $start->copy()->addHour();
        $payload = [
            'space_id' => $space->id,
            'start_time' => $start->toDateTimeString(),
            'end_time' => $end->toDateTimeString(),
        ];

        $workers = [
            $this->startWorker('book', $payload + ['customer_id' => $firstCustomer->id]),
            $this->startWorker('book', $payload + ['customer_id' => $secondCustomer->id]),
        ];

        try {
            foreach ($workers as $worker) {
                $this->assertWorkerSignal($worker, 'READY');
            }
            foreach ($workers as $worker) {
                $this->signalWorker($worker, 'GO');
            }

            $results = [];
            $workerOutcomes = [];
            foreach ($workers as $worker) {
                $outcome = $this->collectBookingWorkerOutcome($worker);
                $workerOutcomes[] = $outcome;
                $results[] = (string) ($outcome['result'] ?? '');
            }

            $bookingSnapshot = DB::connection('mysql')->table('bookings')
                ->where('space_id', $space->id)
                ->where('start_time', $start->toDateTimeString())
                ->get(['id', 'user_id', 'status'])
                ->map(fn ($row) => ['id' => (int) $row->id, 'user_id' => (int) $row->user_id, 'status' => (string) $row->status])
                ->all();
            $diagnostics = 'Worker outcomes='.json_encode($workerOutcomes, JSON_UNESCAPED_SLASHES)
                .'; committed booking rows='.json_encode($bookingSnapshot, JSON_UNESCAPED_SLASHES);

            $this->assertCount(1, array_filter($results, fn (string $result) => str_starts_with($result, 'CREATED:')), $diagnostics);
            $this->assertCount(1, array_filter($results, fn (string $result) => $result === 'BLOCKED'), $diagnostics);
            $this->assertSame(1, Booking::query()->where('space_id', $space->id)
                ->whereIn('status', [BookingStatus::PendingPayment->value, BookingStatus::PendingStaffApproval->value, BookingStatus::Confirmed->value])
                ->where('start_time', $start->toDateTimeString())
                ->count(), $diagnostics);
        } finally {
            foreach ($workers as $worker) {
                $this->finishWorker($worker);
            }
        }
    }

    public function test_booking_worker_waits_for_space_lock_then_observes_committed_booking(): void
    {
        $firstCustomer = $this->user('customer-a');
        $secondCustomer = $this->user('customer-b');
        $space = $this->space();
        $start = now()->addDays(3)->startOfDay()->setTime(10, 0);
        $payload = [
            'space_id' => $space->id,
            'start_time' => $start->toDateTimeString(),
            'end_time' => $start->copy()->addHour()->toDateTimeString(),
        ];

        $holder = $this->startWorker('booking-lock-holder', $payload + ['customer_id' => $firstCustomer->id]);
        $contender = null;
        $holderNeedsCreate = false;
        $holderNeedsRelease = false;

        try {
            $this->assertWorkerSignal($holder, 'READY');
            $this->signalWorker($holder, 'GO');
            $this->assertWorkerSignal($holder, 'SPACE_LOCK_HELD');
            $holderNeedsCreate = true;

            $contender = $this->startWorker('book', $payload + [
                'customer_id' => $secondCustomer->id,
                'signal_lock_requested' => true,
            ]);
            $this->assertWorkerSignal($contender, 'READY');
            $this->signalWorker($contender, 'GO');
            $this->assertWorkerSignal($contender, 'LOCK_REQUESTED');

            $waitObserved = $this->waitForSpaceLockWait((int) $space->id);
            $this->assertTrue($waitObserved, 'The booking worker did not wait for the held Space row lock.');

            $this->signalWorker($holder, 'CREATE');
            $holderNeedsCreate = false;
            $holderNeedsRelease = true;
            $this->assertWorkerSignal($holder, 'BOOKING_STAGED');
            $this->signalWorker($holder, 'RELEASE');
            $holderNeedsRelease = false;

            $holderOutcome = $this->collectBookingWorkerOutcome($holder);
            $contenderOutcome = $this->collectBookingWorkerOutcome($contender);
            $diagnostics = 'Holder='.json_encode($holderOutcome, JSON_UNESCAPED_SLASHES)
                .'; contender='.json_encode($contenderOutcome, JSON_UNESCAPED_SLASHES);

            $this->assertSame(0, $holderOutcome['exit_code'], $diagnostics);
            $this->assertSame(0, $contenderOutcome['exit_code'], $diagnostics);
            $this->assertStringStartsWith('CREATED:', (string) $holderOutcome['result'], $diagnostics);
            $this->assertSame('BLOCKED', $contenderOutcome['result'], $diagnostics);
            $this->assertSame(1, Booking::query()->where('space_id', $space->id)
                ->where('start_time', $start->toDateTimeString())
                ->whereIn('status', [BookingStatus::PendingPayment->value, BookingStatus::PendingStaffApproval->value, BookingStatus::Confirmed->value])
                ->count(), $diagnostics);
        } finally {
            if ($holderNeedsCreate) {
                $this->signalWorker($holder, 'CREATE');
            }
            if ($holderNeedsRelease) {
                $this->signalWorker($holder, 'RELEASE');
            }
            $this->finishWorker($contender);
            $this->finishWorker($holder);
        }
    }

    public function test_on_demand_expiration_releases_only_safe_overdue_bookings(): void
    {
        $customer = $this->user('expiry-customer');
        $space = $this->space();
        $date = now()->addDays(3)->toDateString();

        $safeBooking = $this->booking($customer, $space);
        $safeBooking->update([
            'start_time' => $date.' 10:00:00',
            'end_time' => $date.' 11:00:00',
            'expires_at' => now()->subMinutes(1),
        ]);

        $processingBooking = $this->booking($customer, $space);
        $processingBooking->update([
            'start_time' => $date.' 11:00:00',
            'end_time' => $date.' 12:00:00',
            'expires_at' => now()->subMinutes(1),
        ]);
        $processingPayment = $this->payment($processingBooking, PaymentStatus::Processing);

        $unknownBooking = $this->booking($customer, $space);
        $unknownBooking->update([
            'start_time' => $date.' 12:00:00',
            'end_time' => $date.' 13:00:00',
            'expires_at' => now()->subMinutes(1),
        ]);
        $unknownPayment = $this->payment($unknownBooking, PaymentStatus::Pending);
        CheckoutAttempt::query()->create([
            'uuid' => (string) str()->uuid(),
            'payment_id' => $unknownPayment->id,
            'request_key_hash' => hash('sha256', 'tidb-expiry-'.$this->runTag),
            'request_key_hashes' => [],
            'request_fingerprint' => hash('sha256', implode('|', [$unknownBooking->id, $unknownPayment->id, '25.00', 'usd'])),
            'stripe_idempotency_key' => 'checkout-expiry-'.$this->runTag,
            'stripe_session_id' => null,
            'stripe_payment_intent_id' => null,
            'active_key' => 'checkout-expiry-payment-'.$unknownPayment->id,
            'status' => CheckoutAttemptStatus::Unknown,
            'amount' => '25.00',
            'currency' => 'usd',
            'last_error_code' => 'provider_result_unknown',
        ]);

        $slots = collect(app(AvailabilityService::class)->getSlots($space->id, $date))->keyBy('time');

        $this->assertSame(BookingStatus::Expired, $safeBooking->fresh()->status);
        $this->assertTrue($slots->has('10:00'));
        $this->assertTrue($slots['10:00']['available'], 'A safely expired booking must release its requested slot.');
        $this->assertSame(BookingStatus::PendingPayment, $processingBooking->fresh()->status);
        $this->assertSame(PaymentStatus::Processing, $processingPayment->fresh()->status);
        $this->assertFalse($slots['11:00']['available'], 'A processing payment must keep its slot reserved.');
        $this->assertSame(BookingStatus::PendingPayment, $unknownBooking->fresh()->status);
        $this->assertSame(CheckoutAttemptStatus::Unknown, $unknownPayment->checkoutAttempts()->firstOrFail()->status);
        $this->assertFalse($slots['12:00']['available'], 'An unknown Checkout attempt must keep its slot reserved.');
    }

    public function test_concurrent_expiration_and_booking_preserve_one_active_reservation(): void
    {
        $expiringCustomer = $this->user('expiry-holder');
        $newCustomer = $this->user('expiry-contender');
        $space = $this->space();
        $start = now()->addDays(3)->startOfDay()->setTime(10, 0);
        $end = $start->copy()->addHour();
        $expiringBooking = $this->booking($expiringCustomer, $space);
        $expiringBooking->update([
            'start_time' => $start,
            'end_time' => $end,
            'expires_at' => now()->subMinutes(1),
        ]);

        $expiryWorker = $this->startWorker('expire-lock-holder', [
            'booking_id' => $expiringBooking->id,
            'space_id' => $space->id,
        ]);
        $bookingWorker = null;
        $expiryNeedsRelease = false;

        try {
            $this->assertWorkerSignal($expiryWorker, 'READY');
            $this->signalWorker($expiryWorker, 'GO');
            $this->assertWorkerSignal($expiryWorker, 'SPACE_LOCK_HELD');
            $this->signalWorker($expiryWorker, 'EXPIRE');
            $this->assertWorkerSignal($expiryWorker, 'EXPIRY_STAGED');
            $expiryNeedsRelease = true;

            $bookingWorker = $this->startWorker('book', [
                'customer_id' => $newCustomer->id,
                'space_id' => $space->id,
                'start_time' => $start->toDateTimeString(),
                'end_time' => $end->toDateTimeString(),
                'signal_lock_requested' => true,
            ]);
            $this->assertWorkerSignal($bookingWorker, 'READY');
            $this->signalWorker($bookingWorker, 'GO');
            $this->assertWorkerSignal($bookingWorker, 'LOCK_REQUESTED');
            $this->assertTrue(
                $this->waitForSpaceLockWait((int) $space->id),
                'The booking request did not wait for the expiration transaction’s Space lock.',
            );

            $this->signalWorker($expiryWorker, 'RELEASE');
            $expiryNeedsRelease = false;
            $expiryOutcome = $this->collectBookingWorkerOutcome($expiryWorker);
            $bookingOutcome = $this->collectBookingWorkerOutcome($bookingWorker);
            $diagnostics = 'Expiry worker='.json_encode($expiryOutcome, JSON_UNESCAPED_SLASHES)
                .'; booking worker='.json_encode($bookingOutcome, JSON_UNESCAPED_SLASHES);

            $this->assertSame(0, $expiryOutcome['exit_code'], $diagnostics);
            $this->assertSame('EXPIRED:'.$expiringBooking->id, $expiryOutcome['result'], $diagnostics);
            $this->assertSame(0, $bookingOutcome['exit_code'], $diagnostics);
            $this->assertStringStartsWith('CREATED:', (string) $bookingOutcome['result'], $diagnostics);
            $this->assertSame(BookingStatus::Expired, $expiringBooking->fresh()->status, $diagnostics);
            $this->assertSame(1, Booking::query()
                ->where('space_id', $space->id)
                ->where('start_time', $start->toDateTimeString())
                ->whereIn('status', [BookingStatus::PendingPayment->value, BookingStatus::PendingStaffApproval->value, BookingStatus::Confirmed->value])
                ->count(), $diagnostics);
            $this->assertSame(1, Booking::query()
                ->where('space_id', $space->id)
                ->where('start_time', $start->toDateTimeString())
                ->where('status', BookingStatus::PendingPayment->value)
                ->where('user_id', $newCustomer->id)
                ->count(), $diagnostics);
        } finally {
            if ($expiryNeedsRelease) {
                $this->signalWorker($expiryWorker, 'RELEASE');
            }
            $this->finishWorker($bookingWorker);
            $this->finishWorker($expiryWorker);
        }
    }

    public function test_concurrent_non_overlapping_booking_service_calls_both_succeed(): void
    {
        $firstCustomer = $this->user('customer-a');
        $secondCustomer = $this->user('customer-b');
        $space = $this->space();
        $start = now()->addDays(3)->startOfDay()->setTime(10, 0);
        $workers = [
            $this->startWorker('book', [
                'customer_id' => $firstCustomer->id,
                'space_id' => $space->id,
                'start_time' => $start->toDateTimeString(),
                'end_time' => $start->copy()->addHour()->toDateTimeString(),
            ]),
            $this->startWorker('book', [
                'customer_id' => $secondCustomer->id,
                'space_id' => $space->id,
                'start_time' => $start->copy()->addHour()->toDateTimeString(),
                'end_time' => $start->copy()->addHours(2)->toDateTimeString(),
            ]),
        ];

        $this->runBookingWorkersExpecting($workers, ['CREATED:', 'CREATED:']);
        $this->assertSame(2, Booking::query()->where('space_id', $space->id)
            ->whereIn('status', [BookingStatus::PendingPayment->value, BookingStatus::PendingStaffApproval->value, BookingStatus::Confirmed->value])
            ->count());
    }

    public function test_concurrent_bookings_for_different_spaces_both_succeed(): void
    {
        $firstCustomer = $this->user('customer-a');
        $secondCustomer = $this->user('customer-b');
        $firstSpace = $this->space();
        $secondSpace = $this->space();
        $start = now()->addDays(3)->startOfDay()->setTime(10, 0);
        $workers = [
            $this->startWorker('book', [
                'customer_id' => $firstCustomer->id,
                'space_id' => $firstSpace->id,
                'start_time' => $start->toDateTimeString(),
                'end_time' => $start->copy()->addHour()->toDateTimeString(),
            ]),
            $this->startWorker('book', [
                'customer_id' => $secondCustomer->id,
                'space_id' => $secondSpace->id,
                'start_time' => $start->toDateTimeString(),
                'end_time' => $start->copy()->addHour()->toDateTimeString(),
            ]),
        ];

        $this->runBookingWorkersExpecting($workers, ['CREATED:', 'CREATED:']);
        $this->assertSame(1, Booking::query()->where('space_id', $firstSpace->id)->count());
        $this->assertSame(1, Booking::query()->where('space_id', $secondSpace->id)->count());
    }

    public function test_duplicate_checkout_webhook_records_one_payment_transaction(): void
    {
        $customer = $this->user('customer');
        $space = $this->space();
        $booking = $this->booking($customer, $space);
        $payment = $this->payment($booking, PaymentStatus::Pending);
        $eventId = $this->eventId('payment');
        $sessionId = 'cs_compat_'.$this->runTag;
        $paymentIntentId = 'pi_compat_'.$this->runTag;
        $payment->update(['provider_reference' => $sessionId]);
        $this->eventIds[] = $eventId;

        $created = now()->timestamp;
        $event = (object) [
            'id' => $eventId,
            'type' => 'checkout.session.completed',
            'created' => $created,
            'data' => (object) ['object' => (object) [
                'id' => $sessionId,
                'created' => $created - 10,
                'mode' => 'payment',
                'status' => 'complete',
                'payment_status' => 'paid',
                'payment_intent' => $paymentIntentId,
                'amount_total' => 2500,
                'currency' => 'usd',
                'metadata' => (object) [
                    'booking_id' => (string) $booking->id,
                    'payment_id' => (string) $payment->id,
                ],
            ]],
        ];

        $webhook = app(StripeWebhookService::class);
        $first = $webhook->processEvent($event, [], CarbonImmutable::now('UTC'));
        $second = $webhook->processEvent($event, [], CarbonImmutable::now('UTC'));

        $this->assertSame(200, $first->getStatusCode());
        $this->assertSame(200, $second->getStatusCode());
        $this->assertSame(PaymentStatus::Paid, $payment->fresh()->status);
        $this->assertSame(BookingStatus::PendingStaffApproval, $booking->fresh()->status);
        $this->assertSame(1, PaymentTransaction::query()->where('stripe_event_id', $eventId)->count());
        $this->assertNotNull(DB::table('webhook_logs')->where('event_id', $eventId)->value('processed_at'));
    }

    public function test_refund_operation_reservation_is_idempotent_and_never_calls_stripe(): void
    {
        $customer = $this->user('customer');
        $space = $this->space();
        $booking = $this->booking($customer, $space, BookingStatus::PendingStaffApproval);
        $payment = $this->payment($booking, PaymentStatus::Paid, 'pi_refund_'.$this->runTag);
        $service = app(RefundOperationService::class);
        $requestKey = 'tidb-compat-refund-'.$this->runTag;

        $first = $service->reserve($payment, RefundOperationSource::CustomerCancel, $customer, $requestKey);
        $same = $service->reserve($payment->fresh(), RefundOperationSource::CustomerCancel, $customer, $requestKey);

        $this->assertSame($first->id, $same->id);
        $this->assertSame(1, RefundOperation::query()->where('payment_id', $payment->id)->count());
        $this->assertNotNull($first->recovery_eligible_at);
        $this->assertSame('refund-op-'.hash('sha256', $requestKey), $first->idempotency_key);

        try {
            $service->reserve($payment->fresh(), RefundOperationSource::CustomerCancel, $customer, $requestKey.'-different');
            $this->fail('A second active refund operation was reserved for the same payment.');
        } catch (\DomainException) {
            $this->assertSame(1, RefundOperation::query()->where('payment_id', $payment->id)->count());
        }
    }

    private function assertSafeConnection(string $name): void
    {
        $connection = DB::connection($name);
        $config = $connection->getConfig();
        $this->assertSame('mysql', $connection->getDriverName());
        $this->assertSame(self::TIDB_HOST, $config['host'] ?? null);
        $this->assertSame(self::PORT, (string) ($config['port'] ?? ''));
        $this->assertSame(self::DATABASE, $config['database'] ?? null);
        $this->assertNull($config['url'] ?? null);
        $caOption = PHP_VERSION_ID >= 80500 ? \Pdo\Mysql::ATTR_SSL_CA : \PDO::MYSQL_ATTR_SSL_CA;
        $verifyOption = PHP_VERSION_ID >= 80500 ? \Pdo\Mysql::ATTR_SSL_VERIFY_SERVER_CERT : \PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT;
        $this->assertSame(getenv('MYSQL_ATTR_SSL_CA'), $config['options'][$caOption] ?? null);
        $this->assertTrue($config['options'][$verifyOption] ?? false);

        $row = $connection->selectOne('SELECT DATABASE() AS db, VERSION() AS version');
        $this->assertSame(self::DATABASE, $row->db);
        $this->assertStringContainsString('TiDB', (string) $row->version);
    }

    private function user(string $role): User
    {
        $user = User::query()->create([
            'name' => 'TiDB compatibility '.$this->runTag.' '.$role,
            // A single test may create multiple fixtures with the same role (for example,
            // each space() creates its own staff user). Keep those addresses distinct
            // while retaining the run marker prefix used by the guarded cleanup.
            'email' => $this->email($role.'-'.bin2hex(random_bytes(8))),
            'password' => bcrypt(bin2hex(random_bytes(20))),
            'role' => $role === 'staff' ? 'staff' : 'customer',
            'email_verified_at' => now(),
        ]);
        $this->userIds[] = (int) $user->id;

        return $user;
    }

    private array $userIds = [];
    private array $spaceIds = [];
    private array $eventIds = [];

    private function space(): Space
    {
        $staff = $this->user('staff');
        $space = Space::query()->create([
            'title' => 'tidb-compat-'.$this->runTag.'-'.bin2hex(random_bytes(4)),
            'description' => 'Synthetic TiDB compatibility fixture',
            'location' => 'Test fixture',
            'price_per_hour' => '25.00',
            'capacity' => 2,
            'status' => 'available',
            'opening_hour' => '00:00',
            'closing_hour' => '23:59',
            'created_by' => $staff->id,
            'staff_id' => $staff->id,
        ]);
        $this->spaceIds[] = (int) $space->id;

        return $space;
    }

    private function booking(User $customer, Space $space, BookingStatus $status = BookingStatus::PendingPayment): Booking
    {
        $start = now()->addDays(3)->startOfDay()->setTime(10, 0);

        return Booking::query()->create([
            'user_id' => $customer->id,
            'space_id' => $space->id,
            'start_time' => $start,
            'end_time' => $start->copy()->addHour(),
            'total_amount' => '25.00',
            'currency' => 'USD',
            'status' => $status,
            'expires_at' => now()->addMinutes(10),
        ]);
    }

    private function payment(Booking $booking, PaymentStatus $status, ?string $paymentIntentId = null): Payment
    {
        return Payment::query()->create([
            'booking_id' => $booking->id,
            'provider' => 'stripe',
            'provider_reference' => null,
            'payment_intent_id' => $paymentIntentId,
            'status' => $status,
            'amount' => '25.00',
            'currency' => 'usd',
            'paid_at' => $status === PaymentStatus::Paid ? now() : null,
        ]);
    }

    private function email(string $suffix): string
    {
        return 'tidbcompat-'.$this->runTag.'-'.$suffix.'@example.test';
    }

    private function eventId(string $suffix): string
    {
        return 'tidbcompat-'.$this->runTag.'-'.$suffix;
    }

    private function startWorker(string $action, array $payload): array
    {
        if (! function_exists('proc_open')) {
            $this->fail('proc_open is unavailable; independent TiDB worker test cannot run.');
        }

        $worker = base_path('tests/Support/TiDbCompatibilityWorker.php');
        $encoded = base64_encode(json_encode($payload, JSON_THROW_ON_ERROR));
        $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $process = proc_open([PHP_BINARY, $worker, $action, $encoded], $descriptors, $pipes, base_path());
        if (! is_resource($process)) {
            throw new RuntimeException('Unable to start an independent TiDB test worker.');
        }

        return ['process' => $process, 'stdin' => $pipes[0], 'stdout' => $pipes[1], 'stderr' => $pipes[2]];
    }

    private function assertWorkerSignal(array $worker, string $expected): void
    {
        stream_set_timeout($worker['stderr'], 15);
        $signal = trim((string) fgets($worker['stderr']));
        $this->assertSame($expected, $signal, 'Unexpected TiDB worker signal.');
    }

    private function collectBookingWorkerOutcome(array $worker): array
    {
        if (isset($worker['stdin']) && is_resource($worker['stdin'])) {
            fclose($worker['stdin']);
        }

        stream_set_timeout($worker['stderr'], 30);
        $resultSignal = trim((string) fgets($worker['stderr']));
        $resultTimedOut = (bool) (stream_get_meta_data($worker['stderr'])['timed_out'] ?? false);
        $result = str_starts_with($resultSignal, 'RESULT:')
            ? substr($resultSignal, strlen('RESULT:'))
            : null;

        stream_set_timeout($worker['stdout'], 30);
        $stdout = trim((string) fgets($worker['stdout']));
        $stdoutTimedOut = (bool) (stream_get_meta_data($worker['stdout'])['timed_out'] ?? false);
        if (($resultTimedOut || $stdoutTimedOut) && is_resource($worker['process'])) {
            proc_terminate($worker['process']);
        }

        $stderr = $resultSignal;
        if (! $resultTimedOut && isset($worker['stderr']) && is_resource($worker['stderr'])) {
            $remainingStderr = trim((string) stream_get_contents($worker['stderr']));
            if ($remainingStderr !== '') {
                $stderr .= ($stderr !== '' ? "\n" : '').$remainingStderr;
            }
        }

        foreach (['stdout', 'stderr'] as $pipe) {
            if (isset($worker[$pipe]) && is_resource($worker[$pipe])) {
                fclose($worker[$pipe]);
            }
        }
        $exitCode = is_resource($worker['process']) ? proc_close($worker['process']) : -1;

        return [
            'result' => $result,
            'stdout' => $stdout,
            'stderr' => ($resultTimedOut || $stdoutTimedOut) ? 'worker_result_timeout'.($stderr !== '' ? ': '.$stderr : '') : $stderr,
            'exit_code' => $exitCode,
        ];
    }

    private function signalWorker(array $worker, string $signal): void
    {
        fwrite($worker['stdin'], $signal."\n");
        fflush($worker['stdin']);
    }

    private function waitForSpaceLockWait(int $spaceId): bool
    {
        $deadline = microtime(true) + 10;
        do {
            $wait = DB::connection('mysql')->selectOne(
                "SELECT KEY_INFO FROM information_schema.DATA_LOCK_WAITS
                 WHERE JSON_UNQUOTE(JSON_EXTRACT(KEY_INFO, '$.table_name')) = 'spaces'
                   AND JSON_UNQUOTE(JSON_EXTRACT(KEY_INFO, '$.handle_value')) = ?
                 LIMIT 1",
                [(string) $spaceId],
            );
            if ($wait !== null) {
                return true;
            }
            usleep(100_000);
        } while (microtime(true) < $deadline);

        return false;
    }

    /** @param array<int, array{process:resource,stdin:resource,stdout:resource,stderr:resource}> $workers
     *  @param array<int, string> $expectedResults
     */
    private function runBookingWorkersExpecting(array $workers, array $expectedResults): void
    {
        try {
            foreach ($workers as $worker) {
                $this->assertWorkerSignal($worker, 'READY');
            }
            foreach ($workers as $worker) {
                $this->signalWorker($worker, 'GO');
            }

            $outcomes = [];
            foreach ($workers as $worker) {
                $outcomes[] = $this->collectBookingWorkerOutcome($worker);
            }
            $diagnostics = 'Worker outcomes='.json_encode($outcomes, JSON_UNESCAPED_SLASHES);

            $this->assertCount(count($workers), $outcomes, $diagnostics);
            foreach ($outcomes as $index => $outcome) {
                $this->assertSame(0, $outcome['exit_code'], $diagnostics);
                $expected = $expectedResults[$index] ?? '';
                if (str_ends_with($expected, ':')) {
                    $this->assertStringStartsWith($expected, (string) $outcome['result'], $diagnostics);
                } else {
                    $this->assertSame($expected, $outcome['result'], $diagnostics);
                }
            }
        } finally {
            foreach ($workers as $worker) {
                $this->finishWorker($worker);
            }
        }
    }

    private function finishWorker(?array $worker): void
    {
        if (! $worker) {
            return;
        }
        if (is_resource($worker['process'])) {
            $status = proc_get_status($worker['process']);
            if ($status['running']) {
                proc_terminate($worker['process']);
            }
        }
        foreach (['stdin', 'stdout', 'stderr'] as $pipe) {
            if (isset($worker[$pipe]) && is_resource($worker[$pipe])) {
                fclose($worker[$pipe]);
            }
        }
        if (is_resource($worker['process'])) {
            proc_close($worker['process']);
        }
    }

    private function deleteSyntheticRows(): void
    {
        $this->assertSafeConnection('mysql');
        $db = DB::connection('mysql');
        $db->transaction(function () use ($db): void {
            $emailLike = 'tidbcompat-'.$this->runTag.'-%@example.test';
            $spaceLike = 'tidb-compat-'.$this->runTag.'-%';
            $eventLike = 'tidbcompat-'.$this->runTag.'-%';
            $userIds = $db->table('users')->where('email', 'like', $emailLike)->pluck('id')->map(fn ($id) => (int) $id)->all();
            $userSet = array_fill_keys($userIds, true);
            $spaceRows = $db->table('spaces')->where('title', 'like', $spaceLike)->lockForUpdate()->get(['id', 'created_by', 'staff_id']);
            foreach ($spaceRows as $row) {
                if (! isset($userSet[(int) $row->created_by])
                    || ($row->staff_id !== null && ! isset($userSet[(int) $row->staff_id]))) {
                    throw new RuntimeException('Synthetic cleanup refused a space with a non-synthetic owner.');
                }
            }
            $spaceIds = $spaceRows->pluck('id')->map(fn ($id) => (int) $id)->all();
            $spaceSet = array_fill_keys($spaceIds, true);

            $bookingQuery = $db->table('bookings')->where(function ($query) use ($userIds, $spaceIds): void {
                if ($userIds !== []) {
                    $query->whereIn('user_id', $userIds);
                }
                if ($spaceIds !== []) {
                    $userIds !== [] ? $query->orWhereIn('space_id', $spaceIds) : $query->whereIn('space_id', $spaceIds);
                }
                if ($userIds === [] && $spaceIds === []) {
                    $query->whereRaw('1 = 0');
                }
            });
            $bookingRows = $bookingQuery->lockForUpdate()->get(['id', 'user_id', 'space_id', 'approved_by']);
            foreach ($bookingRows as $row) {
                if (! isset($userSet[(int) $row->user_id])
                    || ! isset($spaceSet[(int) $row->space_id])
                    || ($row->approved_by !== null && ! isset($userSet[(int) $row->approved_by]))) {
                    throw new RuntimeException('Synthetic cleanup refused a booking not linked exclusively to marker-owned users and spaces.');
                }
            }
            $bookingIds = $bookingRows->pluck('id')->map(fn ($id) => (int) $id)->all();
            $paymentIds = $bookingIds === [] ? [] : $db->table('payments')->whereIn('booking_id', $bookingIds)->lockForUpdate()->pluck('id')->map(fn ($id) => (int) $id)->all();
            $refundRows = $paymentIds === [] ? collect() : $db->table('refund_operations')->whereIn('payment_id', $paymentIds)->lockForUpdate()->get(['id', 'payment_id', 'requested_by']);
            $refundIds = $refundRows->pluck('id')->map(fn ($id) => (int) $id)->all();
            foreach ($refundRows as $row) {
                if (! in_array((int) $row->payment_id, $paymentIds, true)
                    || ($row->requested_by !== null && ! isset($userSet[(int) $row->requested_by]))) {
                    throw new RuntimeException('Synthetic cleanup refused a refund operation with an unowned relationship.');
                }
            }

            $transactionQuery = $db->table('payment_transactions')->where(function ($query) use ($paymentIds, $eventLike): void {
                if ($paymentIds !== []) {
                    $query->whereIn('payment_id', $paymentIds);
                }
                $paymentIds !== [] ? $query->orWhere('stripe_event_id', 'like', $eventLike) : $query->where('stripe_event_id', 'like', $eventLike);
            });
            $transactionRows = $transactionQuery->lockForUpdate()->get(['id', 'payment_id', 'refund_operation_id']);
            foreach ($transactionRows as $row) {
                if (! in_array((int) $row->payment_id, $paymentIds, true)
                    || ($row->refund_operation_id !== null && ! in_array((int) $row->refund_operation_id, $refundIds, true))) {
                    throw new RuntimeException('Synthetic cleanup refused a payment transaction with an unowned relationship.');
                }
            }

            $attemptIds = $paymentIds === [] ? [] : $db->table('checkout_attempts')->whereIn('payment_id', $paymentIds)->lockForUpdate()->pluck('id')->map(fn ($id) => (int) $id)->all();
            $webhookIds = $db->table('webhook_logs')->where('event_id', 'like', $eventLike)->lockForUpdate()->pluck('id')->map(fn ($id) => (int) $id)->all();

            // Remove dependents first. The event pattern is intentionally distinct from the email pattern.
            if ($transactionRows->isNotEmpty()) {
                $db->table('payment_transactions')->whereIn('id', $transactionRows->pluck('id'))->delete();
            }
            if ($attemptIds !== []) {
                $db->table('checkout_attempts')->whereIn('id', $attemptIds)->delete();
            }
            if ($refundIds !== []) {
                $db->table('refund_operations')->whereIn('id', $refundIds)->delete();
            }
            if ($paymentIds !== []) {
                $db->table('payments')->whereIn('id', $paymentIds)->delete();
            }
            if ($bookingIds !== []) {
                $db->table('bookings')->whereIn('id', $bookingIds)->delete();
            }
            if ($spaceIds !== []) {
                $db->table('spaces')->whereIn('id', $spaceIds)->delete();
            }
            if ($userIds !== []) {
                $db->table('users')->whereIn('id', $userIds)->delete();
            }
            if ($webhookIds !== []) {
                $db->table('webhook_logs')->whereIn('id', $webhookIds)->delete();
            }
        }, 3);
    }

    private function assertNoResidualSyntheticFixtures(string $marker): void
    {
        if ($marker === '') {
            return;
        }
        if (! preg_match('/^[a-f0-9]{16}$/', $marker)) {
            throw new RuntimeException('Previous TiDB fixture marker is invalid; no test writes were attempted.');
        }

        $emailPattern = 'tidbcompat-'.$marker.'-%@example.test';
        $spacePattern = 'tidb-compat-'.$marker.'-%';
        $eventPattern = 'tidbcompat-'.$marker.'-%';
        $remaining = [
            'users' => DB::connection('mysql')->table('users')->where('email', 'like', $emailPattern)->count(),
            'spaces' => DB::connection('mysql')->table('spaces')->where('title', 'like', $spacePattern)->count(),
            'webhook_logs' => DB::connection('mysql')->table('webhook_logs')->where('event_id', 'like', $eventPattern)->count(),
        ];

        if (array_sum($remaining) !== 0) {
            throw new RuntimeException(sprintf(
                'Previous TiDB fixture marker still has synthetic rows (users=%d, spaces=%d, webhook_logs=%d); refusing to start another write run.',
                $remaining['users'],
                $remaining['spaces'],
                $remaining['webhook_logs'],
            ));
        }
    }
}
