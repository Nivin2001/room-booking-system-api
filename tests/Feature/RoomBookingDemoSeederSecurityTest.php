<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\RoomBookingDemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Tests\TestCase;

class RoomBookingDemoSeederSecurityTest extends TestCase
{
    use RefreshDatabase;

    private const ENV_KEYS = [
        'ROOM_BOOKING_DEMO_ADMIN_EMAIL',
        'ROOM_BOOKING_DEMO_ADMIN_PASSWORD',
        'ROOM_BOOKING_DEMO_STAFF_PASSWORD',
        'ROOM_BOOKING_DEMO_CUSTOMER_PASSWORD',
        'ROOM_BOOKING_DEMO_GUEST_PASSWORD',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->clearDemoEnvironment();
    }

    protected function tearDown(): void
    {
        $this->clearDemoEnvironment();
        parent::tearDown();
    }

    public function test_demo_seeder_creates_customer_and_staff_without_creating_an_admin_by_default(): void
    {
        $staffPassword = Str::random(32);
        $customerPassword = Str::random(32);
        $guestPassword = Str::random(32);
        $this->setEnvironment('ROOM_BOOKING_DEMO_STAFF_PASSWORD', $staffPassword);
        $this->setEnvironment('ROOM_BOOKING_DEMO_CUSTOMER_PASSWORD', $customerPassword);
        $this->setEnvironment('ROOM_BOOKING_DEMO_GUEST_PASSWORD', $guestPassword);

        $this->seed(RoomBookingDemoSeeder::class);

        $this->assertDatabaseHas('users', ['email' => 'staff@room-booking.test', 'role' => 'staff']);
        $this->assertDatabaseHas('users', ['email' => 'customer@room-booking.test', 'role' => 'customer']);
        $this->assertDatabaseHas('users', ['email' => 'guest@room-booking.test', 'role' => 'customer']);
        $this->assertDatabaseMissing('users', ['role' => 'admin']);

        $this->assertTrue(Hash::check($staffPassword, User::whereEmail('staff@room-booking.test')->value('password')));
        $this->assertTrue(Hash::check($customerPassword, User::whereEmail('customer@room-booking.test')->value('password')));
        $this->assertTrue(Hash::check($guestPassword, User::whereEmail('guest@room-booking.test')->value('password')));
    }

    public function test_demo_admin_is_created_only_with_explicit_environment_credentials(): void
    {
        $staffPassword = Str::random(32);
        $customerPassword = Str::random(32);
        $guestPassword = Str::random(32);
        $adminEmail = 'demo-admin@example.test';
        $adminPassword = Str::random(40);
        $this->setEnvironment('ROOM_BOOKING_DEMO_STAFF_PASSWORD', $staffPassword);
        $this->setEnvironment('ROOM_BOOKING_DEMO_CUSTOMER_PASSWORD', $customerPassword);
        $this->setEnvironment('ROOM_BOOKING_DEMO_GUEST_PASSWORD', $guestPassword);
        $this->setEnvironment('ROOM_BOOKING_DEMO_ADMIN_EMAIL', $adminEmail);
        $this->setEnvironment('ROOM_BOOKING_DEMO_ADMIN_PASSWORD', $adminPassword);

        $this->seed(RoomBookingDemoSeeder::class);

        $this->assertDatabaseHas('users', ['email' => $adminEmail, 'role' => 'admin']);
        $this->assertTrue(Hash::check($adminPassword, User::whereEmail($adminEmail)->value('password')));
        $this->assertSame(1, User::where('role', 'admin')->count());
    }

    public function test_seeder_does_not_overwrite_an_existing_demo_account(): void
    {
        $existingPassword = Str::random(32);
        $existingHash = Hash::make($existingPassword);
        User::factory()->create([
            'name' => 'Existing demo customer',
            'email' => 'customer@room-booking.test',
            'role' => 'customer',
            'password' => $existingHash,
            'email_verified_at' => null,
        ]);

        $this->setEnvironment('ROOM_BOOKING_DEMO_STAFF_PASSWORD', Str::random(32));
        $this->setEnvironment('ROOM_BOOKING_DEMO_CUSTOMER_PASSWORD', Str::random(32));
        $this->setEnvironment('ROOM_BOOKING_DEMO_GUEST_PASSWORD', Str::random(32));

        $this->seed(RoomBookingDemoSeeder::class);

        $customer = User::whereEmail('customer@room-booking.test')->firstOrFail();
        $this->assertSame('Existing demo customer', $customer->name);
        $this->assertSame($existingHash, $customer->getRawOriginal('password'));
        $this->assertNull($customer->email_verified_at);
    }

    public function test_partial_admin_credentials_fail_closed(): void
    {
        $this->setEnvironment('ROOM_BOOKING_DEMO_ADMIN_EMAIL', 'demo-admin@example.test');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Set both ROOM_BOOKING_DEMO_ADMIN_EMAIL and ROOM_BOOKING_DEMO_ADMIN_PASSWORD');

        $this->seed(RoomBookingDemoSeeder::class);
    }

    private function setEnvironment(string $key, string $value): void
    {
        putenv("{$key}={$value}");
        $_ENV[$key] = $value;
        $_SERVER[$key] = $value;
    }

    private function clearDemoEnvironment(): void
    {
        foreach (self::ENV_KEYS as $key) {
            putenv($key);
            unset($_ENV[$key], $_SERVER[$key]);
        }
    }
}
