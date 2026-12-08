<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;

function demoWorkerSignal(string $value): void
{
    $sequence = (int) ($GLOBALS['demoWorkerEventSequence'] ?? 0) + 1;
    $GLOBALS['demoWorkerEventSequence'] = $sequence;
    $prefix = (string) getenv('DEMO_TEST_EVENT_PREFIX');
    file_put_contents($prefix.sprintf('%06d', $sequence), $value, LOCK_EX);
}

function demoWorkerWait(string $expected): void
{
    $control = (string) getenv('DEMO_TEST_CONTROL_FILE');
    $deadline = microtime(true) + 30;
    do {
        clearstatcache(true, $control);
        if (is_file($control)) {
            $line = trim((string) file_get_contents($control));
            @unlink($control);
            if ($line !== $expected) {
                throw new RuntimeException('Invalid deterministic Demo worker control signal.');
            }
            return;
        }
        usleep(10_000);
    } while (microtime(true) < $deadline);

    throw new RuntimeException('Timed out waiting for deterministic Demo worker control signal.');
}

function bootDemoWorker(): array
{
    $root = dirname(__DIR__, 2);
    require_once $root.'/vendor/autoload.php';
    $app = require $root.'/bootstrap/app.php';
    $app->make(ConsoleKernel::class)->bootstrap();

    $logPath = (string) getenv('DEMO_TEST_RESULT_FILE').'.log';
    config([
        'logging.default' => 'demo_concurrency',
        'logging.channels.demo_concurrency' => [
            'driver' => 'single',
            'path' => $logPath,
            'level' => 'error',
            'replace_placeholders' => true,
        ],
    ]);
    Log::setDefaultDriver('demo_concurrency');

    if ($app->configurationIsCached()) {
        throw new RuntimeException('Cached config is prohibited in the isolated Demo worker.');
    }

    $domain = getenv('DEMO_TEST_EMAIL_DOMAIN') ?: '';
    $prefix = getenv('DEMO_TEST_CACHE_PREFIX') ?: '';
    $lockName = getenv('DEMO_TEST_LOCK_NAME') ?: '';
    if (! preg_match('/^demo-[a-f0-9]{16}\.invalid$/', $domain)
        || ! preg_match('/^demo-concurrency-[a-f0-9]{16}:$/', $prefix)
        || ! preg_match('/^demo-concurrency:[a-f0-9]{16}:account-provision$/', $lockName)) {
        throw new RuntimeException('The worker’s unique local fixture namespace is invalid.');
    }

    $mysql = config('database.connections.mysql');
    $mysql['driver'] = 'mysql';
    $mysql['host'] = '127.0.0.1';
    $mysql['port'] = '3306';
    $mysql['database'] = 'room_booking_refund_test';
    $mysql['username'] = getenv('DB_USERNAME') ?: '';
    $mysql['password'] = getenv('DB_PASSWORD') ?: '';
    $mysql['url'] = null;
    $mysql['unix_socket'] = '';
    $mysql['options'] = $mysql['options'] ?? [];
    unset(
        $mysql['options'][\PDO::MYSQL_ATTR_SSL_CA],
        $mysql['options'][\PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT],
    );

    $localRedis = static function (array $connection) use ($prefix): array {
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
        'database.redis.options.prefix' => $prefix.'raw:',
        'cache.default' => 'redis',
        'cache.prefix' => $prefix.'cache:',
        'cache.stores.redis.connection' => 'cache',
        'cache.stores.redis.lock_connection' => 'default',
        'session.driver' => 'array',
        'session.encrypt' => false,
        'demo.enabled' => true,
        'demo.max_accounts' => max(1, (int) (getenv('DEMO_MAX_ACCOUNTS') ?: 1)),
        'demo.account_email_domain' => $domain,
        'demo.account_creation_lock' => $lockName,
    ]);

    DB::purge('mysql');
    Redis::purge('default');
    Redis::purge('cache');
    $database = DB::connection('mysql');
    $row = $database->selectOne('SELECT DATABASE() AS db');
    if ($database->getDriverName() !== 'mysql'
        || ($database->getConfig()['host'] ?? null) !== '127.0.0.1'
        || (string) ($database->getConfig()['port'] ?? '') !== '3306'
        || ($row->db ?? null) !== 'room_booking_refund_test') {
        throw new RuntimeException('The independent worker database safety check failed.');
    }
    if (Redis::connection('cache')->ping() === false) {
        throw new RuntimeException('The independent worker local Redis PING failed.');
    }

    // This integration test is specifically about the shared Redis account lock.
    // Exclude only the named throttle middleware so its unrelated limiter keys
    // cannot pollute the isolated Redis namespace.
    $app->make('router')->getRoutes()->getByName('demo.session')?->withoutMiddleware('throttle:demo-start');

    return [$app, $domain, $lockName];
}

function performDemoRequest($app, array &$cookies): array
{
    Auth::forgetGuards();
    $request = Request::create(
        'http://localhost/demo/session',
        'POST',
        [],
        $cookies,
        [],
        ['HTTP_HOST' => 'localhost', 'REMOTE_ADDR' => '127.0.0.1', 'HTTP_ACCEPT' => 'text/html'],
    );
    $kernel = $app->make(HttpKernel::class);
    $response = $kernel->handle($request);
    foreach ($response->headers->getCookies() as $cookie) {
        if ($cookie->getName() === config('session.cookie')) {
            $cookies[$cookie->getName()] = $cookie->getValue();
        }
    }
    $userId = Auth::guard('web')->id();
    $logPath = (string) getenv('DEMO_TEST_RESULT_FILE').'.log';
    $diagnostic = '';
    if ($response->getStatusCode() >= 500 && is_file($logPath)) {
        $log = (string) file_get_contents($logPath);
        if (preg_match('/(?:production|testing)\.ERROR: ([^\r\n]+)/', $log, $match)) {
            $diagnostic = $match[1];
        }
        foreach ([getenv('DB_PASSWORD') ?: '', getenv('DB_USERNAME') ?: '', getenv('REDIS_PASSWORD') ?: ''] as $sensitive) {
            if ($sensitive !== '') {
                $diagnostic = str_replace($sensitive, '[redacted]', $diagnostic);
            }
        }
    }
    $result = [
        'status' => $response->getStatusCode(),
        'user_id' => $userId === null ? null : (int) $userId,
        'diagnostic' => mb_substr($diagnostic, 0, 300),
    ];
    $kernel->terminate($request, $response);

    return $result;
}

try {
    [$app, , $lockName] = bootDemoWorker();
    $cookies = [];
    $lock = null;
    demoWorkerSignal('READY');

    while (true) {
        $controlFile = (string) getenv('DEMO_TEST_CONTROL_FILE');
        clearstatcache(true, $controlFile);
        if (! is_file($controlFile)) {
            usleep(10_000);
            continue;
        }
        $command = trim((string) file_get_contents($controlFile));
        @unlink($controlFile);
        if ($command === 'QUIT') {
            break;
        }

        if ($command === 'REQUEST') {
            demoWorkerSignal('REQUEST_READY');
            demoWorkerWait('GO');
            demoWorkerSignal('GO_RECEIVED');
            $gate = (string) getenv('DEMO_TEST_GATE_FILE');
            $deadline = microtime(true) + 30;
            while (! is_file($gate) && microtime(true) < $deadline) {
                usleep(10_000);
                clearstatcache(true, $gate);
            }
            if (! is_file($gate)) {
                throw new RuntimeException('Deterministic Demo worker release gate timed out.');
            }
            $result = performDemoRequest($app, $cookies);
            file_put_contents((string) getenv('DEMO_TEST_RESULT_FILE'), json_encode($result, JSON_THROW_ON_ERROR), LOCK_EX);
            continue;
        }

        if (preg_match('/^SET_LIMIT ([1-9][0-9]*)$/', $command, $match)) {
            config(['demo.max_accounts' => (int) $match[1]]);
            demoWorkerSignal('LIMIT_SET');
            continue;
        }

        if ($command === 'HOLD') {
            $lock = Cache::store('redis')->lock($lockName, 30);
            if (! $lock->get()) {
                demoWorkerSignal('LOCK_BUSY');
                continue;
            }
            demoWorkerSignal('LOCK_HELD');
            continue;
        }

        if ($command === 'RELEASE') {
            $lock?->release();
            $lock = null;
            demoWorkerSignal('LOCK_RELEASED');
            continue;
        }

        throw new RuntimeException('Unsupported Demo worker command.');
    }

    $lock?->release();
    exit(0);
} catch (Throwable $exception) {
    $message = preg_replace('/\s+/', ' ', $exception->getMessage()) ?? '';
    foreach ([getenv('DB_PASSWORD') ?: '', getenv('DB_USERNAME') ?: ''] as $sensitive) {
        if ($sensitive !== '') {
            $message = str_replace($sensitive, '[redacted]', $message);
        }
    }
    $diagnostic = 'ERROR:'.get_class($exception).':'.mb_substr($message, 0, 300);
    if (getenv('DEMO_TEST_ERROR_FILE')) {
        file_put_contents((string) getenv('DEMO_TEST_ERROR_FILE'), $diagnostic, LOCK_EX);
    }
    demoWorkerSignal($diagnostic);
    exit(2);
}
