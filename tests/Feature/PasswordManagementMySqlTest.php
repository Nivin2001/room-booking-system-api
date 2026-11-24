<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\TestCase as LaravelTestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

class PasswordManagementMySqlTest extends LaravelTestCase
{
    private bool $transactionStarted = false;

    protected string $initialPassword = 'CurrentPass123!';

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
            'session.driver' => 'database',
            'session.connection' => 'mysql',
            'session.table' => 'sessions',
            'mail.default' => 'array',
        ]);
        app('cache')->store('array')->flush();
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.'.random_int(1, 254)]);

        DB::purge('mysql');
        $this->app['session']->forgetDrivers();

        $connection = DB::connection('mysql');
        if ($connection->getDriverName() !== 'mysql'
            || $connection->selectOne('SELECT DATABASE() AS db')->db !== 'room_booking_refund_test') {
            throw new RuntimeException('The active test connection is not room_booking_refund_test.');
        }

        foreach (['users', 'sessions', 'password_reset_tokens', 'personal_access_tokens'] as $table) {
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

        $this->app['session']->forgetDrivers();
        DB::disconnect('mysql');
        parent::tearDown();
    }

    public function test_forgot_password_form_is_available_and_linked_from_login(): void
    {
        $this->get('/forgot-password')
            ->assertOk()
            ->assertSee('name="_token"', false)
            ->assertSee('name="email"', false);

        $this->get('/login')->assertOk()->assertSee(route('password.request'));
    }

    public function test_reset_link_is_sent_with_the_same_public_response_for_known_and_unknown_email(): void
    {
        $user = $this->makeUser();
        $message = 'إذا كان البريد مرتبطًا بحساب، فستصلك رسالة تتضمن رابط إعادة تعيين كلمة المرور.';

        $knownResponse = $this->from(route('password.request'))
            ->post(route('password.email'), ['email' => $user->email]);
        $knownResponse->assertRedirect(route('password.request'))
            ->assertSessionHas('status', $message);
        Notification::assertSentTo($user, \Illuminate\Auth\Notifications\ResetPassword::class);

        $unknownResponse = $this->from(route('password.request'))
            ->post(route('password.email'), ['email' => 'unknown-'.bin2hex(random_bytes(6)).'@example.test']);
        $unknownResponse->assertRedirect(route('password.request'))
            ->assertSessionHas('status', $message);
    }

    public function test_forgot_password_is_rate_limited(): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.61']);
        $email = 'missing-'.bin2hex(random_bytes(6)).'@example.test';

        for ($attempt = 1; $attempt <= 3; $attempt++) {
            $this->from(route('password.request'))
                ->post(route('password.email'), ['email' => $email])
                ->assertRedirect(route('password.request'));
        }

        $this->from(route('password.request'))
            ->post(route('password.email'), ['email' => $email])
            ->assertTooManyRequests();
    }

    public function test_reset_password_submission_is_rate_limited_without_consuming_a_broker_token(): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.81']);
        $email = 'reset-limit-'.bin2hex(random_bytes(6)).'@example.test';

        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->post(route('password.update'), [
                'token' => 'invalid-reset-token-'.$attempt,
                'email' => $attempt % 2 === 0 ? strtoupper($email) : $email,
                'password' => 'ResetPassword123!',
                'password_confirmation' => 'ResetPassword123!',
            ])->assertSessionHasErrors('email');
        }

        $this->post(route('password.update'), [
            'token' => 'invalid-reset-token-final',
            'email' => strtoupper($email),
            'password' => 'ResetPassword123!',
            'password_confirmation' => 'ResetPassword123!',
        ])->assertTooManyRequests()
            ->assertHeader('Retry-After');

        $this->assertDatabaseMissing('password_reset_tokens', ['email' => $email]);
    }

    public function test_expired_and_invalid_reset_tokens_are_rejected(): void
    {
        $user = $this->makeUser();
        $expiredToken = Password::broker()->createToken($user);
        DB::table('password_reset_tokens')->where('email', $user->email)->update([
            'created_at' => now()->subMinutes(config('auth.passwords.users.expire') + 1),
        ]);

        $this->post(route('password.update'), [
            'token' => $expiredToken,
            'email' => $user->email,
            'password' => 'NewPassword123!',
            'password_confirmation' => 'NewPassword123!',
        ])->assertSessionHasErrors('email');

        $this->post(route('password.update'), [
            'token' => 'invalid-reset-token',
            'email' => $user->email,
            'password' => 'NewPassword123!',
            'password_confirmation' => 'NewPassword123!',
        ])->assertSessionHasErrors('email');

        $this->assertTrue(Hash::check($this->initialPassword, $user->fresh()->password));
    }

    public function test_login_regenerates_a_preexisting_guest_session_id(): void
    {
        $user = $this->makeUser();
        $oldSessionId = 'prelogin-'.bin2hex(random_bytes(12));
        $this->insertSessionRecord($oldSessionId, null, ['_token' => bin2hex(random_bytes(20))]);

        $response = $this->withCookie(config('session.cookie'), $oldSessionId)
            ->post('/login', [
                'email' => $user->email,
                'password' => $this->initialPassword,
            ]);

        $response->assertRedirect(route('verification.notice'));
        $newCookie = $response->getCookie(config('session.cookie'));
        $this->assertNotNull($newCookie);
        $this->assertNotSame($oldSessionId, $newCookie->getValue());
        $this->assertDatabaseHas('sessions', ['id' => $oldSessionId, 'user_id' => null]);
        $this->assertDatabaseHas('sessions', [
            'id' => $newCookie->getValue(),
            'user_id' => $user->id,
        ]);

        $this->resetRequestContext();
        $this->withCookie(config('session.cookie'), $oldSessionId)
            ->get('/my-bookings')
            ->assertRedirect(route('login'));
    }

    public function test_registration_regenerates_a_preexisting_guest_session_id(): void
    {
        $oldSessionId = 'preregister-'.bin2hex(random_bytes(12));
        $email = 'session-fixation-'.bin2hex(random_bytes(8)).'@example.test';
        $this->insertSessionRecord($oldSessionId, null, ['_token' => bin2hex(random_bytes(20))]);

        $response = $this->withCookie(config('session.cookie'), $oldSessionId)
            ->post('/register', [
                'name' => 'Session fixation registration',
                'email' => $email,
                'password' => 'VerySecure123!',
                'password_confirmation' => 'VerySecure123!',
            ]);

        $response->assertRedirect(route('verification.notice'));
        $newCookie = $response->getCookie(config('session.cookie'));
        $this->assertNotNull($newCookie);
        $this->assertNotSame($oldSessionId, $newCookie->getValue());
        $this->assertDatabaseHas('sessions', ['id' => $oldSessionId, 'user_id' => null]);
        $this->assertDatabaseHas('sessions', [
            'id' => $newCookie->getValue(),
            'user_id' => User::query()->where('email', $email)->value('id'),
        ]);

        $this->resetRequestContext();
        $this->withCookie(config('session.cookie'), $oldSessionId)
            ->get('/my-bookings')
            ->assertRedirect(route('login'));
    }

    public function test_reset_token_is_single_use_and_reset_revokes_tokens_and_all_old_sessions(): void
    {
        $user = $this->makeUser();
        $otherUser = $this->makeUser();
        $userPlainToken = $user->createToken('reset-device')->plainTextToken;
        $userToken = $user->tokens()->latest('id')->firstOrFail();
        $otherUserPlainToken = $otherUser->createToken('other-device')->plainTextToken;
        $otherUserToken = $otherUser->tokens()->latest('id')->firstOrFail();
        $oldSessionId = $this->loginAndGetSessionId($user);
        $secondOldSessionId = $this->cloneSessionForUser($oldSessionId, $user->id);
        $otherUsersSessionId = $this->insertSession($otherUser->id);
        $resetToken = Password::broker()->createToken($user);

        // The reset endpoint is for a guest. Discard the test guard's cached
        // identity while retaining the persisted old-session fixture.
        $this->resetRequestContext();
        $this->withCookie(config('session.cookie'), 'reset-guest-'.bin2hex(random_bytes(12)))
            ->post(route('password.update'), [
            'token' => $resetToken,
            'email' => $user->email,
            'password' => 'ResetPass123!',
            'password_confirmation' => 'ResetPass123!',
        ])->assertRedirect(route('login'));

        $this->assertTrue(Hash::check('ResetPass123!', $user->fresh()->password));
        $this->assertDatabaseMissing('personal_access_tokens', ['id' => $userToken->id]);
        $this->assertDatabaseHas('personal_access_tokens', ['id' => $otherUserToken->id]);
        $this->assertGuest('web');
        $this->assertDatabaseMissing('sessions', ['id' => $oldSessionId]);
        $this->assertDatabaseMissing('sessions', ['id' => $secondOldSessionId]);
        $this->assertDatabaseHas('sessions', [
            'id' => $otherUsersSessionId,
            'user_id' => $otherUser->id,
        ]);
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => $user->email]);
        $this->assertGuest('web');

        $this->resetRequestContext();
        $this->withCookie(config('session.cookie'), 'replay-guest-'.bin2hex(random_bytes(12)))
            ->post(route('password.update'), [
                'token' => $resetToken,
                'email' => $user->email,
                'password' => 'AnotherPass123!',
                'password_confirmation' => 'AnotherPass123!',
            ])->assertRedirect();
        $this->assertTrue(Hash::check('ResetPass123!', $user->fresh()->password));

        $this->resetRequestContext();
        $this->withCookie(config('session.cookie'), $oldSessionId)
            ->get('/change-password')
            ->assertRedirect(route('login'));
        $this->resetRequestContext();
        $this->withCookie(config('session.cookie'), $secondOldSessionId)
            ->get('/change-password')
            ->assertRedirect(route('login'));
        $this->resetRequestContext();
        $this->withToken($userPlainToken)->getJson('/api/v1/customer/bookings')->assertUnauthorized();
        $this->app['auth']->forgetGuards();
        $this->withToken($otherUserPlainToken)->getJson('/api/v1/customer/bookings')->assertOk();
        $this->assertDatabaseMissing('personal_access_tokens', ['id' => $userToken->id]);
        $this->assertDatabaseHas('personal_access_tokens', ['id' => $otherUserToken->id]);
    }

    public function test_change_password_rejects_an_incorrect_current_password(): void
    {
        $user = $this->makeUser();
        $sessionId = $this->loginAndGetSessionId($user);
        $token = $user->createToken('preserved-token')->accessToken;

        $this->resetRequestContext();
        $this->withCookie(config('session.cookie'), $sessionId)
            ->put(route('password.change.update'), [
                'current_password' => 'WrongCurrent123!',
                'password' => 'NewPassword123!',
                'password_confirmation' => 'NewPassword123!',
            ])->assertRedirect();

        $this->assertTrue(Hash::check($this->initialPassword, $user->fresh()->password));
        $this->assertDatabaseHas('personal_access_tokens', ['id' => $token->id]);
    }

    public function test_change_password_is_rate_limited(): void
    {
        $user = $this->makeUser();
        $sessionId = $this->loginAndGetSessionId($user);
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.73']);

        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->withCookie(config('session.cookie'), $sessionId)
                ->put(route('password.change.update'), [
                    'current_password' => 'WrongCurrent123!',
                    'password' => 'NewPassword123!',
                    'password_confirmation' => 'NewPassword123!',
                ])->assertRedirect();
        }

        $this->withCookie(config('session.cookie'), $sessionId)
            ->put(route('password.change.update'), [
                'current_password' => 'WrongCurrent123!',
                'password' => 'NewPassword123!',
                'password_confirmation' => 'NewPassword123!',
            ])->assertTooManyRequests();
    }

    public function test_change_password_account_limit_survives_ip_changes_and_isolated_per_user(): void
    {
        $user = $this->makeUser();
        $otherUser = $this->makeUser();
        $sessionId = $this->loginAndGetSessionId($user);

        for ($attempt = 1; $attempt <= 10; $attempt++) {
            $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.'.(40 + $attempt)])
                ->withCookie(config('session.cookie'), $sessionId)
                ->put(route('password.change.update'), [
                    'current_password' => 'WrongCurrent123!',
                    'password' => 'NewPassword123!',
                    'password_confirmation' => 'NewPassword123!',
                ])->assertSessionHasErrors('current_password');
        }

        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.90'])
            ->withCookie(config('session.cookie'), $sessionId)
            ->put(route('password.change.update'), [
                'current_password' => 'WrongCurrent123!',
                'password' => 'NewPassword123!',
                'password_confirmation' => 'NewPassword123!',
            ])->assertTooManyRequests()
            ->assertHeader('Retry-After');

        $userKey = md5('password-change'.'password-change:account:'.hash('sha256', (string) $user->id));
        $otherUserKey = md5('password-change'.'password-change:account:'.hash('sha256', (string) $otherUser->id));
        $this->assertTrue(RateLimiter::tooManyAttempts($userKey, 10));
        $this->assertFalse(RateLimiter::tooManyAttempts($otherUserKey, 10));
    }

    public function test_change_password_preserves_current_session_and_revokes_other_sessions_and_tokens(): void
    {
        $user = $this->makeUser();
        $otherUser = $this->makeUser();
        $userPlainToken = $user->createToken('change-device-one')->plainTextToken;
        $userToken = $user->tokens()->latest('id')->firstOrFail();
        $secondUserPlainToken = $user->createToken('change-device-two')->plainTextToken;
        $secondUserToken = $user->tokens()->latest('id')->firstOrFail();
        $otherUserPlainToken = $otherUser->createToken('unrelated-device')->plainTextToken;
        $otherUserToken = $otherUser->tokens()->latest('id')->firstOrFail();
        $currentSessionId = $this->loginAndGetSessionId($user);
        $oldCsrfToken = $this->sessionCsrfToken($currentSessionId);
        $otherSessionId = $this->cloneSessionForUser($currentSessionId, $user->id);
        $otherUsersSessionId = $this->insertSession($otherUser->id);

        $this->resetRequestContext();
        $response = $this->withCookie(config('session.cookie'), $currentSessionId)
            ->put(route('password.change.update'), [
                'current_password' => $this->initialPassword,
                'password' => 'ChangedPass123!',
                'password_confirmation' => 'ChangedPass123!',
            ]);

        $response->assertRedirect(route('password.change'));

        $newSessionCookie = $response->getCookie(config('session.cookie'));
        $this->assertNotNull($newSessionCookie);
        $newSessionId = $newSessionCookie->getValue();
        $this->assertNotSame($currentSessionId, $newSessionId);
        $this->assertNotSame($oldCsrfToken, $this->sessionCsrfToken($newSessionId));
        $this->assertDatabaseHas('sessions', ['id' => $newSessionId, 'user_id' => $user->id]);
        $this->assertDatabaseMissing('sessions', ['id' => $currentSessionId]);
        $this->assertDatabaseMissing('sessions', ['id' => $otherSessionId]);
        $this->assertDatabaseHas('sessions', ['id' => $otherUsersSessionId, 'user_id' => $otherUser->id]);
        $this->assertDatabaseMissing('personal_access_tokens', ['id' => $userToken->id]);
        $this->assertDatabaseMissing('personal_access_tokens', ['id' => $secondUserToken->id]);
        $this->assertDatabaseHas('personal_access_tokens', ['id' => $otherUserToken->id]);

        $this->resetRequestContext();
        $this->withCookie(config('session.cookie'), $otherSessionId)
            ->get('/change-password')
            ->assertRedirect(route('login'));
        $this->resetRequestContext();
        $this->withCookie(config('session.cookie'), $newSessionId)
            ->get('/change-password')
            ->assertOk();

        $this->resetRequestContext();
        $this->withToken($userPlainToken)->getJson('/api/v1/customer/bookings')->assertUnauthorized();
        $this->app['auth']->forgetGuards();
        $this->withToken($secondUserPlainToken)->getJson('/api/v1/customer/bookings')->assertUnauthorized();
        $this->app['auth']->forgetGuards();
        $this->withToken($otherUserPlainToken)->getJson('/api/v1/customer/bookings')->assertOk();

    }

    public function test_a_deleted_old_session_cookie_is_unauthenticated_on_a_later_request(): void
    {
        $user = $this->makeUser();
        $sessionId = $this->loginAndGetSessionId($user);

        $this->resetRequestContext();
        $this->withCookie(config('session.cookie'), $sessionId)
            ->get('/change-password')
            ->assertOk();

        DB::table('sessions')->where('id', $sessionId)->delete();
        $this->resetRequestContext();

        $this->withCookie(config('session.cookie'), $sessionId)
            ->get('/change-password')
            ->assertRedirect(route('login'));
    }

    public function test_change_password_route_requires_authentication_and_forms_include_csrf_fields(): void
    {
        $this->get('/change-password')->assertRedirect(route('login'));

        $this->get('/reset-password/sample-token?email=user%40example.test')
            ->assertOk()
            ->assertSee('name="_token"', false)
            ->assertSee('name="token"', false);

        $user = $this->makeUser();
        $sessionId = $this->loginAndGetSessionId($user);
        $this->resetRequestContext();
        $this->withCookie(config('session.cookie'), $sessionId)
            ->get('/change-password')
            ->assertOk()
            ->assertSee('name="_token"', false)
            ->assertSee('name="current_password"', false);
    }

    private function makeUser(): User
    {
        return User::query()->create([
            'name' => 'Password management test user',
            'email' => 'password-test-'.bin2hex(random_bytes(8)).'@example.test',
            'password' => Hash::make($this->initialPassword),
            'role' => 'customer',
        ]);
    }

    private function loginAndGetSessionId(User $user): string
    {
        $this->resetRequestContext();

        $response = $this->post('/login', [
            'email' => $user->email,
            'password' => $this->initialPassword,
        ])->assertRedirect(route('verification.notice'));

        $cookie = $response->getCookie(config('session.cookie'));
        $this->assertNotNull($cookie);

        $sessionId = $cookie->getValue();
        $this->assertDatabaseHas('sessions', [
            'id' => $sessionId,
            'user_id' => $user->id,
        ]);
        return $sessionId;
    }

    private function cloneSessionForUser(string $sourceSessionId, int $userId): string
    {
        $source = (array) DB::table('sessions')->where('id', $sourceSessionId)->first();
        $this->assertNotEmpty($source);

        $newId = 'parallel-'.bin2hex(random_bytes(16));
        $source['id'] = $newId;
        $source['user_id'] = $userId;
        DB::table('sessions')->insert($source);

        return $newId;
    }

    private function sessionCsrfToken(string $sessionId): ?string
    {
        $payload = DB::table('sessions')->where('id', $sessionId)->value('payload');
        if (! is_string($payload)) {
            return null;
        }

        $sessionData = @unserialize(base64_decode($payload), ['allowed_classes' => false]);

        return is_array($sessionData) && isset($sessionData['_token'])
            ? (string) $sessionData['_token']
            : null;
    }

    private function insertSessionRecord(string $id, ?int $userId, array $data): void
    {
        DB::table('sessions')->insert([
            'id' => $id,
            'user_id' => $userId,
            'ip_address' => '198.51.100.72',
            'user_agent' => 'Authentication regression test',
            'payload' => base64_encode(serialize($data)),
            'last_activity' => now()->timestamp,
        ]);
    }

    private function insertSession(int $userId): string
    {
        $id = 'unrelated-'.bin2hex(random_bytes(16));
        $this->insertSessionRecord($id, $userId, []);

        return $id;
    }

    private function resetRequestContext(): void
    {
        $this->app['session']->forgetDrivers();
        $this->app->forgetInstance('session.store');
        $this->app['auth']->forgetGuards();
        $this->app->forgetInstance('auth.driver');
        $this->app['auth']->shouldUse('web');
        $this->defaultCookies = [];
    }
}
