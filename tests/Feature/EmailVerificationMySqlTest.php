<?php

namespace Tests\Feature;

use App\Enums\BookingStatus;
use App\Models\Booking;
use App\Models\Space;
use App\Models\User;
use App\Notifications\VerifyEmailNotification;
use App\Services\AvailabilityService;
use App\Services\BookingService;
use Illuminate\Auth\Events\Registered;
use Illuminate\Auth\Events\Verified;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\TestCase as LaravelTestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\URL;
use RuntimeException;

class EmailVerificationMySqlTest extends LaravelTestCase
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
            'cache.default' => 'array',
            'session.driver' => 'array',
            'mail.default' => 'array',
        ]);
        // Named rate-limit buckets must not leak between test methods.
        app('cache')->store('array')->flush();
        DB::purge('mysql');

        $connection = DB::connection('mysql');
        if ($connection->getDriverName() !== 'mysql'
            || $connection->selectOne('SELECT DATABASE() AS db')->db !== 'room_booking_refund_test') {
            throw new RuntimeException('The active test connection is not room_booking_refund_test.');
        }

        foreach (['users', 'personal_access_tokens', 'spaces', 'bookings', 'payments'] as $table) {
            if (! Schema::connection('mysql')->hasTable($table)) {
                throw new RuntimeException("Required test table is missing: {$table}.");
            }
        }

        $connection->beginTransaction();
        $this->transactionStarted = true;
        Notification::fake();
    }

    protected function tearDown(): void
    {
        if ($this->transactionStarted && DB::connection('mysql')->transactionLevel() > 0) {
            DB::connection('mysql')->rollBack();
        }

        DB::disconnect('mysql');
        parent::tearDown();
    }

    public function test_web_registration_emits_one_verification_notification_and_keeps_customer_unverified(): void
    {
        $email = 'verify-web-'.bin2hex(random_bytes(8)).'@example.test';

        $response = $this->post(route('register.store'), [
            'name' => 'Verification Web Customer',
            'email' => $email,
            'password' => 'VerySecure123!',
            'password_confirmation' => 'VerySecure123!',
            'role' => 'admin',
        ]);

        $user = User::query()->where('email', $email)->firstOrFail();
        $response->assertRedirect(route('verification.notice'));
        $this->assertSame('customer', $user->role);
        $this->assertNull($user->email_verified_at);
        $this->assertAuthenticatedAs($user, 'web');
        Notification::assertSentToTimes($user, VerifyEmailNotification::class, 1);
    }

    public function test_api_registration_emits_one_verification_notification_and_preserves_token_issuance(): void
    {
        $email = 'verify-api-'.bin2hex(random_bytes(8)).'@example.test';

        $response = $this->postJson('/api/v1/register', [
            'name' => 'Verification API Customer',
            'email' => $email,
            'password' => 'VerySecure123!',
            'role' => 'admin',
        ])->assertOk()
            ->assertJsonPath('user.role', 'customer')
            ->assertJsonPath('user.email_verified_at', null)
            ->assertJsonStructure(['token', 'user' => ['id', 'email', 'role']]);

        $user = User::query()->where('email', $email)->firstOrFail();
        $this->assertNotEmpty($response->json('token'));
        $this->assertNull($user->email_verified_at);
        Notification::assertSentToTimes($user, VerifyEmailNotification::class, 1);
    }

    public function test_unverified_web_customer_can_login_view_notice_and_resend_but_cannot_create_or_pay(): void
    {
        $user = $this->makeUser('customer');
        $space = $this->makeSpace($user);

        $this->post(route('login.store'), [
            'email' => $user->email,
            'password' => 'VerySecure123!',
        ])->assertRedirect(route('verification.notice'));

        $this->get(route('verification.notice'))->assertOk()
            ->assertSee('أكّد بريدك الإلكتروني')
            ->assertSee(route('verification.send'))
            ->assertSee('name="_token"', false);

        $bookingCount = Booking::query()->count();
        $this->post(route('spaces.bookings.store', $space->id), [
            'date' => now()->addDay()->toDateString(),
            'slot' => '10:00',
        ])->assertRedirect(route('verification.notice'));

        $this->post(route('spaces.bookings.checkout', 987654), [
            'checkout_request_key' => (string) \Illuminate\Support\Str::uuid(),
        ])->assertRedirect(route('verification.notice'));

        $this->assertSame($bookingCount, Booking::query()->count());

        $this->post(route('verification.send'))->assertRedirect()
            ->assertSessionHas('status');
        Notification::assertSentToTimes($user, VerifyEmailNotification::class, 1);

        // Existing booking history remains readable while verification is pending.
        $this->get(route('customer.bookings.index'))->assertOk();
    }

    public function test_unverified_api_customer_can_check_status_and_resend_without_a_web_session(): void
    {
        $user = $this->makeUser('customer');
        $token = $user->createToken('verification-api-device')->plainTextToken;

        $this->withToken($token)->getJson('/api/v1/email/verification-status')
            ->assertOk()->assertExactJson(['email_verified' => false]);

        $this->withToken($token)->postJson('/api/v1/email/verification-notification')
            ->assertAccepted();
        Notification::assertSentToTimes($user, VerifyEmailNotification::class, 1);
    }

    public function test_resend_limit_is_per_user_across_ip_changes_and_does_not_block_another_user(): void
    {
        $user = $this->makeUser('customer');
        $otherUser = $this->makeUser('customer');
        $token = $user->createToken('verification-device')->plainTextToken;
        $otherToken = $otherUser->createToken('other-verification-device')->plainTextToken;

        for ($attempt = 1; $attempt <= 3; $attempt++) {
            $this->app['auth']->forgetGuards();
            $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.'.(30 + $attempt)])
                ->withToken($token)
                ->postJson('/api/v1/email/verification-notification')
                ->assertAccepted();
        }

        $this->app['auth']->forgetGuards();
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.99'])
            ->withToken($token)
            ->postJson('/api/v1/email/verification-notification')
            ->assertTooManyRequests()
            ->assertHeader('Retry-After');

        $this->app['auth']->forgetGuards();
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.42'])
            ->withToken($otherToken)
            ->postJson('/api/v1/email/verification-notification')
            ->assertAccepted();

        Notification::assertSentToTimes($user, VerifyEmailNotification::class, 3);
        Notification::assertSentToTimes($otherUser, VerifyEmailNotification::class, 1);
    }

    public function test_already_verified_account_does_not_receive_another_verification_notification(): void
    {
        $user = $this->makeUser('customer', verified: true);
        $token = $user->createToken('verified-device')->plainTextToken;

        $this->withToken($token)->postJson('/api/v1/email/verification-notification')
            ->assertAccepted();

        Notification::assertNothingSent();
    }

    public function test_signed_verification_link_works_without_authentication_and_is_idempotent(): void
    {
        $user = $this->makeUser('customer');
        $url = $this->verificationUrl($user);

        $this->get($url)->assertOk()->assertSee('تم تأكيد بريدك الإلكتروني');
        $this->assertNotNull($user->fresh()->email_verified_at);

        $this->get($url)->assertOk();
        $this->assertNotNull($user->fresh()->email_verified_at);
    }

    public function test_modified_hash_and_expired_signed_verification_links_are_rejected(): void
    {
        $user = $this->makeUser('customer');
        $validUrl = $this->verificationUrl($user);
        $tamperedUrl = str_replace(sha1($user->email), sha1('changed@example.test'), $validUrl);
        $this->get($tamperedUrl)->assertForbidden();

        $expiredUrl = URL::temporarySignedRoute(
            'verification.verify',
            now()->subMinute(),
            ['id' => $user->id, 'hash' => sha1($user->email)],
        );
        $this->get($expiredUrl)->assertForbidden();

        $signedWrongHash = URL::temporarySignedRoute(
            'verification.verify',
            now()->addMinutes(10),
            ['id' => $user->id, 'hash' => sha1('changed@example.test')],
        );
        $this->get($signedWrongHash)->assertForbidden();
        $this->assertNull($user->fresh()->email_verified_at);
    }

    public function test_unverified_customer_web_and_api_booking_and_checkout_routes_are_blocked(): void
    {
        $user = $this->makeUser('customer');
        $space = $this->makeSpace($user);
        $token = $user->createToken('unverified-booking-device')->plainTextToken;
        $bookingCount = Booking::query()->count();

        $this->actingAs($user, 'web')
            ->post(route('spaces.bookings.store', $space->id), [
                'date' => now()->addDay()->toDateString(),
                'slot' => '10:00',
            ])->assertRedirect(route('verification.notice'));

        $this->actingAs($user, 'web')
            ->post(route('spaces.bookings.checkout', 987655), [
                'checkout_request_key' => (string) \Illuminate\Support\Str::uuid(),
            ])->assertRedirect(route('verification.notice'));

        $this->withToken($token)->postJson('/api/v1/customer/bookings', [
            'space_id' => $space->id,
            'date' => now()->addDay()->toDateString(),
            'slot' => '10:00',
        ])->assertForbidden()->assertJsonPath('message', 'Your email address is not verified.');

        $this->withToken($token)->postJson('/api/v1/customer/payments/checkout', [
            'booking_id' => 987655,
        ], ['Idempotency-Key' => 'verification-gate-test-key-0001'])
            ->assertForbidden()->assertJsonPath('message', 'Your email address is not verified.');

        $this->assertSame($bookingCount, Booking::query()->count());
    }

    public function test_verified_web_customer_can_continue_to_the_booking_handler(): void
    {
        $user = $this->makeUser('customer', verified: true);
        $space = $this->makeSpace($user);
        $booking = Booking::make([
            'user_id' => $user->id,
            'space_id' => $space->id,
            'start_time' => now()->addDays(2),
            'end_time' => now()->addDays(2)->addHour(),
            'total_amount' => 20,
            'currency' => 'USD',
            'status' => BookingStatus::PendingPayment,
        ]);
        $booking->setAttribute('id', 987656);

        $this->mock(AvailabilityService::class, function ($mock) use ($space): void {
            $mock->shouldReceive('getSlots')->once()->with($space->id, now()->addDay()->toDateString())->andReturn([
                ['time' => '10:00', 'start' => now()->addDay()->setTime(10, 0)->toDateTimeString(), 'end' => now()->addDay()->setTime(11, 0)->toDateTimeString(), 'available' => true],
            ]);
        });
        $this->mock(BookingService::class, function ($mock) use ($user, $booking): void {
            $mock->shouldReceive('createBooking')->once()->with($user, \Mockery::type('array'))->andReturn($booking);
        });

        $this->actingAs($user, 'web')->post(route('spaces.bookings.store', $space->id), [
            'date' => now()->addDay()->toDateString(),
            'slot' => '10:00',
        ])->assertRedirect(route('spaces.bookings.confirmation', $booking->id));

    }

    public function test_verified_api_customer_can_continue_to_the_booking_handler(): void
    {
        $apiUser = $this->makeUser('customer', verified: true);
        $space = $this->makeSpace($apiUser);
        $apiToken = $apiUser->createToken('verified-api-device')->plainTextToken;
        $this->mock(AvailabilityService::class, function ($mock) use ($space): void {
            $mock->shouldReceive('getSlots')->once()->with($space->id, now()->addDay()->toDateString())->andReturn([
                ['time' => '10:00', 'start' => now()->addDay()->setTime(10, 0)->toDateTimeString(), 'end' => now()->addDay()->setTime(11, 0)->toDateTimeString(), 'available' => true],
            ]);
        });
        $apiBooking = Booking::make([
            'user_id' => $apiUser->id,
            'space_id' => $space->id,
            'start_time' => now()->addDays(2),
            'end_time' => now()->addDays(2)->addHour(),
            'total_amount' => 20,
            'currency' => 'USD',
            'status' => BookingStatus::PendingPayment,
        ]);
        $apiBooking->setAttribute('id', 987657);
        $this->mock(BookingService::class, function ($mock) use ($apiUser, $apiBooking): void {
            $mock->shouldReceive('createBooking')->once()
                ->with(\Mockery::on(fn (User $user): bool => $user->is($apiUser)), \Mockery::type('array'))
                ->andReturn($apiBooking);
        });

        $this->withToken($apiToken)->postJson('/api/v1/customer/bookings', [
            'space_id' => $space->id,
            'date' => now()->addDay()->toDateString(),
            'slot' => '10:00',
        ])->assertCreated();
    }

    public function test_staff_admin_and_stripe_webhook_routes_are_not_gated_by_email_verification(): void
    {
        $staff = $this->makeUser('staff');
        $admin = $this->makeUser('admin');

        $staffToken = $staff->createToken('unverified-staff-device')->plainTextToken;
        $adminToken = $admin->createToken('unverified-admin-device')->plainTextToken;

        $this->withToken($staffToken)->getJson('/api/v1/staff/bookings')->assertOk();
        $this->app['auth']->forgetGuards();
        $this->withToken($adminToken)->getJson('/api/v1/admin/users')->assertOk();

        $webhook = Route::getRoutes()->match(\Illuminate\Http\Request::create('/api/v1/stripe/webhook', 'POST'));
        $staffApproval = Route::getRoutes()->match(\Illuminate\Http\Request::create('/api/v1/staff/bookings/123/approve', 'PATCH'));
        $webCancel = Route::getRoutes()->match(\Illuminate\Http\Request::create('/my-bookings/123/cancel', 'POST'));
        $apiCancel = Route::getRoutes()->match(\Illuminate\Http\Request::create('/api/v1/customer/bookings/123/cancel', 'PATCH'));

        $this->assertNotContains('verified', $webhook->gatherMiddleware());
        $this->assertNotContains('verified', $staffApproval->gatherMiddleware());
        $this->assertNotContains('verified', $webCancel->gatherMiddleware());
        $this->assertNotContains('verified', $apiCancel->gatherMiddleware());
    }

    private function verificationUrl(User $user): string
    {
        return URL::temporarySignedRoute(
            'verification.verify',
            now()->addMinutes(config('auth.verification.expire', 60)),
            ['id' => $user->id, 'hash' => sha1($user->getEmailForVerification())],
        );
    }

    private function makeUser(string $role, bool $verified = false): User
    {
        $user = User::query()->create([
            'name' => 'Email verification '.$role.' '.bin2hex(random_bytes(5)),
            'email' => 'email-verification-'.bin2hex(random_bytes(8)).'@example.test',
            'password' => Hash::make('VerySecure123!'),
            'role' => $role,
        ]);

        if ($verified) {
            // email_verified_at is intentionally not mass assignable.
            $user->forceFill(['email_verified_at' => now()])->save();
        }

        return $user->fresh();
    }

    private function makeSpace(User $creator): Space
    {
        return Space::query()->create([
            'title' => 'Email verification test space '.bin2hex(random_bytes(5)),
            'description' => 'Isolated verification test fixture',
            'location' => 'Test location',
            'price_per_hour' => 20,
            'capacity' => 8,
            'status' => 'available',
            'created_by' => $creator->id,
        ]);
    }
}
