<?php

declare(strict_types=1);

use App\Models\Space;
use App\Models\User;
use App\Services\BookingService;
use App\Services\PendingBookingExpiryService;
use App\Events\BookingCreated;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\DB;

const TIDB_HOST_ALLOWLIST = 'gateway01.eu-central-1.prod.aws.tidbcloud.com';
const TIDB_DATABASE_ALLOWLIST = 'room_booking_compat_test';
const TIDB_PORT_ALLOWLIST = '4000';

function emit(string $message): void
{
    fwrite(STDOUT, $message."\n");
    fflush(STDOUT);
}

function signal(string $message): void
{
    fwrite(STDERR, $message."\n");
    fflush(STDERR);
}

function emitBookingResult(string $message): void
{
    // Keep the result on the control/diagnostic channel as well as stdout so
    // proc_open consumers can distinguish a booking result from empty output.
    signal('RESULT:'.$message);
    emit($message);
}

function waitFor(string $expected): void
{
    $line = fgets(STDIN);
    if (trim((string) $line) !== $expected) {
        throw new RuntimeException('Worker control signal was invalid.');
    }
}

function safeErrorDetails(Throwable $exception): string
{
    $message = $exception->getMessage();
    foreach ([
        getenv('DB_PASSWORD') ?: '',
        getenv('DB_USERNAME') ?: '',
        getenv('DB_HOST') ?: '',
        getenv('DB_DATABASE') ?: '',
        getenv('MYSQL_ATTR_SSL_CA') ?: '',
        getenv('TIDB_COMPAT_HOST') ?: '',
    ] as $sensitiveValue) {
        if ($sensitiveValue !== '') {
            $message = str_replace($sensitiveValue, '[redacted]', $message);
        }
    }

    $message = preg_replace('/(password\s*[=:]\s*)[^;\s]+/i', '$1[redacted]', $message) ?? '';
    $message = preg_replace('/(username\s*[=:]\s*)[^;\s]+/i', '$1[redacted]', $message) ?? '';
    $message = preg_replace('/(mysql:host=)[^;\s]+/i', '$1[redacted]', $message) ?? '';
    $message = preg_replace('/(dbname=)[^;\s]+/i', '$1[redacted]', $message) ?? '';
    $message = preg_replace('/((?:mysql|mariadb):\/\/)[^@\s]+@/i', '$1[redacted]@', $message) ?? '';

    return mb_substr(preg_replace('/\s+/', ' ', $message) ?? '', 0, 400);
}

function bootGuardedApplication(): void
{
    $root = dirname(__DIR__, 2);
    $autoload = $root.'/vendor/autoload.php';
    if (! is_file($autoload)) {
        throw new RuntimeException('Composer autoload file is missing from the mounted application path.');
    }
    require_once $autoload;

    $app = require $root.'/bootstrap/app.php';
    $app->make(Kernel::class)->bootstrap();

    if ($app->configurationIsCached()) {
        throw new RuntimeException('Cached configuration is prohibited for compatibility workers.');
    }

    if ((getenv('TIDB_COMPAT_HOST') ?: '') !== TIDB_HOST_ALLOWLIST
        || (getenv('TIDB_COMPAT_PORT') ?: '') !== TIDB_PORT_ALLOWLIST
        || (getenv('TIDB_COMPAT_DATABASE') ?: '') !== TIDB_DATABASE_ALLOWLIST) {
        throw new RuntimeException('Worker TiDB allowlist did not match.');
    }

    $username = getenv('DB_USERNAME');
    $password = getenv('DB_PASSWORD');
    $caPath = getenv('MYSQL_ATTR_SSL_CA') ?: '';
    if (! is_string($username) || trim($username) === '' || $password === false || ! is_file($caPath)) {
        throw new RuntimeException('Worker connection prerequisites are missing.');
    }

    $mysql = config('database.connections.mysql');
    $mysql['driver'] = 'mysql';
    $mysql['host'] = TIDB_HOST_ALLOWLIST;
    $mysql['port'] = TIDB_PORT_ALLOWLIST;
    $mysql['database'] = TIDB_DATABASE_ALLOWLIST;
    $mysql['username'] = $username;
    $mysql['password'] = $password;
    $mysql['url'] = null;
    $mysql['unix_socket'] = '';
    config(['database.default' => 'mysql', 'database.connections.mysql' => $mysql]);
    DB::purge('mysql');

    $config = DB::connection('mysql')->getConfig();
    $caOption = PHP_VERSION_ID >= 80500 ? \Pdo\Mysql::ATTR_SSL_CA : \PDO::MYSQL_ATTR_SSL_CA;
    $verifyOption = PHP_VERSION_ID >= 80500 ? \Pdo\Mysql::ATTR_SSL_VERIFY_SERVER_CERT : \PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT;
    if ($config['host'] !== TIDB_HOST_ALLOWLIST
        || (string) $config['port'] !== TIDB_PORT_ALLOWLIST
        || $config['database'] !== TIDB_DATABASE_ALLOWLIST
        || ($config['url'] ?? null) !== null
        || ($config['options'][$caOption] ?? null) !== $caPath
        || ! ($config['options'][$verifyOption] ?? false)) {
        throw new RuntimeException('Effective worker connection is outside the TiDB allowlist.');
    }

    $row = DB::connection('mysql')->selectOne('SELECT DATABASE() AS db, VERSION() AS version');
    if ($row->db !== TIDB_DATABASE_ALLOWLIST || ! str_contains((string) $row->version, 'TiDB')) {
        throw new RuntimeException('Worker server/database identity check failed.');
    }
}

try {
    if (! isset($argv[1], $argv[2])) {
        throw new RuntimeException('Worker action or payload was not provided.');
    }

    $action = $argv[1];
    $payload = json_decode(base64_decode($argv[2], true) ?: '', true, 512, JSON_THROW_ON_ERROR);
    if (! is_array($payload)) {
        throw new RuntimeException('Worker payload was invalid.');
    }

    bootGuardedApplication();
    signal('READY');

    if ($action === 'lock-holder') {
        waitFor('GO');
        DB::connection('mysql')->beginTransaction();
        Space::on('mysql')->lockForUpdate()->findOrFail((int) $payload['space_id']);
        signal('LOCK_HELD');
        waitFor('RELEASE');
        DB::connection('mysql')->commit();
        emit('DONE');
        exit(0);
    }

    if ($action === 'lock-contender') {
        waitFor('GO');
        DB::connection('mysql')->beginTransaction();
        signal('LOCK_REQUESTED');
        Space::on('mysql')->lockForUpdate()->findOrFail((int) $payload['space_id']);
        DB::connection('mysql')->commit();
        signal('LOCK_ACQUIRED');
        exit(0);
    }

    if ($action === 'book') {
        waitFor('GO');
        if ($payload['signal_lock_requested'] ?? false) {
            signal('LOCK_REQUESTED');
        }
        Event::fake([BookingCreated::class]);
        try {
            $booking = app(BookingService::class)->createBooking(
                User::on('mysql')->findOrFail((int) $payload['customer_id']),
                [
                    'space_id' => (int) $payload['space_id'],
                    'start_time' => $payload['start_time'],
                    'end_time' => $payload['end_time'],
                ],
            );
            emitBookingResult('CREATED:'.$booking->id);
        } catch (DomainException) {
            emitBookingResult('BLOCKED');
        }
        exit(0);
    }

    if ($action === 'booking-lock-holder') {
        waitFor('GO');
        $connection = DB::connection('mysql');
        $connection->beginTransaction();
        try {
            Space::on('mysql')->lockForUpdate()->findOrFail((int) $payload['space_id']);
            signal('SPACE_LOCK_HELD');
            waitFor('CREATE');
            Event::fake([BookingCreated::class]);
            $booking = app(BookingService::class)->createBooking(
                User::on('mysql')->findOrFail((int) $payload['customer_id']),
                [
                    'space_id' => (int) $payload['space_id'],
                    'start_time' => $payload['start_time'],
                    'end_time' => $payload['end_time'],
                ],
            );
            signal('BOOKING_STAGED');
            waitFor('RELEASE');
            $connection->commit();
            emitBookingResult('CREATED:'.$booking->id);
            exit(0);
        } catch (Throwable $exception) {
            if ($connection->transactionLevel() > 0) {
                $connection->rollBack();
            }
            throw $exception;
        }
    }

    if ($action === 'expire-lock-holder') {
        waitFor('GO');
        $connection = DB::connection('mysql');
        $connection->beginTransaction();
        try {
            Space::on('mysql')->lockForUpdate()->findOrFail((int) $payload['space_id']);
            signal('SPACE_LOCK_HELD');
            waitFor('EXPIRE');

            // Exercise the production expiry service in a nested transaction,
            // retaining its locks until the test explicitly commits the outer
            // transaction so the competing BookingService request can wait.
            $result = app(PendingBookingExpiryService::class)->expireIfSafe((int) $payload['booking_id']);
            if (($result['state'] ?? null) !== 'expired') {
                throw new RuntimeException('Expected the due booking to expire safely before releasing the lock.');
            }

            signal('EXPIRY_STAGED');
            waitFor('RELEASE');
            $connection->commit();
            emitBookingResult('EXPIRED:'.(int) $payload['booking_id']);
            exit(0);
        } catch (Throwable $exception) {
            if ($connection->transactionLevel() > 0) {
                $connection->rollBack();
            }
            throw $exception;
        }
    }

    throw new RuntimeException('Unsupported worker action.');
} catch (Throwable $exception) {
    $location = basename($exception->getFile()).':'.$exception->getLine();
    $details = safeErrorDetails($exception);
    fwrite(STDERR, 'ERROR:'.get_class($exception).' at '.$location.': '.$details."\n");
    exit(2);
}
