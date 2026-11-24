<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\TestCase as LaravelTestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

class DatabaseSessionInfrastructureMySqlTest extends LaravelTestCase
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
            'session.driver' => 'database',
            'session.connection' => 'mysql',
            'session.table' => 'sessions',
        ]);

        DB::purge('mysql');
        $this->app['session']->forgetDrivers();

        $connection = DB::connection('mysql');
        if ($connection->getDriverName() !== 'mysql'
            || $connection->selectOne('SELECT DATABASE() AS db')->db !== 'room_booking_refund_test') {
            throw new RuntimeException('The active test connection is not room_booking_refund_test.');
        }

        foreach (['users', 'sessions'] as $table) {
            if (! Schema::connection('mysql')->hasTable($table)) {
                throw new RuntimeException("Required test table is missing: {$table}.");
            }
        }

        $sessionColumns = Schema::connection('mysql')->getColumnListing('sessions');
        foreach (['id', 'user_id', 'payload', 'last_activity'] as $column) {
            if (! in_array($column, $sessionColumns, true)) {
                throw new RuntimeException("Required session column is missing: {$column}.");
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

        $this->app['session']->forgetDrivers();
        DB::disconnect('mysql');
        parent::tearDown();
    }

    public function test_web_login_persists_the_session_with_the_authenticated_user_id(): void
    {
        $user = $this->makeUser();

        $response = $this->post('/login', [
            'email' => $user->email,
            'password' => 'VerySecure123!',
        ])->assertRedirect();

        $cookie = $response->getCookie(config('session.cookie'));
        $this->assertNotNull($cookie);
        $this->assertTrue($cookie->isHttpOnly());
        $this->assertSame('lax', $cookie->getSameSite());
        $this->assertSame((bool) config('session.secure'), $cookie->isSecure());
        $this->assertSame(config('session.lifetime') * 60, $cookie->getMaxAge());

        $sessions = DB::table('sessions')->where('user_id', $user->id)->get();

        $this->assertCount(1, $sessions);
        $this->assertNotEmpty($sessions->first()->id);
        $this->assertNotEmpty($sessions->first()->payload);
    }

    public function test_sessions_can_be_scoped_to_a_user_and_exclude_the_current_session(): void
    {
        $user = $this->makeUser();
        $otherUser = $this->makeUser();
        $currentSessionId = 'current-'.bin2hex(random_bytes(12));
        $otherSessionId = 'other-'.bin2hex(random_bytes(12));
        $otherUsersSessionId = 'another-user-'.bin2hex(random_bytes(12));

        $this->insertSession($currentSessionId, $user->id);
        $this->insertSession($otherSessionId, $user->id);
        $this->insertSession($otherUsersSessionId, $otherUser->id);

        $otherSessionIds = DB::table('sessions')
            ->where('user_id', $user->id)
            ->where('id', '!=', $currentSessionId)
            ->pluck('id')
            ->all();

        $this->assertSame([$otherSessionId], $otherSessionIds);
        $this->assertDatabaseHas('sessions', [
            'id' => $otherUsersSessionId,
            'user_id' => $otherUser->id,
        ]);
    }

    private function makeUser(): User
    {
        return User::query()->create([
            'name' => 'Database session test user',
            'email' => 'db-session-'.bin2hex(random_bytes(8)).'@example.test',
            'password' => Hash::make('VerySecure123!'),
            'role' => 'customer',
        ]);
    }

    private function insertSession(string $id, int $userId): void
    {
        DB::table('sessions')->insert([
            'id' => $id,
            'user_id' => $userId,
            'ip_address' => '198.51.100.41',
            'user_agent' => 'Database session infrastructure test',
            'payload' => base64_encode(serialize([])),
            'last_activity' => now()->timestamp,
        ]);
    }
}
