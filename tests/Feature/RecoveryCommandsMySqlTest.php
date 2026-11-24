<?php

namespace Tests\Feature;

use App\Enums\BookingStatus;
use App\Enums\PaymentStatus;
use App\Enums\RefundOperationSource;
use App\Enums\RefundOperationStatus;
use App\Models\Booking;
use App\Models\CheckoutAttempt;
use App\Models\Payment;
use App\Models\PaymentTransaction;
use App\Models\RefundOperation;
use App\Models\Space;
use App\Models\User;
use App\Services\RefundReconciliationService;
use App\Services\stripe\StripeRefundService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\TestCase as LaravelTestCase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Mockery;
use RuntimeException;

class RecoveryCommandsMySqlTest extends LaravelTestCase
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
            throw new RuntimeException('Config cache prevents a reliable isolated test connection.');
        }

        $mysql = config('database.connections.mysql');
        if (! is_array($mysql) || empty($mysql['port'])) {
            throw new RuntimeException('The configured MySQL connection or its port is unavailable.');
        }

        config([
            'database.default' => 'mysql',
            'database.connections.mysql.driver' => 'mysql',
            'database.connections.mysql.host' => 'localhost',
            'database.connections.mysql.database' => 'room_booking_refund_test',
            'database.connections.mysql.url' => null,
        ]);
        DB::purge('mysql');

        $connection = DB::connection('mysql');
        if ($connection->getDriverName() !== 'mysql'
            || $connection->selectOne('SELECT DATABASE() AS db')->db !== 'room_booking_refund_test') {
            throw new RuntimeException('The active test connection is not room_booking_refund_test.');
        }

        foreach (['users', 'spaces', 'bookings', 'payments', 'checkout_attempts', 'payment_transactions', 'refund_operations'] as $table) {
            if (! Schema::connection('mysql')->hasTable($table)) {
                throw new RuntimeException("Required test table is missing: {$table}.");
            }
        }

        foreach (['recovery_eligible_at', 'submission_started_at'] as $column) {
            if (! Schema::connection('mysql')->hasColumn('refund_operations', $column)) {
                throw new RuntimeException("Required refund recovery column is missing: {$column}.");
            }
        }

        $connection->beginTransaction();
        $this->transactionStarted = true;
    }

    protected function tearDown(): void
    {
        if ($this->transactionStarted && DB::connection('mysql')->transactionLevel() > 0) {
            DB::connection('mysql')->rollBack();
        }

        parent::tearDown();
    }

    public function test_refund_reconcile_dry_run_is_read_only_and_never_resolves_stripe_reconciliation(): void
    {
        $eligible = $this->makeRefundOperation(RefundOperationStatus::Requested, true, false);
        $legacy = $this->makeRefundOperation(RefundOperationStatus::Requested, false, false);
        $started = $this->makeRefundOperation(RefundOperationStatus::Processing, true, true);
        $ids = [$eligible->id, $legacy->id, $started->id];
        $before = $this->refundSnapshot($ids);

        $reconciliation = Mockery::mock(RefundReconciliationService::class);
        $reconciliation->shouldNotReceive('reconcile');
        $stripe = Mockery::mock(StripeRefundService::class);
        $stripe->shouldNotReceive('refund');
        $stripe->shouldNotReceive('retrieveRefund');
        $stripe->shouldNotReceive('listRefundsForPaymentIntent');
        $this->app->instance(RefundReconciliationService::class, $reconciliation);
        $this->app->instance(StripeRefundService::class, $stripe);

        $exitCode = Artisan::call('refunds:reconcile', ['--dry-run' => true]);
        $output = Artisan::output();

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('would_submit_if_executed', $output);
        $this->assertStringContainsString('manual_review_no_safe_submission_proof', $output);
        $this->assertStringContainsString('provider_lookup_only_if_executed', $output);
        $this->assertStringContainsString('no Stripe calls or database writes were made', $output);
        $this->assertSame($before, $this->refundSnapshot($ids));
        $stripe->shouldNotHaveReceived('refund');
        $stripe->shouldNotHaveReceived('retrieveRefund');
        $stripe->shouldNotHaveReceived('listRefundsForPaymentIntent');
    }

    public function test_recovery_report_covers_stuck_case_types_without_pii_provider_ids_or_writes(): void
    {
        [$customer, $booking, $payment] = $this->makeBookingAndPayment(
            PaymentStatus::Processing,
            BookingStatus::PendingPayment,
            now()->subMinutes(20),
        );

        CheckoutAttempt::query()->create([
            'uuid' => (string) str()->uuid(),
            'payment_id' => $payment->id,
            'request_key_hash' => hash('sha256', 'recovery-report-attempt'),
            'request_key_hashes' => [],
            'request_fingerprint' => hash('sha256', implode('|', [$booking->id, $payment->id, '25.00', 'usd'])),
            'stripe_idempotency_key' => 'checkout-attempt-report-'.$payment->id,
            'stripe_session_id' => null,
            'active_key' => 'checkout-payment-report-'.$payment->id,
            'status' => 'unknown',
            'amount' => 25,
            'currency' => 'usd',
            'last_error_code' => 'provider_result_unknown',
        ]);

        PaymentTransaction::query()->create([
            'payment_id' => $payment->id,
            'type' => 'payment_conflict',
            'amount' => 25,
            'currency' => 'USD',
            'meta' => [
                'payment_intent_id' => 'pi_private_test_value',
                'conflict_reason' => 'booking_confirmed_while_payment_pending',
                'stripe_success_timing' => ['classification' => 'requires_review'],
            ],
        ]);

        $refund = $this->makeRefundOperation(RefundOperationStatus::Requested, true, false);
        $this->makeRefundOperation(RefundOperationStatus::Unknown, true, true);
        $before = $this->domainSnapshot();

        $stripe = Mockery::mock(StripeRefundService::class);
        $stripe->shouldNotReceive('refund');
        $stripe->shouldNotReceive('retrieveRefund');
        $stripe->shouldNotReceive('listRefundsForPaymentIntent');
        $this->app->instance(StripeRefundService::class, $stripe);

        $exitCode = Artisan::call('bookings:recovery-report', ['--limit' => 100]);
        $output = Artisan::output();

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('Expired bookings held for recovery/review', $output);
        $this->assertStringContainsString('Active Checkout attempts', $output);
        $this->assertStringContainsString('unknown_outcome_session_id_missing', $output);
        $this->assertStringContainsString('Processing or overdue pending payments', $output);
        $this->assertStringContainsString('Payment conflict evidence', $output);
        $this->assertStringContainsString('booking_confirmed_while_payment_pending', $output);
        $this->assertStringContainsString('Active Refund operations', $output);
        $this->assertStringContainsString('eligible_unsent_locally_only', $output);
        $this->assertStringNotContainsString($customer->email, $output);
        $this->assertStringNotContainsString('pi_private_test_value', $output);
        $this->assertSame($before, $this->domainSnapshot());
        $stripe->shouldNotHaveReceived('refund');
        $stripe->shouldNotHaveReceived('retrieveRefund');
        $stripe->shouldNotHaveReceived('listRefundsForPaymentIntent');
    }

    private function makeRefundOperation(RefundOperationStatus $status, bool $recoveryEligible, bool $submissionStarted): RefundOperation
    {
        [, , $payment] = $this->makeBookingAndPayment(PaymentStatus::Paid, BookingStatus::Confirmed, null, true);
        $now = now();

        $id = DB::table('refund_operations')->insertGetId([
            'payment_id' => $payment->id,
            'source' => RefundOperationSource::CustomerCancel->value,
            'requested_by' => null,
            'status' => $status->value,
            'amount_minor' => 2500,
            'currency' => 'USD',
            'idempotency_key' => 'refund-op-report-'.$payment->id,
            'active_key' => 'refund-payment-report-'.$payment->id,
            'attempt_count' => $submissionStarted ? 1 : 0,
            'requested_at' => $now->copy()->subMinutes(12),
            'recovery_eligible_at' => $recoveryEligible ? $now->copy()->subMinutes(12) : null,
            'submission_started_at' => $submissionStarted ? $now->copy()->subMinutes(10) : null,
            'last_checked_at' => null,
            'created_at' => $now->copy()->subMinutes(12),
            'updated_at' => $now->copy()->subMinutes(12),
        ]);

        return RefundOperation::query()->findOrFail($id);
    }

    /** @return array{User,Booking,Payment} */
    private function makeBookingAndPayment(
        PaymentStatus $paymentStatus,
        BookingStatus $bookingStatus,
        mixed $expiresAt,
        bool $paid = false,
    ): array {
        $token = bin2hex(random_bytes(8));
        $now = now();
        $customer = User::query()->create([
            'name' => 'Recovery Test '.$token,
            'email' => 'recovery-'.$token.'@example.test',
            'password' => Hash::make('TemporaryTest123!'),
            'role' => 'customer',
        ]);
        $space = Space::query()->create([
            'title' => 'Recovery Test Space '.$token,
            'price_per_hour' => 25,
            'status' => 'available',
            'created_by' => $customer->id,
        ]);
        $booking = Booking::query()->create([
            'user_id' => $customer->id,
            'space_id' => $space->id,
            'start_time' => $now->copy()->addDays(2),
            'end_time' => $now->copy()->addDays(2)->addHour(),
            'total_amount' => 25,
            'currency' => 'USD',
            'status' => $bookingStatus,
            'expires_at' => $expiresAt,
        ]);
        $payment = Payment::query()->create([
            'booking_id' => $booking->id,
            'provider' => 'stripe',
            'payment_intent_id' => 'pi_internal_test_'.$token,
            'status' => $paymentStatus,
            'amount' => 25,
            'currency' => 'USD',
            'paid_at' => $paid ? $now : null,
        ]);

        return [$customer, $booking, $payment];
    }

    /** @param list<int> $ids */
    private function refundSnapshot(array $ids): array
    {
        return DB::table('refund_operations')
            ->whereIn('id', $ids)
            ->orderBy('id')
            ->get(['id', 'status', 'attempt_count', 'recovery_eligible_at', 'submission_started_at', 'last_checked_at', 'last_error'])
            ->map(fn (object $row): array => (array) $row)
            ->all();
    }

    private function domainSnapshot(): array
    {
        return [
            'bookings' => DB::table('bookings')->orderBy('id')->pluck('status', 'id')->all(),
            'payments' => DB::table('payments')->orderBy('id')->pluck('status', 'id')->all(),
            'attempts' => DB::table('checkout_attempts')->orderBy('id')->pluck('status', 'id')->all(),
            'transactions' => DB::table('payment_transactions')->orderBy('id')->pluck('type', 'id')->all(),
            'refunds' => DB::table('refund_operations')->orderBy('id')->pluck('status', 'id')->all(),
        ];
    }
}
