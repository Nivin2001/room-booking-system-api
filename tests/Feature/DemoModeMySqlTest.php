<?php

namespace Tests\Feature;

use App\Enums\BookingStatus;
use App\Models\Booking;
use App\Models\Space;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\TestCase as LaravelTestCase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;

class DemoModeMySqlTest extends LaravelTestCase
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
            throw new RuntimeException('Configured local MySQL port is unavailable.');
        }

        config([
            'database.default' => 'mysql',
            'database.connections.mysql' => array_replace($mysql, [
                'driver' => 'mysql',
                'host' => 'localhost',
                'database' => 'room_booking_refund_test',
                'url' => null,
                'unix_socket' => '',
            ]),
            'cache.default' => 'array',
            'session.driver' => 'array',
            'mail.default' => 'array',
            'demo.enabled' => true,
            'demo.max_accounts' => 100,
        ]);
        DB::purge('mysql');

        $connection = DB::connection('mysql');
        if ($connection->getDriverName() !== 'mysql'
            || $connection->selectOne('SELECT DATABASE() AS db')->db !== 'room_booking_refund_test') {
            throw new RuntimeException('The active test connection is not room_booking_refund_test.');
        }

        foreach (['users', 'spaces', 'bookings', 'payments', 'personal_access_tokens', 'password_reset_tokens'] as $table) {
            if (! Schema::connection('mysql')->hasTable($table)) {
                throw new RuntimeException("Required test table is missing: {$table}.");
            }
        }

        $connection->beginTransaction();
        $this->transactionStarted = true;
        Cache::store('array')->flush();
        Notification::fake();
        Mail::fake();
    }

    protected function tearDown(): void
    {
        if ($this->transactionStarted && DB::connection('mysql')->transactionLevel() > 0) {
            DB::connection('mysql')->rollBack();
        }

        DB::disconnect('mysql');
        parent::tearDown();
    }

    public function test_demo_mode_off_keeps_registration_and_disables_demo_entry(): void
    {
        config(['demo.enabled' => false]);

        $this->get(route('register'))->assertOk();
        $this->post(route('demo.session'))->assertNotFound();
    }

    public function test_demo_mode_shows_try_demo_and_creates_one_verified_customer_per_session(): void
    {
        $beforeSessionId = $this->app['session']->driver()->getId();

        $this->get(route('login'))
            ->assertOk()
            ->assertSee('جرّب النسخة التجريبية')
            ->assertSee('لا تستخدم بيانات شخصية حقيقية');

        $this->post(route('demo.session'))->assertRedirect(route('spaces.index'));
        $user = Auth::guard('web')->user();

        $this->assertInstanceOf(User::class, $user);
        $this->assertSame('customer', $user->role);
        $this->assertTrue($user->hasVerifiedEmail());
        $this->assertTrue($user->isDemoAccount());
        $this->assertSame(0, $user->tokens()->count());
        $this->assertNotSame($beforeSessionId, $this->app['session']->driver()->getId());

        $accountCount = User::query()->where('email', 'like', 'demo-%@demo.invalid')->count();
        $this->get(route('spaces.index'))->assertOk();
        $this->get(route('customer.bookings.index'))->assertOk();
        $this->assertSame($accountCount, User::query()->where('email', 'like', 'demo-%@demo.invalid')->count());

        Notification::assertNothingSent();
        Mail::assertNothingOutgoing();
    }

    public function test_demo_visitors_have_distinct_accounts_and_cannot_read_each_others_bookings(): void
    {
        $this->post(route('demo.session'))->assertRedirect(route('spaces.index'));
        $firstVisitor = Auth::guard('web')->user();
        $firstBooking = $this->bookingFor($firstVisitor, 'Visitor One Private Booking');

        $this->post(route('logout'))->assertRedirect(route('spaces.index'));
        $this->withSession([])->post(route('demo.session'))->assertRedirect(route('spaces.index'));
        $secondVisitor = Auth::guard('web')->user();
        $secondBooking = $this->bookingFor($secondVisitor, 'Visitor Two Private Booking');

        $this->assertNotSame($firstVisitor->id, $secondVisitor->id);

        $this->actingAs($secondVisitor, 'web')
            ->get(route('customer.bookings.index'))
            ->assertOk()
            ->assertSee('Visitor Two Private Booking')
            ->assertDontSee('Visitor One Private Booking');

        $this->get(route('customer.bookings.show', $firstBooking))->assertNotFound();
        $this->get(route('customer.bookings.show', $secondBooking))->assertOk();
    }

    public function test_demo_mode_blocks_web_and_api_registration_password_reset_and_verification_resend(): void
    {
        $email = 'demo-block-'.Str::uuid().'@example.test';

        $this->get(route('register'))->assertNotFound();
        $this->post(route('register.store'), [
            'name' => 'Blocked registration',
            'email' => $email,
            'password' => 'SecureDemoPass123!',
            'password_confirmation' => 'SecureDemoPass123!',
        ])->assertNotFound();
        $this->get(route('password.request'))->assertNotFound();
        $this->post(route('password.email'), ['email' => $email])->assertNotFound();
        $this->get(route('password.reset', 'fake-token').'?email='.$email)->assertNotFound();
        $this->post(route('password.update'), [
            'email' => $email,
            'token' => 'fake-token',
            'password' => 'AnotherSecurePass123!',
            'password_confirmation' => 'AnotherSecurePass123!',
        ])->assertNotFound();
        $this->post('/api/v1/register', [
            'name' => 'Blocked API registration',
            'email' => $email,
            'password' => 'SecureDemoPass123!',
        ])->assertNotFound();

        $demoUser = $this->makeDemoUser('demo-resend-'.Str::uuid().'@demo.invalid');
        $this->actingAs($demoUser, 'web')
            ->post(route('verification.send'))
            ->assertNotFound();

        $this->assertSame(0, DB::table('password_reset_tokens')->where('email', $email)->count());
        Notification::assertNothingSent();
        Mail::assertNothingOutgoing();
    }

    public function test_demo_accounts_cannot_change_password_or_obtain_sanctum_tokens(): void
    {
        $demoUser = $this->makeDemoUser('demo-protected-'.Str::uuid().'@demo.invalid', 'KnownTestPassword123!');

        $this->actingAs($demoUser, 'web')->get(route('password.change'))->assertForbidden();
        $this->put(route('password.change.update'), [
            'current_password' => 'KnownTestPassword123!',
            'password' => 'DifferentTestPassword123!',
            'password_confirmation' => 'DifferentTestPassword123!',
        ])->assertForbidden();

        $this->post('/api/v1/login', [
            'email' => $demoUser->email,
            'password' => 'KnownTestPassword123!',
        ])->assertNotFound();

        $this->assertSame(0, $demoUser->tokens()->count());
        $this->assertTrue(Hash::check('KnownTestPassword123!', $demoUser->fresh()->password));
    }

    public function test_demo_mode_rejects_shared_customer_and_staff_sessions(): void
    {
        $sharedCustomer = $this->makeUser('customer');
        $staff = $this->makeUser('staff');

        $this->actingAs($sharedCustomer, 'web')
            ->get(route('customer.bookings.index'))
            ->assertForbidden();

        $this->post(route('logout'))->assertRedirect(route('spaces.index'));
        $this->assertGuest('web');

        $this->from(route('login'))->post(route('login.store'), [
            'email' => $staff->email,
            'password' => 'VerySecure123!',
        ])->assertSessionHasErrors('email');
        $this->assertGuest('web');

        config(['demo.enabled' => false]);
        $this->post(route('login.store'), [
            'email' => $staff->email,
            'password' => 'VerySecure123!',
        ])->assertRedirect(route('staff.dashboard'));
        config(['demo.enabled' => true]);

        $this->get(route('staff.dashboard'))->assertForbidden();

        $this->post('/api/v1/login', [
            'email' => $sharedCustomer->email,
            'password' => 'VerySecure123!',
        ])->assertNotFound();
    }

    public function test_demo_creation_is_rate_limited_and_stops_at_configured_account_cap(): void
    {
        config(['demo.max_accounts' => 1]);

        $this->post(route('demo.session'))->assertRedirect(route('spaces.index'));
        $this->assertSame(1, User::query()->where('email', 'like', 'demo-%@demo.invalid')->count());

        $this->post(route('logout'));
        $this->withSession([])->post(route('demo.session'))->assertServiceUnavailable();
        $this->assertSame(1, User::query()->where('email', 'like', 'demo-%@demo.invalid')->count());

        config(['demo.max_accounts' => 100]);
        Cache::store('array')->flush();
        for ($index = 0; $index < 5; $index++) {
            $this->withSession([])->post(route('demo.session'))->assertRedirect(route('spaces.index'));
            $this->post(route('logout'));
        }

        $this->withSession([])->post(route('demo.session'))
            ->assertTooManyRequests()
            ->assertHeader('Retry-After');
    }

    public function test_demo_mode_does_not_block_project_owner_authentication(): void
    {
        $owner = User::query()->create([
            'name' => 'Demo Owner',
            'email' => 'owner-'.Str::uuid().'@example.test',
            'password' => 'OwnerSecurePassword123!',
            'role' => 'admin',
        ]);
        $owner->markEmailAsVerified();
        config(['demo.owner_email' => $owner->email]);

        $this->post(route('login.store'), [
            'email' => $owner->email,
            'password' => 'OwnerSecurePassword123!',
        ])->assertRedirect(route('admin.dashboard'));

        $this->assertAuthenticatedAs($owner, 'web');
        $this->get(route('admin.dashboard'))->assertOk();
        $this->get(route('password.change'))->assertOk();
    }

    private function makeDemoUser(string $email, string $password = 'UnusedRandomDemoPassword987!'): User
    {
        $user = User::query()->create([
            'name' => 'زائر تجريبي',
            'email' => $email,
            'password' => $password,
            'role' => 'customer',
        ]);
        $user->markEmailAsVerified();

        return $user;
    }

    private function makeUser(string $role): User
    {
        $user = User::query()->create([
            'name' => ucfirst($role).' account',
            'email' => $role.'-'.Str::uuid().'@example.test',
            'password' => 'VerySecure123!',
            'role' => $role,
        ]);
        $user->markEmailAsVerified();

        return $user;
    }

    private function bookingFor(User $customer, string $spaceTitle): Booking
    {
        $space = Space::query()->create([
            'title' => $spaceTitle,
            'description' => 'Demo isolation fixture',
            'location' => 'Test only',
            'price_per_hour' => '25.00',
            'capacity' => 2,
            'status' => 'available',
            'created_by' => $customer->id,
        ]);

        return Booking::query()->create([
            'user_id' => $customer->id,
            'space_id' => $space->id,
            'start_time' => now()->addDays(5)->setTime(10, 0),
            'end_time' => now()->addDays(5)->setTime(11, 0),
            'total_amount' => '25.00',
            'currency' => 'USD',
            'status' => BookingStatus::Confirmed,
        ]);
    }
}
