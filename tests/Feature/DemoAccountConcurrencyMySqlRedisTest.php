<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\TestCase as LaravelTestCase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

class DemoAccountConcurrencyMySqlRedisTest extends LaravelTestCase
{
    private string $marker;

    private string $domain;

    private string $cachePrefix;

    private string $lockName;

    private string $workerDirectory;

    private string $gateFile;

    private int $workerSequence = 0;

    /** @var array<int, array{process:resource,stdin:resource,stdout:resource,stderr:resource}> */
    private array $workers = [];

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
            throw new RuntimeException('Cached configuration is prohibited for local Demo concurrency tests.');
        }

        $this->marker = bin2hex(random_bytes(8));
        $this->domain = 'demo-'.$this->marker.'.invalid';
        $this->cachePrefix = 'demo-concurrency-'.$this->marker.':';
        $this->lockName = 'demo-concurrency:'.$this->marker.':account-provision';
        $this->workerDirectory = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.'demo-concurrency-'.$this->marker;
        if (! mkdir($this->workerDirectory, 0700) && ! is_dir($this->workerDirectory)) {
            throw new RuntimeException('Could not create unique worker directory.');
        }
        $this->gateFile = $this->workerDirectory.DIRECTORY_SEPARATOR.'release.gate';

        $mysql = config('database.connections.mysql');
        if (! is_array($mysql) || blank($mysql['username'] ?? null)) {
            throw new RuntimeException('Local MySQL test credentials are unavailable.');
        }

        $mysql['driver'] = 'mysql';
        $mysql['host'] = '127.0.0.1';
        $mysql['port'] = '3306';
        $mysql['database'] = 'room_booking_refund_test';
        $mysql['url'] = null;
        $mysql['unix_socket'] = '';
        $mysql['options'] = $mysql['options'] ?? [];
        unset(
            $mysql['options'][\PDO::MYSQL_ATTR_SSL_CA],
            $mysql['options'][\PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT],
        );

        $localRedis = static function (array $connection): array {
            return array_replace($connection, [
                'url' => null,
                'host' => '127.0.0.1',
                'port' => '6379',
                'username' => null,
                'password' => null,
                'database' => '0',
            ]);
        };

        $redis = config('database.redis');
        config([
            'database.default' => 'mysql',
            'database.connections.mysql' => $mysql,
            'database.redis.client' => 'phpredis',
            'database.redis.default' => $localRedis($redis['default']),
            'database.redis.cache' => $localRedis($redis['cache']),
            'database.redis.options.prefix' => $this->cachePrefix.'raw:',
            'cache.default' => 'redis',
            'cache.prefix' => $this->cachePrefix.'cache:',
            'cache.stores.redis.connection' => 'cache',
            'cache.stores.redis.lock_connection' => 'default',
            'session.driver' => 'array',
            'mail.default' => 'array',
            'queue.default' => 'sync',
            'demo.enabled' => true,
            'demo.max_accounts' => 100,
            'demo.account_email_domain' => $this->domain,
            'demo.account_creation_lock' => $this->lockName,
        ]);

        DB::purge('mysql');
        Redis::purge('default');
        Redis::purge('cache');

        $database = DB::connection('mysql');
        if ($database->getDriverName() !== 'mysql'
            || ($database->selectOne('SELECT DATABASE() AS db')->db ?? null) !== 'room_booking_refund_test'
            || ($database->getConfig()['host'] ?? null) !== '127.0.0.1'
            || (string) ($database->getConfig()['port'] ?? '') !== '3306') {
            throw new RuntimeException('The local test connection is not pinned to room_booking_refund_test.');
        }

        foreach (['users', 'sessions'] as $table) {
            if (! Schema::connection('mysql')->hasTable($table)) {
                throw new RuntimeException("Required isolated test table is missing: {$table}.");
            }
        }

        $pong = Redis::connection('cache')->ping();
        if ($pong === false || $pong === null) {
            throw new RuntimeException('The local isolated Redis preflight did not respond to PING.');
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->workers as $worker) {
            $this->stopWorker($worker);
        }
        $this->workers = [];

        if (isset($this->workerDirectory) && is_dir($this->workerDirectory)) {
            foreach (glob($this->workerDirectory.DIRECTORY_SEPARATOR.'*') ?: [] as $path) {
                if (is_file($path)) {
                    unlink($path);
                }
            }
            rmdir($this->workerDirectory);
        }

        if (app()->bound('db')) {
            DB::purge('mysql');
            $database = DB::connection('mysql');
            if (($database->selectOne('SELECT DATABASE() AS db')->db ?? null) !== 'room_booking_refund_test') {
                throw new RuntimeException('Cleanup refused because the active database is not the isolated test database.');
            }

            if ($this->domain ?? null) {
                $users = $database->table('users')
                    ->where('email', 'like', 'demo-%@'.$this->domain)
                    ->get(['id', 'email', 'role']);
                foreach ($users as $user) {
                    if (! str_ends_with((string) $user->email, '@'.$this->domain)
                        || ! str_starts_with((string) $user->email, 'demo-')
                        || (string) $user->role !== 'customer') {
                        throw new RuntimeException('Fixture cleanup refused a row outside this test-owned Demo domain.');
                    }
                }
                if ($users->isNotEmpty()) {
                    $database->transaction(fn () => $database->table('users')->whereIn('id', $users->pluck('id'))->delete());
                }
            }

            if ($this->lockName ?? null) {
                config(['cache.default' => 'redis']);
                Cache::store('redis')->lock($this->lockName, 1)->forceRelease();
            }
            DB::disconnect('mysql');
        }

        parent::tearDown();
    }

    public function test_two_independent_requests_near_global_limit_never_exceed_the_limit(): void
    {
        $this->createDemoUser('baseline');
        config(['demo.max_accounts' => 2]);
        $first = $this->startWorker(2);
        $second = $this->startWorker(2);

        try {
            $this->assertWorkerSignal($first, 'READY');
            $this->assertWorkerSignal($second, 'READY');
            $this->prepareRequest($first);
            $this->prepareRequest($second);
            $this->signalWorker($first, 'GO');
            $this->signalWorker($second, 'GO');
            $this->assertWorkerSignal($first, 'GO_RECEIVED');
            $this->assertWorkerSignal($second, 'GO_RECEIVED');
            file_put_contents($this->gateFile, $this->marker, LOCK_EX);
            $firstResult = $this->collectResult($first);
            $secondResult = $this->collectResult($second);
            @unlink($this->gateFile);

            $results = [$firstResult, $secondResult];
            $created = array_values(array_filter($results, static fn (array $result): bool => $result['status'] === 302));
            $notCreated = array_values(array_filter($results, static fn (array $result): bool => in_array($result['status'], [429, 503], true)));

            $this->assertCount(1, $created, 'Exactly one visitor may use the last available Demo account slot.');
            $this->assertCount(1, $notCreated, 'The competing request must be rejected or observe the cap.');
            $this->assertSame(2, $this->demoAccountCount(), 'Concurrent requests must not exceed the configured cap.');
            $this->assertNotNull($created[0]['user_id']);
            $this->assertTrue($this->isVerifiedCustomer((int) $created[0]['user_id']));
        } finally {
            $this->stopWorker($first);
            $this->stopWorker($second);
        }
    }

    public function test_same_session_reuses_its_account_and_other_sessions_are_isolated(): void
    {
        config(['demo.max_accounts' => 10]);
        $first = $this->startWorker(10);
        $second = $this->startWorker(10);

        try {
            $this->assertWorkerSignal($first, 'READY');
            $this->assertWorkerSignal($second, 'READY');

            $firstResult = $this->request($first);
            $repeatResult = $this->request($first);
            $secondResult = $this->request($second);

            $this->assertSame(302, $firstResult['status']);
            $this->assertSame($firstResult['user_id'], $repeatResult['user_id']);
            $this->assertSame(302, $repeatResult['status']);
            $this->assertSame(302, $secondResult['status']);
            $this->assertNotSame($firstResult['user_id'], $secondResult['user_id']);
            $this->assertSame(2, $this->demoAccountCount(), 'Repeating a request in one session must not create a duplicate account.');
        } finally {
            $this->stopWorker($first);
            $this->stopWorker($second);
        }
    }

    public function test_lock_is_released_after_capacity_failure(): void
    {
        $this->createDemoUser('capacity');
        $worker = $this->startWorker(1);

        try {
            $this->assertWorkerSignal($worker, 'READY');
            $fullResult = $this->request($worker);
            $this->assertSame(503, $fullResult['status']);
            $this->assertSame(1, $this->demoAccountCount());

            $afterFailureWorker = $this->startWorker(2);
            $this->assertWorkerSignal($afterFailureWorker, 'READY');
            $afterFailure = $this->request($afterFailureWorker);
            $this->assertSame(302, $afterFailure['status']);
            $this->assertNotNull($afterFailure['user_id']);
            $this->assertSame(2, $this->demoAccountCount());
            $this->stopWorker($afterFailureWorker);
        } finally {
            $this->stopWorker($worker);
        }
    }

    public function test_lock_contention_creates_no_account_and_request_succeeds_after_release(): void
    {
        config(['demo.max_accounts' => 3]);
        $holder = $this->startWorker(3);
        $requester = $this->startWorker(3);
        $afterReleaseWorker = null;

        try {
            $this->assertWorkerSignal($holder, 'READY');
            $this->assertWorkerSignal($requester, 'READY');
            $this->signalWorker($holder, 'HOLD');
            $this->assertWorkerSignal($holder, 'LOCK_HELD');

            $busy = $this->request($requester);
            $this->assertSame(429, $busy['status']);
            $this->assertNull($busy['user_id']);
            $this->assertSame(0, $this->demoAccountCount(), 'A request denied the lock must not create an account.');

            $this->signalWorker($holder, 'RELEASE');
            $this->assertWorkerSignal($holder, 'LOCK_RELEASED');
            $afterReleaseWorker = $this->startWorker(3);
            $this->assertWorkerSignal($afterReleaseWorker, 'READY');
            $afterRelease = $this->request($afterReleaseWorker);
            $this->assertSame(302, $afterRelease['status']);
            $this->assertNotNull($afterRelease['user_id']);
            $this->assertSame(1, $this->demoAccountCount());
        } finally {
            if ($afterReleaseWorker !== null) {
                $this->stopWorker($afterReleaseWorker);
            }
            $this->stopWorker($requester);
            $this->stopWorker($holder);
        }
    }

    private function createDemoUser(string $suffix): User
    {
        return User::query()->create([
            'name' => 'Synthetic Demo cap fixture',
            'email' => 'demo-'.$this->marker.'-'.$suffix.'@'.$this->domain,
            'password' => Hash::make(bin2hex(random_bytes(24))),
            'role' => 'customer',
            'email_verified_at' => now(),
        ]);
    }

    private function demoAccountCount(): int
    {
        return User::query()->where('email', 'like', 'demo-%@'.$this->domain)->count();
    }

    private function isVerifiedCustomer(int $userId): bool
    {
        $user = User::query()->find($userId);

        return $user !== null && $user->role === 'customer' && $user->hasVerifiedEmail();
    }

    private function startWorker(int $limit): array
    {
        if (! function_exists('proc_open')) {
            throw new RuntimeException('proc_open is required for independent local Demo workers.');
        }

        $mysql = config('database.connections.mysql');
        $environment = getenv();
        if (! is_array($environment)) {
            $environment = [];
        }
        $environment = array_replace($environment, [
            'APP_ENV' => 'testing',
            'APP_DEBUG' => 'false',
            'APP_KEY' => (string) config('app.key'),
            'APP_URL' => 'http://localhost',
            'LOG_CHANNEL' => 'null',
            'DB_CONNECTION' => 'mysql',
            'DB_HOST' => '127.0.0.1',
            'DB_PORT' => '3306',
            'DB_DATABASE' => 'room_booking_refund_test',
            'DB_USERNAME' => (string) $mysql['username'],
            'DB_PASSWORD' => (string) ($mysql['password'] ?? ''),
            'DB_URL' => '',
            'REDIS_CLIENT' => 'phpredis',
            'REDIS_HOST' => '127.0.0.1',
            'REDIS_PORT' => '6379',
            'REDIS_DB' => '0',
            'REDIS_CACHE_DB' => '0',
            'REDIS_URL' => '',
            'REDIS_USERNAME' => '',
            'REDIS_PASSWORD' => '',
            'REDIS_PREFIX' => $this->cachePrefix.'raw:',
            'CACHE_STORE' => 'redis',
            'CACHE_PREFIX' => $this->cachePrefix.'cache:',
            'SESSION_DRIVER' => 'array',
            'MAIL_MAILER' => 'array',
            'QUEUE_CONNECTION' => 'sync',
            'DEMO_MODE' => 'true',
            'DEMO_MAX_ACCOUNTS' => (string) $limit,
            'DEMO_TEST_EMAIL_DOMAIN' => $this->domain,
            'DEMO_TEST_CACHE_PREFIX' => $this->cachePrefix,
            'DEMO_TEST_LOCK_NAME' => $this->lockName,
            'DEMO_TEST_RESULT_FILE' => sys_get_temp_dir().DIRECTORY_SEPARATOR.'demo-worker-'.$this->marker.'-'.bin2hex(random_bytes(4)).'.result',
            'DEMO_TEST_ERROR_FILE' => sys_get_temp_dir().DIRECTORY_SEPARATOR.'demo-worker-'.$this->marker.'-'.bin2hex(random_bytes(4)).'.error',
            'DEMO_TEST_GATE_FILE' => $this->gateFile,
            'DEMO_TEST_CONTROL_FILE' => $this->workerDirectory.DIRECTORY_SEPARATOR.'worker-'.count($this->workers).'.control',
            'DEMO_TEST_EVENT_PREFIX' => $this->workerDirectory.DIRECTORY_SEPARATOR.'worker-'.count($this->workers).'-event-',
        ]);

        $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $process = proc_open([PHP_BINARY, base_path('tests/Support/DemoAccountConcurrencyWorker.php')], $descriptors, $pipes, base_path(), $environment);
        if (! is_resource($process)) {
            throw new RuntimeException('Could not start an independent Demo worker.');
        }

        $worker = [
            'process' => $process, 'stdin' => $pipes[0], 'stdout' => $pipes[1], 'stderr' => $pipes[2],
            'result' => $environment['DEMO_TEST_RESULT_FILE'], 'error' => $environment['DEMO_TEST_ERROR_FILE'],
            'event_prefix' => $environment['DEMO_TEST_EVENT_PREFIX'], 'event_index' => 0,
            'control' => $environment['DEMO_TEST_CONTROL_FILE'],
        ];
        $this->workers[] = $worker;

        return $worker;
    }

    private function request(array &$worker): array
    {
        $this->prepareRequest($worker);
        $this->signalWorker($worker, 'GO');
        $this->assertWorkerSignal($worker, 'GO_RECEIVED');
        file_put_contents($this->gateFile, $this->marker, LOCK_EX);
        $result = $this->collectResult($worker);
        @unlink($this->gateFile);

        return $result;
    }

    private function prepareRequest(array &$worker): void
    {
        @unlink($worker['result']);
        @unlink($worker['error']);
        $this->signalWorker($worker, 'REQUEST');
        $this->assertWorkerSignal($worker, 'REQUEST_READY');
    }

    private function collectResult(array $worker): array
    {
        $deadline = microtime(true) + 15;
        while (microtime(true) < $deadline) {
            clearstatcache(true, $worker['result']);
            if (is_file($worker['result'])) {
                break;
            }
            clearstatcache(true, $worker['error']);
            if (is_file($worker['error'])) {
                $this->fail('Demo worker failed: '.trim((string) file_get_contents($worker['error'])));
            }
            if (! proc_get_status($worker['process'])['running']) {
                $this->fail('Demo worker exited without a result or diagnostic.');
            }
            usleep(10_000);
        }
        $json = is_file($worker['result']) ? file_get_contents($worker['result']) : false;
        $this->assertNotFalse($json, 'Demo worker timed out without a request result.');
        $result = json_decode((string) $json, true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($result);
        $this->assertArrayHasKey('status', $result);
        $this->assertArrayHasKey('user_id', $result);
        if ((int) $result['status'] === 500) {
            $diagnostic = (string) ($result['diagnostic'] ?? '');
            foreach ([config('database.connections.mysql.password'), config('database.connections.mysql.username')] as $sensitive) {
                if (is_string($sensitive) && $sensitive !== '') {
                    $diagnostic = str_replace($sensitive, '[redacted]', $diagnostic);
                }
            }
            $this->fail('Demo HTTP request returned '.$result['status'].': '.$diagnostic);
        }

        return $result;
    }

    private function assertWorkerSignal(array &$worker, string $expected): void
    {
        $deadline = microtime(true) + 30;
        do {
            $event = $worker['event_prefix'].sprintf('%06d', $worker['event_index'] + 1);
            clearstatcache(true, $event);
            if (is_file($event)) {
                $signal = trim((string) file_get_contents($event));
                @unlink($event);
                $worker['event_index']++;
                if (str_starts_with($signal, 'ERROR:')) {
                    $this->fail('Demo worker failed: '.$signal);
                }
                $this->assertSame($expected, $signal, 'Unexpected local Demo worker signal.');
                return;
            }
            if (! proc_get_status($worker['process'])['running']) {
                $this->fail('Demo worker exited before signal '.$expected.'.');
            }
            usleep(10_000);
        } while (microtime(true) < $deadline);
        $events = glob($worker['event_prefix'].'*') ?: [];
        $this->fail('Timed out waiting for local Demo worker signal '.$expected.'; control_pending='.(is_file($worker['control']) ? 'yes' : 'no').'; worker_running='.(proc_get_status($worker['process'])['running'] ? 'yes' : 'no').'; observed_events='.count($events).'.');
    }

    private function signalWorker(array $worker, string $signal): void
    {
        file_put_contents($worker['control'].'.tmp', $signal, LOCK_EX);
        if (! rename($worker['control'].'.tmp', $worker['control'])) {
            throw new RuntimeException('Could not signal the isolated Demo worker.');
        }
    }

    private function stopWorker(array $worker): void
    {
        if (isset($worker['process']) && is_resource($worker['process'])) {
            $status = proc_get_status($worker['process']);
            if ($status['running']) {
                $this->signalWorker($worker, 'QUIT');
                @fclose($worker['stdin']);
                $deadline = microtime(true) + 2;
                do {
                    $status = proc_get_status($worker['process']);
                    if (! $status['running']) {
                        break;
                    }
                    usleep(10_000);
                } while (microtime(true) < $deadline);
                if ($status['running']) {
                    proc_terminate($worker['process']);
                }
            }
        }
        foreach (['stdin', 'stdout', 'stderr'] as $pipe) {
            if (isset($worker[$pipe]) && is_resource($worker[$pipe])) {
                fclose($worker[$pipe]);
            }
        }
        if (isset($worker['process']) && is_resource($worker['process'])) {
            proc_close($worker['process']);
        }
        @unlink($worker['result'] ?? '');
        @unlink($worker['error'] ?? '');
        @unlink(($worker['result'] ?? '').'.log');
    }
}
