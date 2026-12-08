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
        'DEMO_OWNER_EMAIL',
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

    public function test_demo_seeder_is_idempotent_and_creates_only_non_login_catalog_owner_and_spaces(): void
    {
        $this->seed(RoomBookingDemoSeeder::class);

        $this->assertDatabaseHas('users', ['email' => 'catalog-owner@room-booking.invalid', 'role' => 'customer']);
        $this->assertDatabaseMissing('users', ['email' => 'staff@room-booking.test']);
        $this->assertDatabaseMissing('users', ['email' => 'customer@room-booking.test']);
        $this->assertDatabaseMissing('users', ['email' => 'guest@room-booking.test']);
        $this->assertDatabaseMissing('users', ['role' => 'admin']);
        $this->assertDatabaseCount('spaces', 4);
        $this->assertDatabaseCount('bookings', 0);
        $this->assertDatabaseCount('payments', 0);

        $this->seed(RoomBookingDemoSeeder::class);

        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseCount('spaces', 4);
        $this->assertDatabaseCount('bookings', 0);
        $this->assertDatabaseCount('payments', 0);
    }

    public function test_project_owner_requires_explicit_matching_email_and_secret(): void
    {
        $adminEmail = 'demo-admin@example.test';
        $adminPassword = Str::random(40);
        $this->setEnvironment('ROOM_BOOKING_DEMO_ADMIN_EMAIL', $adminEmail);
        $this->setEnvironment('ROOM_BOOKING_DEMO_ADMIN_PASSWORD', $adminPassword);
        $this->setEnvironment('DEMO_OWNER_EMAIL', $adminEmail);

        $this->seed(RoomBookingDemoSeeder::class);

        $this->assertDatabaseHas('users', ['email' => $adminEmail, 'role' => 'admin']);
        $this->assertTrue(Hash::check($adminPassword, User::whereEmail($adminEmail)->value('password')));
        $this->assertSame(1, User::where('role', 'admin')->count());
        $this->assertSame(4, \App\Models\Space::query()->where('created_by', User::whereEmail($adminEmail)->value('id'))->count());
    }

    public function test_seeder_does_not_overwrite_existing_catalog_owner_credentials(): void
    {
        $existingPassword = Str::random(32);
        $existingHash = Hash::make($existingPassword);
        User::factory()->create([
            'name' => 'Existing catalog owner',
            'email' => 'catalog-owner@room-booking.invalid',
            'role' => 'customer',
            'password' => $existingHash,
            'email_verified_at' => null,
        ]);

        $this->seed(RoomBookingDemoSeeder::class);

        $catalogOwner = User::whereEmail('catalog-owner@room-booking.invalid')->firstOrFail();
        $this->assertSame('Existing catalog owner', $catalogOwner->name);
        $this->assertSame($existingHash, $catalogOwner->getRawOriginal('password'));
        $this->assertNull($catalogOwner->email_verified_at);
    }

    public function test_partial_admin_credentials_fail_closed(): void
    {
        $this->setEnvironment('ROOM_BOOKING_DEMO_ADMIN_EMAIL', 'demo-admin@example.test');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Set both ROOM_BOOKING_DEMO_ADMIN_EMAIL and ROOM_BOOKING_DEMO_ADMIN_PASSWORD');

        $this->seed(RoomBookingDemoSeeder::class);
    }

    public function test_admin_email_mismatch_fails_before_any_seeded_user_is_written(): void
    {
        $this->setEnvironment('ROOM_BOOKING_DEMO_ADMIN_EMAIL', 'admin@example.test');
        $this->setEnvironment('ROOM_BOOKING_DEMO_ADMIN_PASSWORD', Str::random(40));
        $this->setEnvironment('DEMO_OWNER_EMAIL', 'different@example.test');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('ROOM_BOOKING_DEMO_ADMIN_EMAIL must match DEMO_OWNER_EMAIL.');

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
