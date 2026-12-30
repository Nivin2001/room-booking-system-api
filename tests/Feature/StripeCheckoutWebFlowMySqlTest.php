<?php

namespace Tests\Feature;

use App\Enums\BookingStatus;
use App\Enums\CheckoutAttemptStatus;
use App\Enums\PaymentStatus;
use App\Enums\RefundOperationEvidence;
use App\Enums\RefundOperationSource;
use App\Enums\RefundOperationStatus;
use App\Models\Booking;
use App\Models\CheckoutAttempt;
use App\Models\Payment;
use App\Models\PaymentTransaction;
use App\Models\RefundOperation;
use App\Models\Space;
use App\Models\User;
use App\Services\AvailabilityService;
use App\Services\PendingBookingExpiryService;
use App\Services\stripe\StripeWebhookService;
use App\Services\stripe\StripeCheckoutService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\TestCase as LaravelTestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Stripe\Exception\ApiConnectionException;
use Symfony\Component\Console\Output\BufferedOutput;
use Throwable;

class StripeCheckoutWebFlowMySqlTest extends LaravelTestCase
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
            'database.connections.mysql.unix_socket' => '',
            'session.driver' => 'array',
            'cache.default' => 'array',
            'services.stripe.secret' => 'sk_test_checkout_fake',
        ]);
        DB::purge('mysql');

        if (DB::connection('mysql')->getDriverName() !== 'mysql'
            || DB::connection('mysql')->selectOne('SELECT DATABASE() AS db')->db !== 'room_booking_refund_test') {
            throw new RuntimeException('The active test connection is not room_booking_refund_test.');
        }

        foreach (['users', 'spaces', 'bookings', 'payments', 'payment_transactions', 'checkout_attempts', 'webhook_logs'] as $table) {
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

    public function test_customer_can_start_checkout_for_owned_pending_booking_using_backend_amount(): void
    {
        [$customer, $booking] = $this->makeBooking();
        $fake = $this->bindFakeCheckout();
        $key = $this->checkoutRequestKey();

        $this->actingAs($customer, 'web')
            ->post(route('spaces.bookings.checkout', $booking->id), ['amount' => '0.01', 'currency' => 'xxx', 'checkout_request_key' => $key])
            ->assertRedirect('https://checkout.stripe.test/session-test-1');

        $payment = Payment::query()->where('booking_id', $booking->id)->firstOrFail();
        $this->assertSame(PaymentStatus::Pending, $payment->status);
        $this->assertSame('48.00', number_format((float) $payment->amount, 2, '.', ''));
        $this->assertSame('usd', strtolower($payment->currency));
        $this->assertSame('stripe', $payment->provider);
        $this->assertSame('cs_test_checkout_1', $payment->provider_reference);
        $attempt = CheckoutAttempt::query()->where('payment_id', $payment->id)->firstOrFail();
        $this->assertSame(CheckoutAttemptStatus::Open, $attempt->status);
        $this->assertNotSame('booking-'.$booking->id.'-payment-'.$payment->id, $attempt->stripe_idempotency_key);
        $this->assertSame(1, $fake->created);
        $this->assertStringContainsString('{CHECKOUT_SESSION_ID}', $fake->successUrl);
        $this->assertStringContainsString('/payment-cancelled', $fake->cancelUrl);
        $this->assertSame(0, DB::table('payment_transactions')->where('payment_id', $payment->id)->count());
        $this->assertSame(BookingStatus::PendingPayment, $booking->fresh()->status);
    }

    public function test_existing_checkout_session_is_reused_instead_of_creating_another(): void
    {
        [$customer, $booking] = $this->makeBooking();
        $fake = $this->bindFakeCheckout();
        $key = $this->checkoutRequestKey();

        $this->actingAs($customer, 'web')
            ->post(route('spaces.bookings.checkout', $booking->id), ['checkout_request_key' => $key])
            ->assertRedirect('https://checkout.stripe.test/session-test-1');
        $this->post(route('spaces.bookings.checkout', $booking->id), ['checkout_request_key' => $key])
            ->assertRedirect('https://checkout.stripe.test/session-test-1');

        $this->assertSame(1, $fake->created);
        $this->assertSame(1, $fake->retrieved);
        $this->assertSame(1, Payment::query()->where('booking_id', $booking->id)->count());
        $this->assertSame(1, CheckoutAttempt::query()->where('payment_id', Payment::query()->where('booking_id', $booking->id)->value('id'))->count());
    }

    public function test_request_key_reused_for_an_active_attempt_stays_bound_after_expiry(): void
    {
        [$customer, $booking] = $this->makeBooking();
        $fake = $this->bindFakeCheckout();
        $initialKey = $this->checkoutRequestKey();
        $retryKey = $this->checkoutRequestKey();

        $this->actingAs($customer, 'web')
            ->post(route('spaces.bookings.checkout', $booking->id), ['checkout_request_key' => $initialKey])
            ->assertRedirect();
        $attempt = $this->attemptsForBooking($booking)->firstOrFail();

        $this->post(route('spaces.bookings.checkout', $booking->id), ['checkout_request_key' => $retryKey])
            ->assertRedirect();
        $this->assertContains(hash('sha256', $retryKey), $attempt->fresh()->request_key_hashes);

        $fake->retrievedSession = clone $fake->createdSessions[0];
        $fake->retrievedSession->status = 'expired';
        $fake->retrievedSession->url = null;

        $this->post(route('spaces.bookings.checkout', $booking->id), ['checkout_request_key' => $retryKey])
            ->assertRedirect(route('spaces.bookings.confirmation', $booking->id));

        $this->assertSame(1, $fake->created);
        $this->assertSame(1, CheckoutAttempt::query()->where('payment_id', $attempt->payment_id)->count());
        $this->assertSame(CheckoutAttemptStatus::Expired, $attempt->fresh()->status);
    }

    public function test_customer_cannot_start_checkout_for_another_users_booking(): void
    {
        [$owner, $booking] = $this->makeBooking();
        $otherCustomer = $this->makeUser();
        $fake = $this->bindFakeCheckout();

        $this->actingAs($otherCustomer, 'web')
            ->post(route('spaces.bookings.checkout', $booking->id), ['checkout_request_key' => $this->checkoutRequestKey()])
            ->assertNotFound();

        $this->assertSame(0, $fake->created);
        $this->assertSame(0, Payment::query()->where('booking_id', $booking->id)->count());
    }

    public function test_paid_payment_is_not_payable_even_if_booking_still_says_pending(): void
    {
        [$customer, $booking] = $this->makeBooking();
        $payment = $this->makePayment($booking, PaymentStatus::Paid);
        $fake = $this->bindFakeCheckout();

        $this->actingAs($customer, 'web')
            ->post(route('spaces.bookings.checkout', $booking->id), ['checkout_request_key' => $this->checkoutRequestKey()])
            ->assertRedirect(route('spaces.bookings.confirmation', $booking->id))
            ->assertSessionHasErrors('checkout');

        $this->assertSame(0, $fake->created);
        $this->assertSame(PaymentStatus::Paid, $payment->fresh()->status);
        $this->assertSame(BookingStatus::PendingPayment, $booking->fresh()->status);
    }

    public function test_demo_payment_is_not_converted_or_reused_for_stripe_checkout(): void
    {
        [$customer, $booking] = $this->makeBooking();
        $payment = $this->makePayment($booking, PaymentStatus::Pending);
        $payment->update(['provider' => 'demo', 'provider_reference' => 'demo-session-1']);
        $fake = $this->bindFakeCheckout();

        $this->assertFalse(app(StripeCheckoutService::class)->canStartCheckout($booking->fresh()));

        try {
            app(StripeCheckoutService::class)->createCheckoutSession($booking->fresh(), $this->checkoutRequestKey());
            $this->fail('A demo payment must not be reused for Stripe Checkout.');
        } catch (\DomainException $exception) {
            $this->assertSame('Payment belongs to a different provider.', $exception->getMessage());
        }

        $this->actingAs($customer, 'web')
            ->post(route('spaces.bookings.checkout', $booking->id), ['checkout_request_key' => $this->checkoutRequestKey()])
            ->assertRedirect(route('spaces.bookings.confirmation', $booking->id))
            ->assertSessionHasErrors('checkout');

        $this->assertSame('demo', $payment->fresh()->provider);
        $this->assertSame('demo-session-1', $payment->fresh()->provider_reference);
        $this->assertSame(PaymentStatus::Pending, $payment->fresh()->status);
        $this->assertSame(0, $fake->created);
        $this->assertSame(0, $fake->retrieved);
    }

    public function test_checkout_webhook_rejects_demo_provider_payment(): void
    {
        [, $booking] = $this->makeBooking();
        $payment = $this->makePayment($booking, PaymentStatus::Pending);
        $payment->update([
            'provider' => 'demo',
            'provider_reference' => 'cs_demo_session',
        ]);
        $event = (object) [
            'id' => 'evt_demo_provider_'.$payment->id,
            'type' => 'checkout.session.completed',
            'data' => (object) ['object' => (object) [
                'id' => 'cs_demo_session',
                'mode' => 'payment',
                'payment_status' => 'paid',
                'payment_intent' => 'pi_demo_'.$payment->id,
                'amount_total' => 4800,
                'currency' => 'usd',
                'metadata' => (object) [
                    'payment_id' => (string) $payment->id,
                    'booking_id' => (string) $booking->id,
                ],
            ]],
        ];

        $response = app(StripeWebhookService::class)->processEvent($event, []);

        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame('demo', $payment->fresh()->provider);
        $this->assertSame(PaymentStatus::Pending, $payment->fresh()->status);
        $this->assertSame(BookingStatus::PendingPayment, $booking->fresh()->status);
        $this->assertSame(0, DB::table('payment_transactions')->where('payment_id', $payment->id)->count());
        $this->assertNull(DB::table('webhook_logs')->where('event_id', $event->id)->value('processed_at'));
    }

    public function test_demo_mode_rejects_live_stripe_key_before_checkout_writes_or_provider_calls(): void
    {
        [, $booking] = $this->makeBooking();
        $fake = $this->bindFakeCheckout();
        config(['demo.enabled' => true, 'services.stripe.secret' => 'sk_live_test_placeholder']);

        try {
            $fake->createCheckoutSession($booking, $this->checkoutRequestKey());
            $this->fail('Demo Mode must reject a live Stripe key before creating checkout records.');
        } catch (\DomainException $exception) {
            $this->assertSame('Demo Mode requires Stripe Test Mode credentials.', $exception->getMessage());
        }

        $this->assertSame(0, $fake->created);
        $this->assertSame(0, Payment::query()->where('booking_id', $booking->id)->count());
        $this->assertSame(0, $this->attemptsForBooking($booking)->count());
    }

    public function test_demo_mode_rejects_live_or_unmarked_webhooks_before_financial_writes(): void
    {
        [, $booking] = $this->makeBooking();
        $payment = $this->makePayment($booking, PaymentStatus::Processing);
        $liveEvent = $this->successfulCheckoutEvent($booking, $payment, 'evt_demo_live_blocked', now());
        $liveEvent->livemode = true;
        config(['demo.enabled' => true]);

        $response = app(StripeWebhookService::class)->processEvent($liveEvent, [], now());

        $this->assertSame(400, $response->getStatusCode());
        $this->assertFalse(\App\Models\WebhookLog::query()->where('event_id', $liveEvent->id)->exists());
        $this->assertSame(PaymentStatus::Processing, $payment->fresh()->status);
        $this->assertSame(BookingStatus::PendingPayment, $booking->fresh()->status);

        $unmarkedEvent = $this->successfulCheckoutEvent($booking, $payment, 'evt_demo_unmarked_blocked', now());
        $unmarkedResponse = app(StripeWebhookService::class)->processEvent($unmarkedEvent, [], now());
        $this->assertSame(400, $unmarkedResponse->getStatusCode());
        $this->assertFalse(\App\Models\WebhookLog::query()->where('event_id', $unmarkedEvent->id)->exists());
    }

    public function test_non_pending_booking_cannot_start_checkout(): void
    {
        [$customer, $booking] = $this->makeBooking(BookingStatus::Confirmed);
        $this->makePayment($booking, PaymentStatus::Pending);
        $fake = $this->bindFakeCheckout();

        $this->actingAs($customer, 'web')
            ->post(route('spaces.bookings.checkout', $booking->id), ['checkout_request_key' => $this->checkoutRequestKey()])
            ->assertRedirect(route('spaces.bookings.confirmation', $booking->id))
            ->assertSessionHasErrors('checkout');

        $this->assertSame(0, $fake->created);
        $this->assertSame(BookingStatus::Confirmed, $booking->fresh()->status);
    }

    public function test_checkout_is_rejected_for_a_booking_whose_start_time_has_passed(): void
    {
        [$customer, $booking] = $this->makeBooking();
        $booking->update(['start_time' => now()->subMinute()]);
        $fake = $this->bindFakeCheckout();

        $this->assertFalse(app(StripeCheckoutService::class)->canStartCheckout($booking->fresh()));
        $this->actingAs($customer, 'web')
            ->post(route('spaces.bookings.checkout', $booking->id), ['checkout_request_key' => $this->checkoutRequestKey()])
            ->assertRedirect(route('spaces.bookings.confirmation', $booking->id))
            ->assertSessionHasErrors('checkout');

        $this->assertSame(0, $fake->created);
        $this->assertSame(0, $fake->retrieved);
        $this->assertSame(0, Payment::query()->where('booking_id', $booking->id)->count());
        $this->assertSame(0, $this->attemptsForBooking($booking)->count());
    }

    public function test_checkout_is_rejected_after_booking_expiration_without_creating_a_payment_or_attempt(): void
    {
        [$customer, $booking] = $this->makeBooking();
        $booking->update(['expires_at' => now()->subSecond()]);
        $fake = $this->bindFakeCheckout();

        $this->actingAs($customer, 'web')
            ->post(route('spaces.bookings.checkout', $booking->id), ['checkout_request_key' => $this->checkoutRequestKey()])
            ->assertRedirect(route('spaces.bookings.confirmation', $booking->id))
            ->assertSessionHasErrors('checkout');

        $this->assertSame(0, $fake->created);
        $this->assertSame(0, $fake->retrieved);
        $this->assertSame(0, Payment::query()->where('booking_id', $booking->id)->count());
        $this->assertSame(0, $this->attemptsForBooking($booking)->count());
    }

    public function test_ineligible_booking_does_not_reuse_an_existing_open_checkout_attempt(): void
    {
        [$customer, $booking] = $this->makeBooking();
        $fake = $this->bindFakeCheckout();
        $key = $this->checkoutRequestKey();

        $this->actingAs($customer, 'web')
            ->post(route('spaces.bookings.checkout', $booking->id), ['checkout_request_key' => $key])
            ->assertRedirect('https://checkout.stripe.test/session-test-1');
        $attempt = $this->attemptsForBooking($booking)->firstOrFail();
        $this->assertSame(CheckoutAttemptStatus::Open, $attempt->status);

        $booking->update(['start_time' => now()->subMinute()]);
        $this->post(route('spaces.bookings.checkout', $booking->id), ['checkout_request_key' => $key])
            ->assertRedirect(route('spaces.bookings.confirmation', $booking->id))
            ->assertSessionHasErrors('checkout');

        $this->assertSame(1, $fake->created);
        $this->assertSame(0, $fake->retrieved);
        $this->assertSame(CheckoutAttemptStatus::Open, $attempt->fresh()->status);
        $this->assertSame('checkout-payment-'.$attempt->payment_id, $attempt->fresh()->active_key);
        $this->assertSame(1, $this->attemptsForBooking($booking)->count());
    }

    public function test_checkout_url_is_withheld_if_booking_becomes_ineligible_while_session_is_retrieved(): void
    {
        [$customer, $booking] = $this->makeBooking();
        $fake = $this->bindFakeCheckout();
        $key = $this->checkoutRequestKey();

        $this->actingAs($customer, 'web')
            ->post(route('spaces.bookings.checkout', $booking->id), ['checkout_request_key' => $key])
            ->assertRedirect('https://checkout.stripe.test/session-test-1');
        $attempt = $this->attemptsForBooking($booking)->firstOrFail();
        $fake->bookingToMakeIneligibleDuringRetrieve = $booking;

        $this->post(route('spaces.bookings.checkout', $booking->id), ['checkout_request_key' => $key])
            ->assertRedirect(route('spaces.bookings.confirmation', $booking->id));

        $this->assertSame(1, $fake->created);
        $this->assertSame(1, $fake->retrieved);
        $this->assertSame(CheckoutAttemptStatus::Open, $attempt->fresh()->status);
        $this->assertTrue($booking->fresh()->start_time->isPast());
    }

    public function test_checkout_attempt_with_expired_local_session_snapshot_is_not_rendered_or_reused(): void
    {
        [$customer, $booking] = $this->makeBooking();
        $fake = $this->bindFakeCheckout();
        $key = $this->checkoutRequestKey();

        $this->actingAs($customer, 'web')
            ->post(route('spaces.bookings.checkout', $booking->id), ['checkout_request_key' => $key])
            ->assertRedirect('https://checkout.stripe.test/session-test-1');
        $attempt = $this->attemptsForBooking($booking)->firstOrFail();
        $attempt->update(['expires_at' => now()->subSecond()]);

        $this->get(route('customer.bookings.show', $booking->id))
            ->assertOk()
            ->assertDontSee(route('spaces.bookings.checkout', $booking->id));
        $this->post(route('spaces.bookings.checkout', $booking->id), ['checkout_request_key' => $key])
            ->assertRedirect(route('spaces.bookings.confirmation', $booking->id))
            ->assertSessionHasErrors('checkout');

        $this->assertSame(1, $fake->created);
        $this->assertSame(0, $fake->retrieved);
        $this->assertSame(CheckoutAttemptStatus::Open, $attempt->fresh()->status);
        $this->assertNotNull($attempt->fresh()->active_key);
    }

    public function test_open_session_past_its_provider_expiration_snapshot_is_not_usable(): void
    {
        [$customer, $booking] = $this->makeBooking();
        $fake = $this->bindFakeCheckout();
        $key = $this->checkoutRequestKey();

        $this->actingAs($customer, 'web')
            ->post(route('spaces.bookings.checkout', $booking->id), ['checkout_request_key' => $key])
            ->assertRedirect('https://checkout.stripe.test/session-test-1');
        $attempt = $this->attemptsForBooking($booking)->firstOrFail();
        $fake->retrievedSession = clone $fake->createdSessions[0];
        $fake->retrievedSession->expires_at = now()->subSecond()->timestamp;

        $this->post(route('spaces.bookings.checkout', $booking->id), ['checkout_request_key' => $this->checkoutRequestKey()])
            ->assertRedirect(route('spaces.bookings.confirmation', $booking->id));

        $this->assertSame(1, $fake->created);
        $this->assertSame(1, $fake->retrieved);
        $this->assertSame(CheckoutAttemptStatus::Unknown, $attempt->fresh()->status);
        $this->assertSame('checkout-payment-'.$attempt->payment_id, $attempt->fresh()->active_key);
    }

    public function test_authentication_failure_without_http_status_keeps_one_unresolved_attempt(): void
    {
        [, $booking] = $this->makeBooking();
        $fake = $this->bindFakeCheckout();
        $fake->exceptionToThrow = \Stripe\Exception\AuthenticationException::factory('Synthetic failure');
        $key = $this->checkoutRequestKey();

        $first = $fake->createCheckoutSession($booking, $key);
        $this->assertSame('AuthenticationException', $first['attempt']->fresh()->last_error_code);
        $second = $fake->createCheckoutSession($booking->fresh(), $key);

        $this->assertNull($first['url']);
        $this->assertNull($second['url']);
        $this->assertSame(1, $fake->created);
        $this->assertSame(1, $fake->searched);
        $this->assertSame(1, $this->attemptsForBooking($booking)->count());
        $this->assertSame(CheckoutAttemptStatus::Unknown, $first['attempt']->fresh()->status);
        $this->assertSame('session_not_found_during_reconciliation', $first['attempt']->fresh()->last_error_code);
    }

    public function test_authentication_failure_with_http_status_is_recorded_as_failed(): void
    {
        [, $booking] = $this->makeBooking();
        $fake = $this->bindFakeCheckout();
        $fake->exceptionToThrow = \Stripe\Exception\AuthenticationException::factory('Synthetic failure', 401);

        $result = $fake->createCheckoutSession($booking, $this->checkoutRequestKey());

        $this->assertNull($result['url']);
        $this->assertSame(CheckoutAttemptStatus::Failed, $result['attempt']->status);
        $this->assertNull($result['attempt']->active_key);
        $this->assertSame(PaymentStatus::Pending, $result['payment']->status);
        $this->assertSame(BookingStatus::PendingPayment, $booking->fresh()->status);
    }

    public function test_retrieval_failure_does_not_create_a_second_session(): void
    {
        [, $booking] = $this->makeBooking();
        $fake = $this->bindFakeCheckout();
        $first = $fake->createCheckoutSession($booking, $this->checkoutRequestKey());
        $this->assertNotNull($first['url']);
        $fake->retrieveException = new RuntimeException('Synthetic retrieval failure');

        $result = $fake->createCheckoutSession($booking->fresh(), $this->checkoutRequestKey());

        $this->assertNull($result['url']);
        $this->assertSame(1, $fake->created);
        $this->assertSame(1, $fake->retrieved);
        $this->assertSame(1, $this->attemptsForBooking($booking)->count());
    }

    public function test_search_failure_keeps_the_existing_attempt_unresolved(): void
    {
        [, $booking] = $this->makeBooking();
        $fake = $this->bindFakeCheckout();
        $fake->shouldFail = true;
        $first = $fake->createCheckoutSession($booking, $this->checkoutRequestKey());
        $fake->shouldFail = false;
        $fake->searchException = new RuntimeException('Synthetic search failure');

        $result = $fake->reconcileCheckoutAttempt($booking->fresh());

        $this->assertSame('unresolved', $result['state']);
        $this->assertSame(CheckoutAttemptStatus::Unknown, $first['attempt']->fresh()->status);
        $this->assertSame(1, $fake->created);
        $this->assertSame(1, $fake->searched);
        $this->assertSame(1, $this->attemptsForBooking($booking)->count());
    }

    public function test_missing_session_url_does_not_create_a_second_session(): void
    {
        [, $booking] = $this->makeBooking();
        $fake = $this->bindFakeCheckout();
        $fake->onCreate = static function ($session): void {
            $session->url = null;
        };
        $key = $this->checkoutRequestKey();

        $first = $fake->createCheckoutSession($booking, $key);
        $second = $fake->createCheckoutSession($booking->fresh(), $key);

        $this->assertNull($first['url']);
        $this->assertNull($second['url']);
        $this->assertSame(CheckoutAttemptStatus::Unknown, $first['attempt']->fresh()->status);
        $this->assertSame(1, $fake->created);
        $this->assertSame(1, $this->attemptsForBooking($booking)->count());
    }

    public function test_checkout_creation_failure_is_reported_without_leaking_provider_error(): void
    {
        [$customer, $booking] = $this->makeBooking();
        $fake = $this->bindFakeCheckout();
        $fake->shouldFail = true;

        $this->actingAs($customer, 'web')
            ->from(route('spaces.bookings.confirmation', $booking->id))
            ->post(route('spaces.bookings.checkout', $booking->id), ['checkout_request_key' => $this->checkoutRequestKey()])
            ->assertRedirect(route('spaces.bookings.confirmation', $booking->id))
            ->assertSessionHas('payment_notice');

        $payment = Payment::query()->where('booking_id', $booking->id)->firstOrFail();
        $this->assertSame(PaymentStatus::Processing, $payment->status);
        $this->assertNull($payment->provider_reference);
        $this->assertSame(BookingStatus::PendingPayment, $booking->fresh()->status);
        $attempt = CheckoutAttempt::query()->where('payment_id', $payment->id)->firstOrFail();
        $this->assertSame(CheckoutAttemptStatus::Unknown, $attempt->status);
        $this->get(route('spaces.bookings.confirmation', $booking->id))
            ->assertOk()->assertSee('نتيجة الدفع غير محسومة')->assertSee('تحقق من حالة الدفع');
    }

    public function test_api_connection_failure_logs_only_sanitized_curl_diagnostics(): void
    {
        [$customer, $booking] = $this->makeBooking();
        $fake = $this->bindFakeCheckout();
        $fake->exceptionToThrow = new ApiConnectionException(
            'Network error [errno 60]: certificate verify failed https://api.stripe.com/v1/checkout/sessions Authorization: Bearer sk_test_do_not_log customer@example.test'
        );
        Log::spy();

        $this->actingAs($customer, 'web')
            ->from(route('spaces.bookings.confirmation', $booking->id))
            ->post(route('spaces.bookings.checkout', $booking->id), ['checkout_request_key' => $this->checkoutRequestKey()])
            ->assertRedirect(route('spaces.bookings.confirmation', $booking->id));

        $payment = Payment::query()->where('booking_id', $booking->id)->firstOrFail();
        $attempt = CheckoutAttempt::query()->where('payment_id', $payment->id)->firstOrFail();

        $this->assertSame(PaymentStatus::Processing, $payment->status);
        $this->assertSame(CheckoutAttemptStatus::Unknown, $attempt->status);
        $this->assertSame('checkout-payment-'.$payment->id, $attempt->active_key);
        $this->assertNull($attempt->stripe_session_id);

        Log::shouldHaveReceived('warning')->once()->with(
            'Stripe Checkout connection failed.',
            \Mockery::on(function (array $context) use ($booking, $payment, $attempt): bool {
                $serialized = json_encode($context);

                return $context['booking_id'] === $booking->id
                    && $context['payment_id'] === $payment->id
                    && $context['checkout_attempt_id'] === $attempt->id
                    && $context['exception'] === 'ApiConnectionException'
                    && $context['curl_errno'] === 60
                    && $context['curl_category'] === 'certificate_verification_failed'
                    && ! str_contains($serialized, 'api.stripe.com')
                    && ! str_contains($serialized, 'Authorization')
                    && ! str_contains($serialized, 'sk_test_do_not_log')
                    && ! str_contains($serialized, 'customer@example.test');
            })
        );
    }

    public function test_unknown_attempt_can_be_reconciled_to_a_verified_open_session_without_creating_another(): void
    {
        [$customer, $booking] = $this->makeBooking();
        $fake = $this->bindFakeCheckout();
        $fake->shouldFail = true;

        $this->actingAs($customer, 'web')
            ->post(route('spaces.bookings.checkout', $booking->id), ['checkout_request_key' => $this->checkoutRequestKey()])
            ->assertRedirect(route('spaces.bookings.confirmation', $booking->id));

        $payment = Payment::query()->where('booking_id', $booking->id)->firstOrFail();
        $attempt = CheckoutAttempt::query()->where('payment_id', $payment->id)->firstOrFail();
        $this->assertSame(CheckoutAttemptStatus::Unknown, $attempt->status);
        $fake->sessionsByAttempt = [$this->sessionForAttempt($attempt, $payment, $booking)];

        $this->post(route('spaces.bookings.check-payment-status', $booking->id))
            ->assertRedirect('https://checkout.stripe.test/recovered-session');

        $this->assertSame(1, $fake->created, 'Reconciliation must never create a Checkout Session.');
        $this->assertSame(1, $fake->searched);
        $this->assertSame(CheckoutAttemptStatus::Open, $attempt->fresh()->status);
        $this->assertSame('cs_test_recovered', $attempt->fresh()->stripe_session_id);
        $this->assertSame('cs_test_recovered', $payment->fresh()->provider_reference);
        $this->assertSame(BookingStatus::PendingPayment, $booking->fresh()->status);
        $this->assertSame(0, PaymentTransaction::query()->where('payment_id', $payment->id)->count());
    }

    public function test_empty_session_search_keeps_unknown_attempt_locked_and_repeated_checks_never_create(): void
    {
        [$customer, $booking] = $this->makeBooking();
        $fake = $this->bindFakeCheckout();
        $fake->shouldFail = true;
        $this->actingAs($customer, 'web')->post(route('spaces.bookings.checkout', $booking->id), ['checkout_request_key' => $this->checkoutRequestKey()]);
        $payment = Payment::query()->where('booking_id', $booking->id)->firstOrFail();
        $attempt = CheckoutAttempt::query()->where('payment_id', $payment->id)->firstOrFail();
        $fake->sessionsByAttempt = [];

        for ($i = 0; $i < 2; $i++) {
            $this->post(route('spaces.bookings.check-payment-status', $booking->id))
                ->assertRedirect(route('spaces.bookings.confirmation', $booking->id))
                ->assertSessionHas('payment_notice');
        }

        $this->assertSame(1, $fake->created);
        $this->assertSame(2, $fake->searched);
        $this->assertSame(CheckoutAttemptStatus::Unknown, $attempt->fresh()->status);
        $this->assertSame('checkout-payment-'.$payment->id, $attempt->fresh()->active_key);
        $this->assertSame(PaymentStatus::Processing, $payment->fresh()->status);
        $this->assertSame(1, CheckoutAttempt::query()->where('payment_id', $payment->id)->whereNotNull('active_key')->count());
    }

    public function test_expired_booking_never_resumes_an_open_session_during_reconciliation(): void
    {
        [$customer, $booking] = $this->makeBooking();
        $fake = $this->bindFakeCheckout();
        $fake->shouldFail = true;
        $this->actingAs($customer, 'web')->post(route('spaces.bookings.checkout', $booking->id), ['checkout_request_key' => $this->checkoutRequestKey()]);
        $payment = Payment::query()->where('booking_id', $booking->id)->firstOrFail();
        $attempt = CheckoutAttempt::query()->where('payment_id', $payment->id)->firstOrFail();
        $booking->update(['expires_at' => now()->subSecond()]);
        $fake->sessionsByAttempt = [$this->sessionForAttempt($attempt, $payment, $booking)];

        $this->post(route('spaces.bookings.check-payment-status', $booking->id))
            ->assertRedirect(route('spaces.bookings.confirmation', $booking->id));
        $this->assertSame(1, $fake->created);
        $this->assertSame(CheckoutAttemptStatus::Open, $attempt->fresh()->status);
        $this->assertSame('checkout-payment-'.$payment->id, $attempt->fresh()->active_key);
        $this->actingAs($customer, 'web')->get(route('spaces.bookings.confirmation', $booking->id))
            ->assertOk()->assertDontSee(route('spaces.bookings.checkout', $booking->id));
    }

    public function test_expire_command_expires_due_unpaid_booking_without_pending_checkout(): void
    {
        [$customer, $booking] = $this->makeBooking();
        $booking->update(['expires_at' => now()->subSecond()]);

        $this->assertSame(0, Artisan::call('bookings:expire'));
        $this->assertSame(BookingStatus::Expired, $booking->fresh()->status);
        $this->assertTrue(app(AvailabilityService::class)->isAvailable($booking->space_id, $booking->start_time, $booking->end_time));
    }

    public function test_expire_command_holds_processing_payment_and_reports_recovery_need(): void
    {
        [$customer, $booking] = $this->makeBooking();
        $booking->update(['expires_at' => now()->subSecond()]);
        $payment = $this->makePayment($booking, PaymentStatus::Processing);

        Artisan::call('bookings:expire');

        $this->assertSame(BookingStatus::PendingPayment, $booking->fresh()->status);
        $this->assertSame(PaymentStatus::Processing, $payment->fresh()->status);
        $slots = app(AvailabilityService::class)->getSlots($booking->space_id, $booking->start_time->toDateString());
        $this->assertNotEmpty(collect($slots)->where('available', false));
        $this->assertFalse(app(AvailabilityService::class)->isAvailable($booking->space_id, $booking->start_time, $booking->end_time));

        $output = new BufferedOutput;
        Artisan::call('bookings:expiry-review', [], $output);
        $report = $output->fetch();
        $this->assertStringContainsString((string) $booking->id, $report);
        $this->assertStringContainsString('payment_processing', $report);
    }

    public function test_unknown_checkout_without_session_id_holds_slot_and_cannot_start_another_checkout_after_deadline(): void
    {
        [$customer, $booking] = $this->makeBooking();
        $booking->update(['expires_at' => now()->addMinutes(10)]);
        $fake = $this->bindFakeCheckout();
        $fake->shouldFail = true;

        $this->actingAs($customer, 'web')
            ->post(route('spaces.bookings.checkout', $booking->id), ['checkout_request_key' => $this->checkoutRequestKey()])
            ->assertRedirect();

        $payment = Payment::query()->where('booking_id', $booking->id)->firstOrFail();
        $attempt = CheckoutAttempt::query()->where('payment_id', $payment->id)->firstOrFail();
        $this->assertSame(CheckoutAttemptStatus::Unknown, $attempt->status);
        $this->assertNull($attempt->stripe_session_id);
        // Exercise the unresolved attempt guard independently of payment processing.
        $payment->update(['status' => PaymentStatus::Pending]);
        $booking->update(['expires_at' => now()->subSecond()]);

        Artisan::call('bookings:expire');
        $this->assertSame(BookingStatus::PendingPayment, $booking->fresh()->status);
        $slots = app(AvailabilityService::class)->getSlots($booking->space_id, $booking->start_time->toDateString());
        $this->assertNotEmpty(collect($slots)->where('available', false));
        $this->assertFalse(app(AvailabilityService::class)->isAvailable($booking->space_id, $booking->start_time, $booking->end_time));

        $output = new BufferedOutput;
        Artisan::call('bookings:expiry-review', [], $output);
        $report = $output->fetch();
        $this->assertStringContainsString((string) $booking->id, $report);
        $this->assertStringContainsString('unknown', $report);
        $this->assertStringContainsString('checkout_attempt_unknown', $report);

        $this->actingAs($customer, 'web')
            ->post(route('spaces.bookings.checkout', $booking->id), ['checkout_request_key' => $this->checkoutRequestKey()])
            ->assertRedirect();
        $this->assertSame(1, $fake->created);
        $this->assertSame(CheckoutAttemptStatus::Unknown, $attempt->fresh()->status);
    }

    public function test_open_checkout_session_is_not_assumed_expired_when_booking_deadline_passes(): void
    {
        [$customer, $booking] = $this->makeBooking();
        $fake = $this->bindFakeCheckout();
        $this->actingAs($customer, 'web')
            ->post(route('spaces.bookings.checkout', $booking->id), ['checkout_request_key' => $this->checkoutRequestKey()])
            ->assertRedirect();
        $payment = Payment::query()->where('booking_id', $booking->id)->firstOrFail();
        $attempt = CheckoutAttempt::query()->where('payment_id', $payment->id)->firstOrFail();
        $this->assertSame(CheckoutAttemptStatus::Open, $attempt->status);
        $this->assertTrue($attempt->expires_at->isFuture());
        $booking->update(['expires_at' => now()->subSecond()]);

        Artisan::call('bookings:expire');

        $this->assertSame(BookingStatus::PendingPayment, $booking->fresh()->status);
        $this->assertSame(CheckoutAttemptStatus::Open, $attempt->fresh()->status);
        $this->assertSame(1, $fake->created);
        $this->assertSame([], $fake->expiredSessions);
        $this->assertFalse(app(AvailabilityService::class)->isAvailable($booking->space_id, $booking->start_time, $booking->end_time));
    }

    public function test_repeated_expiration_command_is_idempotent(): void
    {
        [, $booking] = $this->makeBooking();
        $booking->update(['expires_at' => now()->subSecond()]);

        Artisan::call('bookings:expire');
        Artisan::call('bookings:expire');

        $this->assertSame(BookingStatus::Expired, $booking->fresh()->status);
        $this->assertSame(['state' => 'skipped', 'reason' => null], app(PendingBookingExpiryService::class)->expireIfSafe((int) $booking->id));
    }

    public function test_expiration_racing_overlapping_booking_creation_does_not_leave_two_active_bookings(): void
    {
        if (! function_exists('proc_open')) {
            $this->markTestSkipped('Independent MySQL worker processes are unavailable.');
        }

        [$oldCustomer, $oldBooking] = $this->makeBooking();
        $oldBooking->update(['expires_at' => now()->subSecond()]);
        $newCustomer = $this->makeUser();
        $bookingId = (int) $oldBooking->id;
        $spaceId = (int) $oldBooking->space_id;
        $customerId = (int) $newCustomer->id;
        $start = $oldBooking->start_time->toDateTimeString();
        $end = $oldBooking->end_time->toDateTimeString();

        DB::connection('mysql')->commit();
        $this->transactionStarted = false;

        $workers = [];
        $connection = DB::connection('mysql');
        try {
            $workers[] = $this->startExpiryRaceWorker('expire', $bookingId, $spaceId, $customerId, $start, $end);
            $workers[] = $this->startExpiryRaceWorker('create', $bookingId, $spaceId, $customerId, $start, $end);
            foreach ($workers as $worker) {
                stream_set_timeout($worker['stderr'], 15);
                $this->assertSame('READY', trim((string) fgets($worker['stderr'])));
            }
            foreach ($workers as $worker) {
                fwrite($worker['stdin'], "GO\n");
                fflush($worker['stdin']);
            }

            $results = [];
            foreach ($workers as $worker) {
                stream_set_timeout($worker['stdout'], 20);
                $results[] = trim((string) stream_get_contents($worker['stdout']));
                $error = stream_get_contents($worker['stderr']);
                $exit = proc_close($worker['process']);
                $this->assertSame(0, $exit, 'Independent worker failed: '.$error);
            }

            $this->assertContains('EXPIRED', $results);
            $this->assertTrue(in_array('CREATED', $results, true) || in_array('BLOCKED', $results, true));
            $active = $connection->table('bookings')
                ->where('space_id', $spaceId)
                ->where('start_time', '<', $end)
                ->where('end_time', '>', $start)
                ->whereIn('status', [
                    BookingStatus::PendingPayment->value,
                    BookingStatus::PendingStaffApproval->value,
                    BookingStatus::Confirmed->value,
                ])
                ->count();
            $this->assertLessThanOrEqual(1, $active);
        } finally {
            foreach ($workers as $worker) {
                foreach (['stdin', 'stdout', 'stderr'] as $pipe) {
                    if (isset($worker[$pipe]) && is_resource($worker[$pipe])) {
                        fclose($worker[$pipe]);
                    }
                }
                if (isset($worker['process']) && is_resource($worker['process'])) {
                    $status = proc_get_status($worker['process']);
                    if ($status['running']) {
                        proc_terminate($worker['process']);
                    }
                }
            }

            $connection->beginTransaction();
            $ids = $connection->table('bookings')->where('space_id', $spaceId)->pluck('id');
            $paymentIds = $connection->table('payments')->whereIn('booking_id', $ids)->pluck('id');
            $connection->table('payment_transactions')->whereIn('payment_id', $paymentIds)->delete();
            $connection->table('checkout_attempts')->whereIn('payment_id', $paymentIds)->delete();
            $connection->table('refund_operations')->whereIn('payment_id', $paymentIds)->delete();
            $connection->table('payments')->whereIn('id', $paymentIds)->delete();
            $connection->table('bookings')->whereIn('id', $ids)->delete();
            $connection->table('spaces')->where('id', $spaceId)->delete();
            $connection->table('users')->whereIn('id', [$oldCustomer->id, $newCustomer->id])->delete();
            $connection->commit();
        }
    }

    public function test_expired_booking_payment_webhook_races_new_booking_without_double_reserving_the_slot(): void
    {
        if (! function_exists('proc_open')) {
            $this->markTestSkipped('Independent MySQL worker processes are unavailable.');
        }

        [$oldCustomer, $oldBooking] = $this->makeBooking(BookingStatus::Expired);
        $start = now()->addDays(3)->setTime(10, 0, 0);
        $end = $start->copy()->addHour();
        $sessionId = 'cs_race_late_'.$oldBooking->id;
        $payment = $this->makePayment($oldBooking, PaymentStatus::Processing);
        $expiry = now()->subSeconds(30);
        $oldBooking->update([
            'start_time' => $start,
            'end_time' => $end,
            'expires_at' => $expiry,
        ]);
        $payment->update(['provider_reference' => $sessionId]);
        $newCustomer = $this->makeUser();
        $bookingId = (int) $oldBooking->id;
        $paymentId = (int) $payment->id;
        $spaceId = (int) $oldBooking->space_id;
        $eventId = 'evt_race_late_'.$oldBooking->id;
        $eventCreated = $expiry->copy()->subSeconds(10)->timestamp;

        DB::connection('mysql')->commit();
        $this->transactionStarted = false;
        $connection = DB::connection('mysql');
        $workers = [];

        try {
            $workers[] = $this->startExpiredPaymentWebhookWorker($bookingId, $paymentId, $eventId, $sessionId, $eventCreated);
            $workers[] = $this->startExpiryRaceWorker('create', $bookingId, $spaceId, (int) $newCustomer->id, $start->toDateTimeString(), $end->toDateTimeString());
            foreach ($workers as $worker) {
                stream_set_timeout($worker['stderr'], 15);
                $this->assertSame('READY', trim((string) fgets($worker['stderr'])));
            }
            foreach ($workers as $worker) {
                fwrite($worker['stdin'], "GO\n");
                fflush($worker['stdin']);
            }

            foreach ($workers as $worker) {
                stream_set_timeout($worker['stdout'], 20);
                $output = trim((string) stream_get_contents($worker['stdout']));
                $error = stream_get_contents($worker['stderr']);
                $this->assertContains($output, ['WEBHOOK_OK', 'CREATED']);
                $this->assertSame(0, proc_close($worker['process']), 'Independent worker failed: '.$error);
            }

            $this->assertSame(BookingStatus::Expired->value, $connection->table('bookings')->where('id', $bookingId)->value('status'));
            $this->assertSame(PaymentStatus::Paid->value, $connection->table('payments')->where('id', $paymentId)->value('status'));
            $this->assertSame(1, $connection->table('refund_operations')->where('payment_id', $paymentId)->count());
            $this->assertSame(1, $connection->table('bookings')->where('space_id', $spaceId)->where('start_time', '<', $end->toDateTimeString())->where('end_time', '>', $start->toDateTimeString())->whereIn('status', [
                BookingStatus::PendingPayment->value,
                BookingStatus::PendingStaffApproval->value,
                BookingStatus::Confirmed->value,
            ])->count());
        } finally {
            foreach ($workers as $worker) {
                foreach (['stdin', 'stdout', 'stderr'] as $pipe) {
                    if (isset($worker[$pipe]) && is_resource($worker[$pipe])) {
                        fclose($worker[$pipe]);
                    }
                }
                if (isset($worker['process']) && is_resource($worker['process'])) {
                    $status = proc_get_status($worker['process']);
                    if ($status['running']) {
                        proc_terminate($worker['process']);
                    }
                }
            }

            $connection->beginTransaction();
            $bookingIds = $connection->table('bookings')->where('space_id', $spaceId)->pluck('id');
            $paymentIds = $connection->table('payments')->whereIn('booking_id', $bookingIds)->pluck('id');
            $connection->table('webhook_logs')->where('event_id', $eventId)->delete();
            $connection->table('payment_transactions')->whereIn('payment_id', $paymentIds)->delete();
            $connection->table('checkout_attempts')->whereIn('payment_id', $paymentIds)->delete();
            $connection->table('refund_operations')->whereIn('payment_id', $paymentIds)->delete();
            $connection->table('payments')->whereIn('id', $paymentIds)->delete();
            $connection->table('bookings')->whereIn('id', $bookingIds)->delete();
            $connection->table('spaces')->where('id', $spaceId)->delete();
            $connection->table('users')->whereIn('id', [$oldCustomer->id, $newCustomer->id])->delete();
            $connection->commit();
        }
    }

    public function test_customer_cannot_reconcile_another_customers_checkout_attempt(): void
    {
        [$owner, $booking] = $this->makeBooking();
        $fake = $this->bindFakeCheckout();
        $fake->shouldFail = true;
        $this->actingAs($owner, 'web')->post(route('spaces.bookings.checkout', $booking->id), ['checkout_request_key' => $this->checkoutRequestKey()]);
        $other = $this->makeUser();

        $this->flushSession();
        $this->actingAs($other, 'web')
            ->post(route('spaces.bookings.check-payment-status', $booking->id))
            ->assertNotFound();

        $this->assertSame(1, $fake->created);
        $this->assertSame(0, $fake->searched);
    }

    public function test_mismatched_session_data_stays_unresolved_and_is_never_resumed(): void
    {
        [$customer, $booking] = $this->makeBooking();
        $fake = $this->bindFakeCheckout();
        $fake->shouldFail = true;
        $this->actingAs($customer, 'web')->post(route('spaces.bookings.checkout', $booking->id), ['checkout_request_key' => $this->checkoutRequestKey()]);
        $payment = Payment::query()->where('booking_id', $booking->id)->firstOrFail();
        $attempt = CheckoutAttempt::query()->where('payment_id', $payment->id)->firstOrFail();
        $badSession = $this->sessionForAttempt($attempt, $payment, $booking);
        $badSession->metadata->booking_id = 'different-booking';
        $fake->sessionsByAttempt = [$badSession];

        $this->post(route('spaces.bookings.check-payment-status', $booking->id))
            ->assertRedirect(route('spaces.bookings.confirmation', $booking->id));

        $this->assertSame(1, $fake->created);
        $this->assertSame(CheckoutAttemptStatus::Unknown, $attempt->fresh()->status);
        $this->assertSame('session_data_mismatch', $attempt->fresh()->last_error_code);
        $this->assertNull($attempt->fresh()->stripe_session_id);
        $this->assertSame('checkout-payment-'.$payment->id, $attempt->fresh()->active_key);
    }

    public function test_complete_session_never_resumes_checkout_or_confirms_without_webhook(): void
    {
        [$customer, $booking] = $this->makeBooking();
        $fake = $this->bindFakeCheckout();
        $fake->shouldFail = true;
        $this->actingAs($customer, 'web')->post(route('spaces.bookings.checkout', $booking->id), ['checkout_request_key' => $this->checkoutRequestKey()]);
        $payment = Payment::query()->where('booking_id', $booking->id)->firstOrFail();
        $attempt = CheckoutAttempt::query()->where('payment_id', $payment->id)->firstOrFail();
        $complete = $this->sessionForAttempt($attempt, $payment, $booking);
        $complete->status = 'complete';
        $complete->payment_status = 'unpaid';
        $complete->url = null;
        $fake->sessionsByAttempt = [$complete];

        $this->post(route('spaces.bookings.check-payment-status', $booking->id))
            ->assertRedirect(route('spaces.bookings.confirmation', $booking->id));
        $this->assertSame(1, $fake->created);
        $this->assertSame(CheckoutAttemptStatus::Complete, $attempt->fresh()->status);
        $this->assertSame(PaymentStatus::Processing, $payment->fresh()->status);
        $this->assertSame(BookingStatus::PendingPayment, $booking->fresh()->status);
        $this->get(route('spaces.bookings.confirmation', $booking->id))
            ->assertOk()->assertSee('ننتظر Webhook موثوقًا')->assertDontSee(route('spaces.bookings.checkout', $booking->id));
    }

    public function test_refunded_payment_is_not_reported_as_completed_checkout_or_reconciled(): void
    {
        [$customer, $booking] = $this->makeBooking();
        $payment = $this->makePayment($booking, PaymentStatus::Refunded);
        $fake = $this->bindFakeCheckout();

        $result = app(StripeCheckoutService::class)->reconcileCheckoutAttempt($booking);
        $this->assertSame('ineligible', $result['state']);

        $this->actingAs($customer, 'web')
            ->post(route('spaces.bookings.check-payment-status', $booking->id))
            ->assertRedirect(route('spaces.bookings.confirmation', $booking->id))
            ->assertSessionHas('payment_notice', 'حالة الدفع الحالية لا تسمح باستكمال Checkout. لم نفتح جلسة دفع جديدة.');

        $this->assertSame(0, $fake->searched);
        $this->assertSame(0, $fake->created);
        $this->assertSame(PaymentStatus::Refunded, $payment->fresh()->status);
        $this->assertSame(BookingStatus::PendingPayment, $booking->fresh()->status);
    }

    public function test_interleaved_reconciliation_requests_preserve_one_attempt_and_do_not_submit_checkout(): void
    {
        [$customer, $booking] = $this->makeBooking();
        $fake = $this->bindFakeCheckout();
        $fake->shouldFail = true;
        $this->actingAs($customer, 'web')->post(route('spaces.bookings.checkout', $booking->id), ['checkout_request_key' => $this->checkoutRequestKey()]);
        $payment = Payment::query()->where('booking_id', $booking->id)->firstOrFail();
        $attempt = CheckoutAttempt::query()->where('payment_id', $payment->id)->firstOrFail();
        $fake->sessionsByAttempt = [$this->sessionForAttempt($attempt, $payment, $booking)];
        $fake->retrievedSession = $fake->sessionsByAttempt[0];
        $fake->onSearch = function () use ($booking): void {
            $nested = app(StripeCheckoutService::class)->reconcileCheckoutAttempt($booking->fresh());
            $this->assertSame('checkout_ready', $nested['state']);
        };

        $this->post(route('spaces.bookings.check-payment-status', $booking->id))->assertRedirect('https://checkout.stripe.test/recovered-session');

        $this->assertSame(1, $fake->created);
        $this->assertSame(2, $fake->searched);
        $this->assertSame(0, $fake->retrieved);
        $this->assertSame(1, CheckoutAttempt::query()->where('payment_id', $payment->id)->count());
        $this->assertSame(1, CheckoutAttempt::query()->where('payment_id', $payment->id)->whereNotNull('active_key')->count());
    }

    private function sessionForAttempt(CheckoutAttempt $attempt, Payment $payment, Booking $booking): object
    {
        return (object) [
            'id' => 'cs_test_recovered', 'url' => 'https://checkout.stripe.test/recovered-session',
            'status' => 'open', 'payment_status' => 'unpaid', 'mode' => 'payment', 'livemode' => false,
            'amount_total' => (int) ((float) $payment->amount * 100), 'currency' => strtolower($payment->currency),
            'payment_intent' => null, 'expires_at' => now()->addMinutes(30)->timestamp,
            'metadata' => (object) ['booking_id' => (string) $booking->id, 'payment_id' => (string) $payment->id, 'checkout_attempt_id' => $attempt->uuid],
        ];
    }

    public function test_return_from_stripe_does_not_confirm_payment_without_webhook(): void
    {
        [$customer, $booking] = $this->makeBooking();
        $payment = $this->makePayment($booking, PaymentStatus::Pending);

        $this->actingAs($customer, 'web')
            ->get(route('spaces.bookings.payment-success', $booking->id).'?session_id=cs_unverified')
            ->assertOk()
            ->assertSee('العودة من Stripe لا تؤكد الدفع');

        $this->assertSame(PaymentStatus::Pending, $payment->fresh()->status);
        $this->assertSame(BookingStatus::PendingPayment, $booking->fresh()->status);
    }

    public function test_stripe_return_shows_success_only_when_payment_is_recorded_as_paid(): void
    {
        [$customer, $booking] = $this->makeBooking();
        $booking->update(['status' => BookingStatus::PendingStaffApproval]);
        $payment = $this->makePayment($booking, PaymentStatus::Paid);

        $this->actingAs($customer, 'web')
            ->get(route('spaces.bookings.payment-success', $booking->id).'?session_id=cs_returned')
            ->assertOk()
            ->assertSee('تم الدفع بنجاح، وحجزك بانتظار موافقة الموظف')
            ->assertDontSee('ننتظر Webhook موثوقًا لتحديث حالة الدفع');

        $this->assertSame(PaymentStatus::Paid, $payment->fresh()->status);
        $this->assertSame(BookingStatus::PendingStaffApproval, $booking->fresh()->status);
    }

    public function test_cancel_return_does_not_change_booking_or_payment_state(): void
    {
        [$customer, $booking] = $this->makeBooking();
        $payment = $this->makePayment($booking, PaymentStatus::Pending);

        $this->actingAs($customer, 'web')
            ->get(route('spaces.bookings.payment-cancelled', $booking->id))
            ->assertRedirect(route('spaces.bookings.confirmation', $booking->id));

        $this->assertSame(PaymentStatus::Pending, $payment->fresh()->status);
        $this->assertSame(BookingStatus::PendingPayment, $booking->fresh()->status);
    }

    public function test_expired_unpaid_session_creates_a_new_attempt_with_a_new_stripe_key(): void
    {
        [$customer, $booking] = $this->makeBooking();
        $fake = $this->bindFakeCheckout();
        $firstKey = $this->checkoutRequestKey();
        $secondKey = $this->checkoutRequestKey();

        $this->actingAs($customer, 'web')
            ->post(route('spaces.bookings.checkout', $booking->id), ['checkout_request_key' => $firstKey])
            ->assertRedirect('https://checkout.stripe.test/session-test-1');

        $firstAttempt = $this->attemptsForBooking($booking)->firstOrFail();
        $fake->retrievedSession = $fake->createdSessions[0];
        $fake->retrievedSession->status = 'expired';
        $fake->retrievedSession->url = null;

        $this->post(route('spaces.bookings.checkout', $booking->id), ['checkout_request_key' => $secondKey])
            ->assertRedirect('https://checkout.stripe.test/session-test-2');

        $attempts = $this->attemptsForBooking($booking)->orderBy('id')->get();
        $this->assertCount(2, $attempts);
        $this->assertSame(CheckoutAttemptStatus::Expired, $attempts[0]->status);
        $this->assertSame(CheckoutAttemptStatus::Open, $attempts[1]->status);
        $this->assertNotSame($firstAttempt->stripe_idempotency_key, $attempts[1]->stripe_idempotency_key);
        $this->assertNotSame($fake->idempotencyKeys[0], $fake->idempotencyKeys[1]);
        $this->assertSame(2, $fake->created);
        $this->assertSame(1, $fake->retrieved);
        $this->assertSame(PaymentStatus::Pending, Payment::query()->where('booking_id', $booking->id)->value('status'));
        $this->assertSame(BookingStatus::PendingPayment, $booking->fresh()->status);
    }

    public function test_completed_paid_or_unpaid_session_is_not_replaced(): void
    {
        $fake = $this->bindFakeCheckout();
        $expectedCreations = 0;
        foreach ([['paid', 'pi_complete_paid'], ['unpaid', null]] as [$stripePaymentStatus, $intent]) {
            [$customer, $booking] = $this->makeBooking();
            $fake->retrievedSession = null;
            $key = $this->checkoutRequestKey();

            $this->flushSession();
            $this->actingAs($customer, 'web')
                ->post(route('spaces.bookings.checkout', $booking->id), ['checkout_request_key' => $key])
                ->assertRedirect();

            $fake->retrievedSession = clone $fake->createdSessions[array_key_last($fake->createdSessions)];
            $fake->retrievedSession->status = 'complete';
            $fake->retrievedSession->payment_status = $stripePaymentStatus;
            $fake->retrievedSession->payment_intent = $intent;

            $this->actingAs($customer, 'web');
            $response = $this->post(route('spaces.bookings.checkout', $booking->id), ['checkout_request_key' => $this->checkoutRequestKey()]);
            $response->assertRedirect(route('spaces.bookings.confirmation', $booking->id));
            $this->assertSame(++$expectedCreations, $fake->created);
            $this->assertSame(CheckoutAttemptStatus::Complete, CheckoutAttempt::query()->where('payment_id', Payment::query()->where('booking_id', $booking->id)->value('id'))->value('status'));
            $this->assertNotSame(PaymentStatus::Paid, Payment::query()->where('booking_id', $booking->id)->value('status'));
            $this->assertSame(BookingStatus::PendingPayment, $booking->fresh()->status);
        }
    }

    public function test_same_request_key_cannot_be_reused_after_payment_data_changes(): void
    {
        [$customer, $booking] = $this->makeBooking();
        $fake = $this->bindFakeCheckout();
        $key = $this->checkoutRequestKey();

        $this->actingAs($customer, 'web')
            ->post(route('spaces.bookings.checkout', $booking->id), ['checkout_request_key' => $key])
            ->assertRedirect();

        $booking->update(['total_amount' => 49.00]);
        Payment::query()->where('booking_id', $booking->id)->update(['amount' => 49.00]);
        $this->expectException(\DomainException::class);
        app(StripeCheckoutService::class)->createCheckoutSession($booking->fresh(), $key);
    }

    public function test_legacy_expired_session_is_recorded_then_replaced_only_after_confirmation(): void
    {
        [$customer, $booking] = $this->makeBooking();
        $payment = $this->makePayment($booking, PaymentStatus::Pending);
        $payment->update(['provider_reference' => 'cs_test_legacy_expired']);
        $fake = $this->bindFakeCheckout();
        $fake->retrievedSession = (object) [
            'id' => 'cs_test_legacy_expired',
            'url' => null,
            'status' => 'expired',
            'payment_status' => 'unpaid',
            'mode' => 'payment',
            'livemode' => false,
            'amount_total' => 4800,
            'currency' => 'usd',
            'payment_intent' => null,
            'expires_at' => now()->subHour()->timestamp,
            'metadata' => (object) ['booking_id' => (string) $booking->id, 'payment_id' => (string) $payment->id],
        ];

        $this->actingAs($customer, 'web')
            ->post(route('spaces.bookings.checkout', $booking->id), ['checkout_request_key' => $this->checkoutRequestKey()])
            ->assertRedirect('https://checkout.stripe.test/session-test-1');

        $attempts = CheckoutAttempt::query()->where('payment_id', $payment->id)->orderBy('id')->get();
        $this->assertCount(2, $attempts);
        $this->assertTrue($attempts[0]->is_legacy);
        $this->assertSame(CheckoutAttemptStatus::Expired, $attempts[0]->status);
        $this->assertSame(CheckoutAttemptStatus::Open, $attempts[1]->status);
        $this->assertSame('cs_test_checkout_1', $payment->fresh()->provider_reference);
        $this->assertSame(1, $fake->created);
        $this->assertSame(1, $fake->retrieved);
    }

    public function test_unmatched_or_unresolved_session_stays_unknown_and_holds_payment_slot(): void
    {
        [$customer, $booking] = $this->makeBooking();
        $fake = $this->bindFakeCheckout();
        $initialKey = $this->checkoutRequestKey();

        $this->actingAs($customer, 'web')
            ->post(route('spaces.bookings.checkout', $booking->id), ['checkout_request_key' => $initialKey])
            ->assertRedirect();

        $fake->retrievedSession = clone $fake->createdSessions[0];
        $fake->retrievedSession->metadata->booking_id = '999999';
        $response = $this->post(route('spaces.bookings.checkout', $booking->id), ['checkout_request_key' => $this->checkoutRequestKey()]);
        $response->assertRedirect(route('spaces.bookings.confirmation', $booking->id));

        $attempt = CheckoutAttempt::query()->where('payment_id', Payment::query()->where('booking_id', $booking->id)->value('id'))->firstOrFail();
        $this->assertSame(CheckoutAttemptStatus::Unknown, $attempt->status);
        $this->assertNotNull($attempt->active_key);
        $this->assertSame(1, $fake->created);
        $this->assertSame(PaymentStatus::Processing, Payment::query()->where('booking_id', $booking->id)->value('status'));
    }

    public function test_api_checkout_requires_a_stable_idempotency_key(): void
    {
        [$customer, $booking] = $this->makeBooking();
        $fake = $this->bindFakeCheckout();

        $this->actingAs($customer, 'sanctum')
            ->postJson('/api/v1/customer/payments/checkout', ['booking_id' => $booking->id])
            ->assertUnprocessable()
            ->assertJsonPath('success', false);

        $this->assertSame(0, $fake->created);
        $this->assertSame(0, Payment::query()->where('booking_id', $booking->id)->count());
    }

    public function test_api_checkout_uses_the_provided_idempotency_key(): void
    {
        [$customer, $booking] = $this->makeBooking();
        $fake = $this->bindFakeCheckout();

        $this->actingAs($customer, 'sanctum')
            ->withHeader('Idempotency-Key', $this->checkoutRequestKey())
            ->postJson('/api/v1/customer/payments/checkout', ['booking_id' => $booking->id])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('url', 'https://checkout.stripe.test/session-test-1');

        $this->assertSame(1, $fake->created);
        $this->assertSame(1, CheckoutAttempt::query()->where('payment_id', Payment::query()->where('booking_id', $booking->id)->value('id'))->count());
    }

    public function test_payment_webhook_on_independent_mysql_connection_wins_during_checkout_response(): void
    {
        [$customer, $booking] = $this->makeBooking();
        $fake = $this->bindFakeCheckout();
        $eventId = 'evt_checkout_race_'.$booking->id;
        $this->flushSession();

        DB::connection('mysql')->commit();
        $this->transactionStarted = false;
        config(['database.connections.mysql_webhook' => config('database.connections.mysql')]);
        DB::purge('mysql_webhook');
        $this->assertSame('room_booking_refund_test', DB::connection('mysql_webhook')->selectOne('SELECT DATABASE() AS db')->db);

        $fake->onCreate = function (object $session, Booking $booking, Payment $payment, CheckoutAttempt $attempt) use ($eventId): void {
            $event = (object) [
                'id' => $eventId,
                'type' => 'checkout.session.completed',
                'created' => now()->timestamp,
                'data' => (object) ['object' => (object) [
                    'id' => $session->id,
                    'mode' => 'payment',
                    'payment_status' => 'paid',
                    'payment_intent' => 'pi_race_'.$payment->id,
                    'amount_total' => $session->amount_total,
                    'currency' => $session->currency,
                    'metadata' => (object) [
                        'booking_id' => (string) $booking->id,
                        'payment_id' => (string) $payment->id,
                        'checkout_attempt_id' => $attempt->uuid,
                    ],
                ]],
            ];

            DB::setDefaultConnection('mysql_webhook');
            try {
                $response = app(StripeWebhookService::class)->processEvent($event);
                $this->assertSame(200, $response->getStatusCode());
            } finally {
                DB::setDefaultConnection('mysql');
            }
        };

        try {
            app(StripeCheckoutService::class)->createCheckoutSession($booking, $this->checkoutRequestKey());

            $payment = Payment::query()->where('booking_id', $booking->id)->firstOrFail();
            $attempt = CheckoutAttempt::query()->where('payment_id', $payment->id)->firstOrFail();
            $this->assertSame(BookingStatus::PendingStaffApproval, $booking->fresh()->status);
            $this->assertSame(PaymentStatus::Paid, $payment->status);
            $this->assertSame(CheckoutAttemptStatus::Succeeded, $attempt->status);
            $this->assertSame(1, PaymentTransaction::query()->where('payment_id', $payment->id)->where('type', 'payment')->count());
            $this->assertSame(1, DB::table('webhook_logs')->where('event_id', $eventId)->whereNotNull('processed_at')->count());
        } finally {
            DB::setDefaultConnection('mysql');
            $connection = DB::connection('mysql');
            $paymentId = $connection->table('payments')->where('booking_id', $booking->id)->value('id');
            $connection->table('webhook_logs')->where('event_id', $eventId)->delete();
            if ($paymentId) {
                $connection->table('payment_transactions')->where('payment_id', $paymentId)->delete();
                $connection->table('checkout_attempts')->where('payment_id', $paymentId)->delete();
                $connection->table('refund_operations')->where('payment_id', $paymentId)->delete();
                $connection->table('payments')->where('id', $paymentId)->delete();
            }
            $connection->table('bookings')->where('id', $booking->id)->delete();
            $connection->table('spaces')->where('id', $booking->space_id)->delete();
            $connection->table('users')->where('id', $customer->id)->delete();
            DB::disconnect('mysql_webhook');
        }
    }

    public function test_cancellation_on_independent_mysql_connection_during_checkout_withholds_payable_url(): void
    {
        [$customer, $booking] = $this->makeBooking();
        $fake = $this->bindFakeCheckout();
        DB::connection('mysql')->commit();
        $this->transactionStarted = false;
        config(['database.connections.mysql_cancel' => config('database.connections.mysql')]);
        DB::purge('mysql_cancel');
        $this->assertSame('room_booking_refund_test', DB::connection('mysql_cancel')->selectOne('SELECT DATABASE() AS db')->db);

        $fake->onCreate = function (object $session, Booking $providerBooking, Payment $payment, CheckoutAttempt $attempt) use ($customer): void {
            DB::setDefaultConnection('mysql_cancel');
            try {
                $cancelled = app(\App\Services\BookingService::class)->cancelBooking($customer, $providerBooking->id);
                $this->assertSame(BookingStatus::Cancelled, $cancelled->status);
            } finally {
                DB::setDefaultConnection('mysql');
            }
        };

        try {
            $result = app(StripeCheckoutService::class)->createCheckoutSession($booking, $this->checkoutRequestKey());

            $this->assertNull($result['url']);
            $this->assertSame(BookingStatus::Cancelled, $booking->fresh()->status);
            $this->assertNotSame(PaymentStatus::Paid, $result['payment']->fresh()->status);
            $this->assertSame(1, CheckoutAttempt::query()->where('payment_id', $result['payment']->id)->count());
        } finally {
            DB::setDefaultConnection('mysql');
            $connection = DB::connection('mysql');
            $paymentId = $connection->table('payments')->where('booking_id', $booking->id)->value('id');
            if ($paymentId) {
                $connection->table('payment_transactions')->where('payment_id', $paymentId)->delete();
                $connection->table('checkout_attempts')->where('payment_id', $paymentId)->delete();
                $connection->table('refund_operations')->where('payment_id', $paymentId)->delete();
                $connection->table('payments')->where('id', $paymentId)->delete();
            }
            $connection->table('bookings')->where('id', $booking->id)->delete();
            $connection->table('spaces')->where('id', $booking->space_id)->delete();
            $connection->table('users')->where('id', $customer->id)->delete();
            DB::disconnect('mysql_cancel');
        }
    }

    public function test_two_independent_mysql_connections_share_one_concurrent_checkout_attempt(): void
    {
        if (! function_exists('proc_open')) {
            $this->fail('proc_open is unavailable; concurrent Checkout creation cannot be verified.');
        }

        [$customer, $booking] = $this->makeBooking();
        $payment = $this->makePayment($booking, PaymentStatus::Pending);
        $bookingId = (int) $booking->id;
        $paymentId = (int) $payment->id;
        $customerId = (int) $customer->id;
        $requestKey = $this->checkoutRequestKey();

        DB::connection('mysql')->commit();
        $this->transactionStarted = false;

        $workers = [];
        $connection = DB::connection('mysql');
        try {
            $workers[] = $this->startCheckoutWorker($bookingId, $requestKey);
            $workers[] = $this->startCheckoutWorker($bookingId, $requestKey);

            foreach ($workers as $worker) {
                stream_set_timeout($worker['stderr'], 15);
                $this->assertSame('READY', trim((string) fgets($worker['stderr'])));
            }
            foreach ($workers as $worker) {
                fwrite($worker['stdin'], "GO\n");
                fflush($worker['stdin']);
            }

            $results = [];
            foreach ($workers as $worker) {
                stream_set_timeout($worker['stdout'], 20);
                $output = stream_get_contents($worker['stdout']);
                $error = stream_get_contents($worker['stderr']);
                $exit = proc_close($worker['process']);
                $this->assertSame(0, $exit, 'Worker failed: '.$error);
                preg_match('/RESULT\|([^|]+)\|([^|]+)\|([^\r\n]+)/', $output, $matches);
                $this->assertCount(4, $matches, 'Worker did not return a complete checkout result.');
                $results[] = [$matches[1], $matches[2], $matches[3]];
            }

            $this->assertSame($results[0][0], $results[1][0], 'Both requests must share one Stripe idempotency key.');
            $this->assertSame($results[0][1], $results[1][1], 'Both requests must resolve to the same Checkout Session.');
            $this->assertContains($results[0][2], ['open', 'creating']);
            $this->assertContains($results[1][2], ['open', 'creating']);
            $this->assertSame(CheckoutAttemptStatus::Open->value, $connection->table('checkout_attempts')->where('payment_id', $paymentId)->value('status'));
            $this->assertSame(1, $connection->table('checkout_attempts')->where('payment_id', $paymentId)->count());
            $this->assertSame(1, $connection->table('checkout_attempts')->where('payment_id', $paymentId)->whereNotNull('active_key')->count());
        } finally {
            foreach ($workers as $worker) {
                foreach (['stdin', 'stdout', 'stderr'] as $pipe) {
                    if (isset($worker[$pipe]) && is_resource($worker[$pipe])) {
                        fclose($worker[$pipe]);
                    }
                }
                if (isset($worker['process']) && is_resource($worker['process'])) {
                    $status = proc_get_status($worker['process']);
                    if ($status['running']) {
                        proc_terminate($worker['process']);
                    }
                }
            }

            $connection->beginTransaction();
            $connection->table('payment_transactions')->where('payment_id', $paymentId)->delete();
            $connection->table('checkout_attempts')->where('payment_id', $paymentId)->delete();
            $connection->table('payments')->where('id', $paymentId)->delete();
            $spaceId = $connection->table('bookings')->where('id', $bookingId)->value('space_id');
            $connection->table('bookings')->where('id', $bookingId)->delete();
            $connection->table('spaces')->where('id', $spaceId)->delete();
            $connection->table('users')->where('id', $customerId)->delete();
            $connection->commit();
        }
    }

    public function test_webhook_from_a_previous_attempt_is_matched_even_when_payment_reference_is_newer(): void
    {
        [$customer, $booking] = $this->makeBooking();
        $fake = $this->bindFakeCheckout();
        $firstKey = $this->checkoutRequestKey();

        $this->actingAs($customer, 'web')
            ->post(route('spaces.bookings.checkout', $booking->id), ['checkout_request_key' => $firstKey])
            ->assertRedirect();
        $payment = Payment::query()->where('booking_id', $booking->id)->firstOrFail();
        $oldAttempt = CheckoutAttempt::query()->where('payment_id', $payment->id)->firstOrFail();
        $oldSession = clone $fake->createdSessions[0];
        $oldSession->status = 'expired';
        $oldSession->url = null;
        $fake->retrievedSession = $oldSession;

        $this->post(route('spaces.bookings.checkout', $booking->id), ['checkout_request_key' => $this->checkoutRequestKey()])
            ->assertRedirect();
        $newSessionId = $payment->fresh()->provider_reference;
        $this->assertNotSame($oldSession->id, $newSessionId);

        $oldSession->status = 'complete';
        $oldSession->payment_status = 'paid';
        $oldSession->payment_intent = 'pi_old_attempt_paid';
        $event = (object) [
            'id' => 'evt_previous_checkout_attempt_'.$payment->id,
            'type' => 'checkout.session.completed',
            'created' => now()->timestamp,
            'data' => (object) ['object' => $oldSession],
        ];

        $response = app(StripeWebhookService::class)->processEvent($event, []);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(PaymentStatus::Paid, $payment->fresh()->status);
        $this->assertSame('pi_old_attempt_paid', $payment->fresh()->payment_intent_id);
        $this->assertSame($oldSession->id, $payment->fresh()->provider_reference);
        $this->assertSame(BookingStatus::PendingStaffApproval, $booking->fresh()->status);
        $this->assertSame(CheckoutAttemptStatus::Succeeded, $oldAttempt->fresh()->status);
        $this->assertSame(1, PaymentTransaction::query()->where('stripe_event_id', $event->id)->count());
    }

    public function test_payment_completed_before_deadline_is_accepted_even_when_webhook_arrives_later(): void
    {
        [, $booking] = $this->makeBooking();
        $booking->update(['expires_at' => now()->subSeconds(20)]);
        $payment = $this->makePayment($booking, PaymentStatus::Processing);
        $event = $this->successfulCheckoutEvent($booking, $payment, 'evt_before_deadline_late_webhook', now()->subSeconds(25));
        $receivedAt = now();

        $response = app(StripeWebhookService::class)->processEvent($event, [], $receivedAt);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(BookingStatus::PendingStaffApproval, $booking->fresh()->status);
        $this->assertSame(PaymentStatus::Paid, $payment->fresh()->status);
        $this->assertSame(0, RefundOperation::query()->where('payment_id', $payment->id)->count());
        $this->assertSame('provider_success_event_before_or_at_expiry', data_get(
            PaymentTransaction::query()->where('payment_id', $payment->id)->firstOrFail()->meta,
            'stripe_success_timing.classification',
        ));
    }

    public function test_checkout_webhook_uses_overlap_current_read_before_locking_payment(): void
    {
        [, $booking] = $this->makeBooking();
        $payment = $this->makePayment($booking, PaymentStatus::Processing);
        $event = $this->successfulCheckoutEvent($booking, $payment, 'evt_current_read_order_'.$payment->id, now());
        $queries = [];
        DB::listen(function ($query) use (&$queries): void {
            $queries[] = strtolower($query->sql);
        });

        $response = app(StripeWebhookService::class)->processEvent($event, [], now());

        $overlapReadIndex = null;
        $paymentLockIndex = null;
        foreach ($queries as $index => $sql) {
            if ($overlapReadIndex === null
                && str_contains($sql, 'from `bookings`')
                && str_contains($sql, '`space_id`')
                && str_contains($sql, '`start_time`')
                && str_contains($sql, 'for update')) {
                $overlapReadIndex = $index;
            }
            if ($paymentLockIndex === null
                && str_contains($sql, 'from `payments`')
                && str_contains($sql, 'for update')) {
                $paymentLockIndex = $index;
            }
        }

        $this->assertSame(200, $response->getStatusCode());
        $this->assertNotNull($overlapReadIndex, 'Expected the webhook conflict check to issue a locked current read.');
        $this->assertNotNull($paymentLockIndex, 'Expected the webhook to lock its Payment row.');
        $this->assertLessThan($paymentLockIndex, $overlapReadIndex, 'Overlap Booking rows must be read/locked before Payment.');
        $this->assertSame(BookingStatus::PendingStaffApproval, $booking->fresh()->status);
        $this->assertSame(PaymentStatus::Paid, $payment->fresh()->status);
    }

    public function test_payment_completed_after_deadline_expires_pending_booking_and_reserves_one_refund(): void
    {
        [, $booking] = $this->makeBooking();
        $booking->update(['expires_at' => now()->subMinute()]);
        $payment = $this->makePayment($booking, PaymentStatus::Processing);
        $event = $this->successfulCheckoutEvent($booking, $payment, 'evt_after_deadline_pending', now()->subSeconds(30));

        $response = app(StripeWebhookService::class)->processEvent($event, [], now());
        $operation = RefundOperation::query()->where('payment_id', $payment->id)->firstOrFail();

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(BookingStatus::Expired, $booking->fresh()->status);
        $this->assertSame(PaymentStatus::Paid, $payment->fresh()->status);
        $this->assertSame(RefundOperationSource::LatePaymentExpired, $operation->source);
        $this->assertSame(RefundOperationStatus::Requested, $operation->status);
        $this->assertNotNull($operation->recovery_eligible_at);
        $this->assertNull($operation->submission_started_at);
        $this->assertSame(1, PaymentTransaction::query()->where('payment_id', $payment->id)->where('type', 'payment')->count());
    }

    public function test_payment_for_already_expired_booking_is_not_reactivated_and_refund_outcome_keeps_it_expired(): void
    {
        [, $booking] = $this->makeBooking(BookingStatus::Expired);
        $booking->update(['expires_at' => now()->subMinute()]);
        $payment = $this->makePayment($booking, PaymentStatus::Processing);
        $event = $this->successfulCheckoutEvent($booking, $payment, 'evt_expired_booking_paid', now()->subSeconds(90));

        app(StripeWebhookService::class)->processEvent($event, [], now());
        $operation = RefundOperation::query()->where('payment_id', $payment->id)->firstOrFail();
        $this->assertSame(BookingStatus::Expired, $booking->fresh()->status);
        app(\App\Services\RefundOperationService::class)->beginSubmission((int) $operation->id);
        $operation->refresh();

        app(\App\Services\RefundOutcomeService::class)->recordStripeRefundObject($operation, (object) [
            'id' => 're_expired_'.$payment->id,
            'payment_intent' => $payment->fresh()->payment_intent_id,
            'amount' => $operation->amount_minor,
            'currency' => strtolower($operation->currency),
            'metadata' => (object) ['refund_operation_id' => (string) $operation->id],
            'status' => 'succeeded',
        ], RefundOperationEvidence::ProviderResponse);

        $this->assertSame(BookingStatus::Expired, $booking->fresh()->status);
        $this->assertSame(PaymentStatus::Refunded, $payment->fresh()->status);
        $this->assertSame(RefundOperationStatus::Succeeded, $operation->fresh()->status);
    }

    public function test_timely_payment_for_expired_booking_with_newer_overlap_is_refunded_without_reactivation(): void
    {
        [$customer, $booking] = $this->makeBooking();
        $booking->update(['expires_at' => now()->addMinutes(10)]);
        $payment = $this->makePayment($booking, PaymentStatus::Processing);
        $newerCustomer = $this->makeUser();
        $newerBooking = Booking::query()->create([
            'user_id' => $newerCustomer->id,
            'space_id' => $booking->space_id,
            'start_time' => $booking->start_time,
            'end_time' => $booking->end_time,
            'total_amount' => $booking->total_amount,
            'currency' => $booking->currency,
            'status' => BookingStatus::Confirmed,
        ]);
        $booking->update(['status' => BookingStatus::Expired]);
        $event = $this->successfulCheckoutEvent($booking, $payment, 'evt_old_booking_after_rebook', now());

        app(StripeWebhookService::class)->processEvent($event, [], now());
        $operation = RefundOperation::query()->where('payment_id', $payment->id)->firstOrFail();

        $this->assertSame(BookingStatus::Expired, $booking->fresh()->status);
        $this->assertSame(BookingStatus::Confirmed, $newerBooking->fresh()->status);
        $this->assertSame(RefundOperationSource::LatePaymentConflict, $operation->source);
        $this->assertSame(PaymentStatus::Paid, $payment->fresh()->status);
    }

    public function test_requires_review_records_collection_without_activation_or_speculative_refund(): void
    {
        [, $booking] = $this->makeBooking();
        $booking->update(['expires_at' => now()->addMinutes(10)]);
        $payment = $this->makePayment($booking, PaymentStatus::Processing);
        $event = $this->successfulCheckoutEvent($booking, $payment, 'evt_timing_requires_review', null);

        $response = app(StripeWebhookService::class)->processEvent($event, [], now());

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(BookingStatus::PendingPayment, $booking->fresh()->status);
        $this->assertSame(PaymentStatus::Paid, $payment->fresh()->status);
        $this->assertSame(0, RefundOperation::query()->where('payment_id', $payment->id)->count());
        $this->assertSame('requires_review', data_get(
            PaymentTransaction::query()->where('payment_id', $payment->id)->firstOrFail()->meta,
            'stripe_success_timing.classification',
        ));
    }

    public function test_duplicate_checkout_webhooks_do_not_duplicate_collection_transaction_or_refund_operation(): void
    {
        [, $booking] = $this->makeBooking();
        $booking->update(['expires_at' => now()->subMinute()]);
        $payment = $this->makePayment($booking, PaymentStatus::Processing);
        $event = $this->successfulCheckoutEvent($booking, $payment, 'evt_duplicate_late_payment', now());
        $service = app(StripeWebhookService::class);

        $service->processEvent($event, [], now());
        $service->processEvent($event, [], now());
        $secondEvent = $this->successfulCheckoutEvent($booking, $payment, 'evt_same_intent_different_event', now());
        $service->processEvent($secondEvent, [], now());

        $this->assertSame(1, RefundOperation::query()->where('payment_id', $payment->id)->count());
        $this->assertSame(1, PaymentTransaction::query()->where('payment_id', $payment->id)->whereIn('type', ['payment', 'payment_conflict'])->count());
    }

    public function test_late_payment_after_customer_cancellation_keeps_existing_refund_source_and_terminal_booking(): void
    {
        [, $booking] = $this->makeBooking(BookingStatus::Cancelled);
        $booking->update(['expires_at' => now()->subMinute()]);
        $payment = $this->makePayment($booking, PaymentStatus::Processing);
        $event = $this->successfulCheckoutEvent($booking, $payment, 'evt_late_payment_cancelled_regression', now());

        $response = app(StripeWebhookService::class)->processEvent($event, [], now());
        $operation = RefundOperation::query()->where('payment_id', $payment->id)->firstOrFail();

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(BookingStatus::Cancelled, $booking->fresh()->status);
        $this->assertSame(PaymentStatus::Paid, $payment->fresh()->status);
        $this->assertSame(RefundOperationSource::LatePaymentCancellation, $operation->source);
        $this->assertSame(1, RefundOperation::query()->where('payment_id', $payment->id)->count());
    }

    private function successfulCheckoutEvent(Booking $booking, Payment $payment, string $eventId, ?\DateTimeInterface $createdAt): object
    {
        $sessionId = 'cs_test_'.$eventId;
        $paymentIntentId = 'pi_test_'.$payment->id;
        $payment->update(['provider_reference' => $sessionId]);

        return (object) [
            'id' => $eventId,
            'type' => 'checkout.session.completed',
            'created' => $createdAt?->getTimestamp(),
            'data' => (object) ['object' => (object) [
                'id' => $sessionId,
                'created' => ($createdAt?->getTimestamp() ?? now()->getTimestamp()) - 10,
                'mode' => 'payment',
                'status' => 'complete',
                'payment_status' => 'paid',
                'payment_intent' => $paymentIntentId,
                'amount_total' => (int) round((float) $payment->amount * 100),
                'currency' => strtolower($payment->currency),
                'metadata' => (object) [
                    'payment_id' => (string) $payment->id,
                    'booking_id' => (string) $booking->id,
                ],
            ]],
        ];
    }

    private function checkoutRequestKey(): string
    {
        return (string) \Illuminate\Support\Str::uuid();
    }

    private function startCheckoutWorker(int $bookingId, string $requestKey): array
    {
        $workerCode = <<<'PHP'
require 'vendor/autoload.php';
$app=require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if($app->configurationIsCached()){fwrite(STDERR,"CONFIG_CACHED\n");exit(20);}
config(['database.default'=>'mysql','database.connections.mysql.driver'=>'mysql','database.connections.mysql.host'=>'localhost','database.connections.mysql.database'=>'room_booking_refund_test','database.connections.mysql.url'=>null,'cache.default'=>'array','session.driver'=>'array','services.stripe.secret'=>'sk_test_checkout_fake']);
Illuminate\Support\Facades\DB::purge('mysql');
$db=Illuminate\Support\Facades\DB::connection('mysql');
if($db->selectOne('SELECT DATABASE() AS db')->db!=='room_booking_refund_test'){fwrite(STDERR,"DB_MISMATCH\n");exit(21);}
fwrite(STDERR,"READY\n");fflush(STDERR);fgets(STDIN);
class CheckoutWorkerFake extends App\Services\stripe\StripeCheckoutService {
    protected function createSession(App\Models\Booking $booking, App\Models\Payment $payment, App\Models\CheckoutAttempt $attempt, ?string $successUrl=null, ?string $cancelUrl=null): object {
        usleep(500000);
        return (object)['id'=>'cs_concurrency_'.$attempt->uuid,'url'=>'https://checkout.stripe.test/'.$attempt->uuid,'status'=>'open','payment_status'=>'unpaid','mode'=>'payment','livemode'=>false,'amount_total'=>(int)((float)$attempt->amount*100),'currency'=>strtolower($attempt->currency),'payment_intent'=>null,'expires_at'=>time()+1800,'metadata'=>(object)['booking_id'=>(string)$booking->id,'payment_id'=>(string)$payment->id,'checkout_attempt_id'=>$attempt->uuid]];
    }

    protected function retrieveSession(string $sessionId): object {
        $attempt=App\Models\CheckoutAttempt::query()->where('stripe_session_id',$sessionId)->firstOrFail();
        $payment=$attempt->payment;
        return (object)['id'=>$sessionId,'url'=>'https://checkout.stripe.test/'.$attempt->uuid,'status'=>'open','payment_status'=>'unpaid','mode'=>'payment','livemode'=>false,'amount_total'=>(int)((float)$attempt->amount*100),'currency'=>strtolower($attempt->currency),'payment_intent'=>null,'expires_at'=>time()+1800,'metadata'=>(object)['booking_id'=>(string)$payment->booking_id,'payment_id'=>(string)$payment->id,'checkout_attempt_id'=>$attempt->uuid]];
    }
}
try{$booking=App\Models\Booking::query()->findOrFail(__BOOKING_ID__);$result=(new CheckoutWorkerFake)->createCheckoutSession($booking,__REQUEST_KEY__);fwrite(STDOUT,'RESULT|'.$result['attempt']->stripe_idempotency_key.'|'.$result['attempt']->stripe_session_id.'|'.$result['status']."\n");}catch(Throwable $e){fwrite(STDERR,'WORKER_ERROR|'.$e::class."\n");exit(22);}
PHP;
        $workerCode = str_replace(
            ['__BOOKING_ID__', '__REQUEST_KEY__'],
            [(string) $bookingId, var_export($requestKey, true)],
            $workerCode,
        );
        $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $process = proc_open([PHP_BINARY, '-r', $workerCode], $descriptors, $pipes, dirname(__DIR__, 2));
        if (! is_resource($process)) {
            throw new RuntimeException('Unable to start an independent checkout worker.');
        }

        return ['process' => $process, 'stdin' => $pipes[0], 'stdout' => $pipes[1], 'stderr' => $pipes[2]];
    }

    private function startExpiryRaceWorker(string $role, int $bookingId, int $spaceId, int $customerId, string $start, string $end): array
    {
        $workerCode = <<<'PHP'
require 'vendor/autoload.php';
$app=require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if($app->configurationIsCached()){fwrite(STDERR,"CONFIG_CACHED\n");exit(20);}
config(['database.default'=>'mysql','database.connections.mysql.driver'=>'mysql','database.connections.mysql.host'=>'localhost','database.connections.mysql.database'=>'room_booking_refund_test','database.connections.mysql.url'=>null,'cache.default'=>'array','session.driver'=>'array','queue.default'=>'sync','mail.default'=>'array']);
Illuminate\Support\Facades\DB::purge('mysql');
$db=Illuminate\Support\Facades\DB::connection('mysql');
if($db->selectOne('SELECT DATABASE() AS db')->db!=='room_booking_refund_test'){fwrite(STDERR,"DB_MISMATCH\n");exit(21);}
fwrite(STDERR,"READY\n");fflush(STDERR);fgets(STDIN);
try {
    if (__ROLE__ === 'expire') {
        $result=app(App\Services\PendingBookingExpiryService::class)->expireIfSafe(__BOOKING_ID__);
        fwrite(STDOUT,$result['state']==='expired'?'EXPIRED':strtoupper($result['state'])."\n");
    } else {
        $customer=App\Models\User::query()->findOrFail(__CUSTOMER_ID__);
        app(App\Services\BookingService::class)->createBooking($customer,['space_id'=>__SPACE_ID__,'start_time'=>__START__,'end_time'=>__END__]);
        fwrite(STDOUT,"CREATED\n");
    }

} catch (DomainException $exception) {
    fwrite(STDOUT,"BLOCKED\n");
} catch (Throwable $exception) {
    fwrite(STDERR,"WORKER_ERROR|".$exception::class."\n");exit(22);
}
PHP;
        $workerCode = str_replace(
            ['__ROLE__', '__BOOKING_ID__', '__CUSTOMER_ID__', '__SPACE_ID__', '__START__', '__END__'],
            [var_export($role, true), (string) $bookingId, (string) $customerId, (string) $spaceId, var_export($start, true), var_export($end, true)],
            $workerCode,
        );
        $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $process = proc_open([PHP_BINARY, '-r', $workerCode], $descriptors, $pipes, dirname(__DIR__, 2));
        if (! is_resource($process)) {
            throw new RuntimeException('Unable to start an independent booking expiry worker.');
        }

        return ['process' => $process, 'stdin' => $pipes[0], 'stdout' => $pipes[1], 'stderr' => $pipes[2]];
    }

    private function startExpiredPaymentWebhookWorker(int $bookingId, int $paymentId, string $eventId, string $sessionId, int $eventCreated): array
    {
        $workerCode = <<<'PHP'
require 'vendor/autoload.php';
$app=require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if($app->configurationIsCached()){fwrite(STDERR,"CONFIG_CACHED\n");exit(20);}
config(['database.default'=>'mysql','database.connections.mysql.driver'=>'mysql','database.connections.mysql.host'=>'localhost','database.connections.mysql.database'=>'room_booking_refund_test','database.connections.mysql.url'=>null,'cache.default'=>'array','session.driver'=>'array','queue.default'=>'sync','mail.default'=>'array','services.stripe.secret'=>'sk_test_concurrency_fake']);
Illuminate\Support\Facades\DB::purge('mysql');
$db=Illuminate\Support\Facades\DB::connection('mysql');
if($db->selectOne('SELECT DATABASE() AS db')->db!=='room_booking_refund_test'){fwrite(STDERR,"DB_MISMATCH\n");exit(21);}
class NoopRefundSubmissionForLockTest { public function submit(int|App\Models\RefundOperation $operation): App\Models\RefundOperation { return $operation instanceof App\Models\RefundOperation ? $operation : App\Models\RefundOperation::query()->findOrFail($operation); } }
$app->instance(App\Services\RefundSubmissionService::class,new NoopRefundSubmissionForLockTest());
fwrite(STDERR,"READY\n");fflush(STDERR);fgets(STDIN);
$event=(object)['id'=>__EVENT_ID__,'type'=>'checkout.session.completed','created'=>__EVENT_CREATED__,'data'=>(object)['object'=>(object)['id'=>__SESSION_ID__,'created'=>__SESSION_CREATED__,'mode'=>'payment','status'=>'complete','payment_status'=>'paid','payment_intent'=>__PAYMENT_INTENT__,'amount_total'=>4800,'currency'=>'usd','metadata'=>(object)['booking_id'=>(string)__BOOKING_ID__,'payment_id'=>(string)__PAYMENT_ID__]]]];
try { $response=app(App\Services\stripe\StripeWebhookService::class)->processEvent($event,[],Illuminate\Support\Carbon::now()); if($response->getStatusCode()!==200){throw new RuntimeException('Webhook response was not successful.');} fwrite(STDOUT,"WEBHOOK_OK\n"); } catch(Throwable $e) { fwrite(STDERR,'WORKER_ERROR|'.$e::class.'|'.$e->getMessage()."\n"); exit(22); }
PHP;
        $workerCode = str_replace(
            ['__EVENT_ID__', '__EVENT_CREATED__', '__SESSION_ID__', '__SESSION_CREATED__', '__PAYMENT_INTENT__', '__BOOKING_ID__', '__PAYMENT_ID__'],
            [var_export($eventId, true), (string) $eventCreated, var_export($sessionId, true), (string) ($eventCreated - 10), var_export('pi_test_'.$paymentId, true), (string) $bookingId, (string) $paymentId],
            $workerCode,
        );
        $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $process = proc_open([PHP_BINARY, '-r', $workerCode], $descriptors, $pipes, dirname(__DIR__, 2));
        if (! is_resource($process)) {
            throw new RuntimeException('Unable to start an independent payment webhook worker.');
        }

        return ['process' => $process, 'stdin' => $pipes[0], 'stdout' => $pipes[1], 'stderr' => $pipes[2]];
    }

    private function bindFakeCheckout(): FakeWebStripeCheckoutService
    {
        $service = new FakeWebStripeCheckoutService;
        $this->app->instance(StripeCheckoutService::class, $service);

        return $service;
    }

    private function attemptsForBooking(Booking $booking)
    {
        return CheckoutAttempt::query()->whereHas(
            'payment',
            fn ($payments) => $payments->where('booking_id', $booking->id),
        );
    }

    private function makeBooking(BookingStatus $status = BookingStatus::PendingPayment): array
    {
        $user = $this->makeUser();
        $space = Space::query()->create([
            'title' => 'Checkout test space '.bin2hex(random_bytes(6)),
            'price_per_hour' => 48,
            'status' => 'available',
            'created_by' => $user->id,
        ]);
        $booking = Booking::query()->create([
            'user_id' => $user->id,
            'space_id' => $space->id,
            'start_time' => now()->addDays(3),
            'end_time' => now()->addDays(3)->addHour(),
            'total_amount' => 48,
            'currency' => 'USD',
            'status' => $status,
            'expires_at' => now()->addMinutes(10),
        ]);

        return [$user, $booking];
    }

    private function makeUser(): User
    {
        $token = bin2hex(random_bytes(8));

        $user = User::query()->create([
            'name' => 'Checkout test customer '.$token,
            'email' => 'checkout-'.$token.'@example.test',
            'password' => Hash::make('VerySecure123!'),
            'role' => 'customer',
        ]);
        $user->forceFill(['email_verified_at' => now()])->save();

        return $user;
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
}

class FakeWebStripeCheckoutService extends StripeCheckoutService
{
    public int $created = 0;
    public int $retrieved = 0;
    public bool $shouldFail = false;
    public ?Throwable $exceptionToThrow = null;
    public ?Throwable $retrieveException = null;
    public ?Throwable $searchException = null;
    public ?string $successUrl = null;
    public ?string $cancelUrl = null;
    public array $createdSessions = [];
    public ?object $retrievedSession = null;
    public ?Booking $bookingToMakeIneligibleDuringRetrieve = null;
    public array $idempotencyKeys = [];
    public array $expiredSessions = [];
    public array $sessionsByAttempt = [];
    public int $searched = 0;
    public ?\Closure $onSearch = null;
    public ?\Closure $onCreate = null;

    protected function findSessionsByAttempt(CheckoutAttempt $attempt): array
    {
        $this->searched++;
        if ($this->searchException !== null) {
            throw $this->searchException;
        }
        if ($this->onSearch) {
            $callback = $this->onSearch;
            $this->onSearch = null;
            $callback();
        }
        $matches = array_values(array_filter($this->sessionsByAttempt, fn ($session) => data_get($session, 'metadata.checkout_attempt_id') === $attempt->uuid));

        return ['session' => count($matches) === 1 ? $matches[0] : null, 'ambiguous' => count($matches) > 1];
    }

    protected function createSession(
        Booking $booking,
        Payment $payment,
        CheckoutAttempt $attempt,
        ?string $successUrl = null,
        ?string $cancelUrl = null,
    ): object {
        $this->created++;
        $this->successUrl = $successUrl;
        $this->cancelUrl = $cancelUrl;
        $this->idempotencyKeys[] = $attempt->stripe_idempotency_key;

        if ($this->exceptionToThrow !== null) {
            throw $this->exceptionToThrow;
        }

        if ($this->shouldFail) {
            throw new RuntimeException('Fake provider failure detail must not reach the browser.');
        }

        $session = (object) [
            'id' => 'cs_test_checkout_'.$this->created,
            'url' => 'https://checkout.stripe.test/session-test-'.$this->created,
            'status' => 'open',
            'payment_status' => 'unpaid',
            'mode' => 'payment',
            'livemode' => false,
            'amount_total' => (int) ((float) $attempt->amount * 100),
            'currency' => strtolower($attempt->currency),
            'payment_intent' => null,
            'expires_at' => now()->addMinutes(30)->timestamp,
            'metadata' => (object) [
                'booking_id' => (string) $booking->id,
                'payment_id' => (string) $payment->id,
                'checkout_attempt_id' => $attempt->uuid,
            ],
        ];
        $this->createdSessions[] = $session;

        if ($this->onCreate) {
            $callback = $this->onCreate;
            $this->onCreate = null;
            $callback($session, $booking, $payment, $attempt);
        }

        return $session;
    }

    protected function retrieveSession(string $sessionId): object
    {
        $this->retrieved++;
        if ($this->retrieveException !== null) {
            throw $this->retrieveException;
        }

        if ($this->bookingToMakeIneligibleDuringRetrieve) {
            $this->bookingToMakeIneligibleDuringRetrieve->update(['start_time' => now()->subMinute()]);
            $this->bookingToMakeIneligibleDuringRetrieve = null;
        }

        if ($this->retrievedSession) {
            return $this->retrievedSession;
        }

        foreach ($this->createdSessions as $session) {
            if ($session->id === $sessionId) {
                return $session;
            }
        }

        throw new RuntimeException('Fake Checkout session not found.');
    }

    public function expireCheckoutSession(string $sessionId): object
    {
        $this->expiredSessions[] = $sessionId;
        return (object) ['id' => $sessionId, 'status' => 'expired', 'payment_status' => 'unpaid', 'payment_intent' => null];
    }
}
