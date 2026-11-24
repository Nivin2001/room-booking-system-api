<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\TestCase as LaravelTestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Route;
use RuntimeException;

class ApiAuthenticationMySqlTest extends LaravelTestCase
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
        ]);
        DB::purge('mysql');

        $connection = DB::connection('mysql');
        if ($connection->getDriverName() !== 'mysql'
            || $connection->selectOne('SELECT DATABASE() AS db')->db !== 'room_booking_refund_test') {
            throw new RuntimeException('The active test connection is not room_booking_refund_test.');
        }

        foreach (['users', 'personal_access_tokens'] as $table) {
            if (! Schema::connection('mysql')->hasTable($table)) {
                throw new RuntimeException("Required test table is missing: {$table}.");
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

        DB::disconnect('mysql');
        parent::tearDown();
    }

    public function test_api_login_returns_a_token_without_exposing_password_fields(): void
    {
        $this->assertSame(1440, config('sanctum.expiration'));
        $user = $this->makeUser();

        $this->postJson('/api/v1/login', [
            'email' => $user->email,
            'password' => 'VerySecure123!',
        ])->assertOk()
            ->assertJsonPath('user.id', $user->id)
            ->assertJsonMissingPath('user.password')
            ->assertJsonMissingPath('user.remember_token')
            ->assertJsonStructure(['token', 'user' => ['id', 'name', 'email', 'role']]);
    }

    public function test_a_valid_personal_access_token_can_access_customer_api(): void
    {
        $user = $this->makeUser();
        $token = $user->createToken('valid-device')->plainTextToken;

        $this->withToken($token)
            ->getJson('/api/v1/customer/bookings')
            ->assertOk();
    }

    public function test_an_expired_personal_access_token_is_rejected(): void
    {
        $user = $this->makeUser();
        $accessToken = $user->createToken('expired-device');
        $accessToken->accessToken->forceFill([
            'created_at' => now()->subMinutes(1441),
        ])->save();

        $this->withToken($accessToken->plainTextToken)
            ->getJson('/api/v1/customer/bookings')
            ->assertUnauthorized();
    }

    public function test_logout_revokes_only_the_current_personal_access_token(): void
    {
        $user = $this->makeUser();
        $current = $user->createToken('current-device');
        $otherDevice = $user->createToken('other-device');

        $this->withToken($current->plainTextToken)
            ->postJson('/api/v1/logout')
            ->assertOk();

        $this->assertDatabaseMissing('personal_access_tokens', ['id' => $current->accessToken->id]);
        $this->assertDatabaseHas('personal_access_tokens', ['id' => $otherDevice->accessToken->id]);

        $this->app['auth']->forgetGuards();
        $this->withToken($current->plainTextToken)
            ->getJson('/api/v1/customer/bookings')
            ->assertUnauthorized();

        $this->app['auth']->forgetGuards();
        $this->withToken($otherDevice->plainTextToken)
            ->getJson('/api/v1/customer/bookings')
            ->assertOk();
    }

    public function test_stateful_session_logout_invalidates_session_without_revoking_tokens(): void
    {
        $user = $this->makeUser();
        $personalToken = $user->createToken('preserved-device')->accessToken;

        Route::middleware(['web', 'auth:sanctum'])->post(
            '/__tests/stateful-logout',
            [\App\Http\Controllers\API\AuthController::class, 'logout']
        );

        $this->actingAs($user, 'web')->withSession([
            '_token' => 'old-csrf-token',
            'session-marker' => 'present',
        ]);
        $oldSessionId = $this->app['session']->getId();
        $oldCsrfToken = $this->app['session']->token();

        $this->postJson('/__tests/stateful-logout')->assertOk();

        $this->assertGuest('web');
        $this->assertNotSame($oldSessionId, $this->app['session']->getId());
        $this->assertNotSame($oldCsrfToken, $this->app['session']->token());
        $this->assertDatabaseHas('personal_access_tokens', ['id' => $personalToken->id]);
    }

    public function test_invalid_or_revoked_token_cannot_access_protected_api(): void
    {
        $user = $this->makeUser();
        $accessToken = $user->createToken('revoked-device');
        $token = $accessToken->plainTextToken;
        $accessToken->accessToken->delete();

        $this->withToken($token)
            ->getJson('/api/v1/customer/bookings')
            ->assertUnauthorized();
    }

    public function test_authentication_and_role_middleware_remain_enforced(): void
    {
        $this->getJson('/api/v1/customer/bookings')->assertUnauthorized();

        $customer = $this->makeUser();
        $token = $customer->createToken('customer-device')->plainTextToken;

        $this->withToken($token)
            ->getJson('/api/v1/admin/dashboard')
            ->assertForbidden();
    }

    public function test_api_login_failure_is_generic_for_unknown_email_and_wrong_password(): void
    {
        $user = $this->makeUser();
        $expected = ['message' => 'Invalid credentials'];

        $this->postJson('/api/v1/login', [
            'email' => $user->email,
            'password' => 'WrongPassword123!',
        ])->assertUnauthorized()->assertExactJson($expected);

        $this->postJson('/api/v1/login', [
            'email' => 'unknown-'.bin2hex(random_bytes(6)).'@example.test',
            'password' => 'WrongPassword123!',
        ])->assertUnauthorized()->assertExactJson($expected);
    }

    public function test_api_login_is_rate_limited(): void
    {
        $email = 'api-login-limit-'.bin2hex(random_bytes(6)).'@example.test';
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.31']);

        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->postJson('/api/v1/login', [
                'email' => $email,
                'password' => 'WrongPassword123!',
            ])->assertUnauthorized();
        }

        $this->postJson('/api/v1/login', [
            'email' => $email,
            'password' => 'WrongPassword123!',
        ])->assertTooManyRequests();
    }

    public function test_api_login_email_limiter_normalizes_case_across_ips(): void
    {
        $email = 'api-case-limit-'.bin2hex(random_bytes(6)).'@example.test';

        for ($attempt = 1; $attempt <= 10; $attempt++) {
            $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.'.(70 + $attempt)])
                ->postJson('/api/v1/login', [
                    'email' => $attempt % 2 === 0 ? strtoupper($email) : $email,
                    'password' => 'WrongPassword123!',
                ])->assertUnauthorized();
        }

        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.90'])
            ->postJson('/api/v1/login', [
                'email' => strtoupper($email),
                'password' => 'WrongPassword123!',
            ])->assertTooManyRequests()
            ->assertHeader('Retry-After');
    }

    public function test_api_registration_email_limiter_normalizes_case_across_ips(): void
    {
        $email = 'api-register-case-'.bin2hex(random_bytes(6)).'@example.test';

        for ($attempt = 1; $attempt <= 3; $attempt++) {
            $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.'.(70 + $attempt)])
                ->postJson('/api/v1/register', [
                    'name' => 'Rate limit user',
                    'email' => $attempt % 2 === 0 ? strtoupper($email) : $email,
                    'password' => 'short',
                ])->assertUnprocessable()
                ->assertJsonValidationErrors('password');
        }

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.90'])
            ->postJson('/api/v1/register', [
                'name' => 'Rate limit user',
                'email' => strtoupper($email),
                'password' => 'short',
            ])->assertTooManyRequests()
            ->assertHeader('Retry-After');
    }

    public function test_api_registration_is_rate_limited_per_ip(): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.32']);

        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->postJson('/api/v1/register', [
                'name' => 'Rate limited API user',
                'email' => 'api-register-'.bin2hex(random_bytes(8)).'@example.test',
                'password' => 'VerySecure123!',
            ])->assertOk();
        }

        $this->postJson('/api/v1/register', [
            'name' => 'Rate limited API user',
            'email' => 'api-register-blocked-'.bin2hex(random_bytes(8)).'@example.test',
            'password' => 'VerySecure123!',
        ])->assertTooManyRequests();
    }

    public function test_api_registration_rejects_passwords_shorter_than_eight_characters(): void
    {
        $email = 'api-short-password-'.bin2hex(random_bytes(6)).'@example.test';

        $this->postJson('/api/v1/register', [
            'name' => 'Short password user',
            'email' => $email,
            'password' => 'short7',
        ])->assertUnprocessable()->assertJsonValidationErrors('password');

        $this->assertDatabaseMissing('users', ['email' => $email]);
    }

    public function test_api_registration_ignores_submitted_role_and_does_not_expose_sensitive_fields(): void
    {
        $email = 'api-role-check-'.bin2hex(random_bytes(6)).'@example.test';

        $response = $this->postJson('/api/v1/register', [
            'name' => 'API customer',
            'email' => $email,
            'password' => 'VerySecure123!',
            'role' => 'admin',
        ]);

        $response->assertOk()
            ->assertJsonPath('user.role', 'customer')
            ->assertJsonMissingPath('user.password')
            ->assertJsonMissingPath('user.remember_token')
            ->assertJsonStructure(['token', 'user' => ['id', 'email', 'role']]);
        $this->assertSame('customer', User::query()->where('email', $email)->value('role'));
    }

    public function test_duplicate_api_registration_uses_a_generic_email_error(): void
    {
        $user = $this->makeUser();

        $response = $this->postJson('/api/v1/register', [
            'name' => 'Duplicate API user',
            'email' => $user->email,
            'password' => 'VerySecure123!',
        ]);

        $response->assertUnprocessable()
            ->assertJsonPath('errors.email.0', 'تعذر إنشاء الحساب بهذه البيانات. تحقق منها وحاول مجددًا.')
            ->assertDontSee('already been taken')
            ->assertDontSee($user->email);
    }

    private function makeUser(): User
    {
        return User::query()->create([
            'name' => 'API authentication test user',
            'email' => 'api-auth-'.bin2hex(random_bytes(8)).'@example.test',
            'password' => Hash::make('VerySecure123!'),
            'role' => 'customer',
        ]);
    }
}
