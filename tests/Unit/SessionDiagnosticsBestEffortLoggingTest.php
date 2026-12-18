<?php

namespace Tests\Unit;

use App\Http\Middleware\SessionCookieResponseProbe;
use App\Http\Middleware\SessionDiagnosticsStartSession;
use App\Http\Middleware\SessionHandlerProbe;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\Facade;
use Illuminate\Http\Request;
use Illuminate\Session\SessionManager;
use Illuminate\Support\Facades\Log;
use Mockery;
use Psr\Log\LoggerInterface;
use RuntimeException;
use SessionHandlerInterface;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Response;
use Throwable;
use PHPUnit\Framework\TestCase;

class SessionDiagnosticsBestEffortLoggingTest extends TestCase
{
    private Container $container;

    protected function setUp(): void
    {
        parent::setUp();

        $this->container = new Container;
        $this->container->instance('config', new Repository([
            'session' => [
                'driver' => 'array',
                'lifetime' => 120,
                'expire_on_close' => false,
                'encrypt' => false,
                'cookie' => 'synthetic-session-cookie',
                'path' => '/',
                'domain' => null,
                'secure' => false,
                'http_only' => true,
                'same_site' => 'lax',
                'partitioned' => false,
                'lottery' => [0, 100],
                'block' => false,
            ],
        ]));
        $this->container->instance('config_loaded_from_cache', false);
        Container::setInstance($this->container);
        Facade::clearResolvedInstance('log');
        Facade::setFacadeApplication($this->container);
    }

    protected function tearDown(): void
    {
        Mockery::close();
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication(null);
        Container::setInstance(null);

        parent::tearDown();
    }

    public function test_successful_read_result_is_preserved_when_logger_throws(): void
    {
        $this->installThrowingLogger();
        $probe = new SessionHandlerProbe($this->handler(readResult: 'session-data'), $this->recordToLogger());

        $this->assertSame('session-data', $probe->read('synthetic-id'));
    }

    public function test_successful_write_result_is_preserved_when_logger_throws(): void
    {
        $this->installThrowingLogger();
        $probe = new SessionHandlerProbe($this->handler(writeResult: true), $this->recordToLogger());

        $this->assertTrue($probe->write('synthetic-id', 'synthetic-data'));
    }

    public function test_original_read_exception_is_rethrown_when_logger_also_throws(): void
    {
        $this->installThrowingLogger();
        $handlerException = new RuntimeException('synthetic handler failure');
        $probe = new SessionHandlerProbe(
            $this->handler(readException: $handlerException),
            $this->recordToLogger(),
        );

        try {
            $probe->read('synthetic-id');
            $this->fail('Expected the original handler exception.');
        } catch (Throwable $exception) {
            $this->assertSame($handlerException, $exception);
        }
    }

    public function test_original_write_exception_is_rethrown_when_logger_also_throws(): void
    {
        $this->installThrowingLogger();
        $handlerException = new RuntimeException('synthetic handler failure');
        $probe = new SessionHandlerProbe(
            $this->handler(writeException: $handlerException),
            $this->recordToLogger(),
        );

        try {
            $probe->write('synthetic-id', 'synthetic-data');
            $this->fail('Expected the original handler exception.');
        } catch (Throwable $exception) {
            $this->assertSame($handlerException, $exception);
        }
    }

    public function test_cookie_response_is_returned_unchanged_when_logger_throws(): void
    {
        $this->installThrowingLogger();
        $request = Request::create('/register', 'GET');
        $response = new Response('synthetic response');
        $response->headers->setCookie(new Cookie('synthetic-session-cookie', 'synthetic-cookie-value'));

        $result = (new SessionCookieResponseProbe)->handle($request, fn () => $response);

        $this->assertSame($response, $result);
    }

    public function test_cookie_probe_logs_nginx_request_id_and_normal_pipeline_state(): void
    {
        $entries = [];
        $logger = Mockery::mock(LoggerInterface::class);
        $logger->shouldReceive('info')->zeroOrMoreTimes()->andReturnUsing(
            function (string $message, array $context = []) use (&$entries): void {
                if ($message === 'temporary_session_diagnostic') {
                    $entries[] = $context;
                }
            },
        );
        Log::swap($logger);

        $requestId = '0123456789abcdef0123456789abcdef';
        $request = Request::create('/register', 'GET', [], [], [], [
            'SESSION_DIAG_REQUEST_ID' => $requestId,
            'HTTP_SESSION_DIAG_REQUEST_ID' => 'client-controlled-value',
        ]);
        $response = new Response('synthetic response');

        $result = (new SessionCookieResponseProbe)->handle($request, fn () => $response);

        $this->assertSame($response, $result);
        $startedEntries = array_values(array_filter(
            $entries,
            fn (array $entry) => ($entry['stage'] ?? null) === 'middleware_pipeline_started',
        ));
        $completedEntries = array_values(array_filter(
            $entries,
            fn (array $entry) => ($entry['stage'] ?? null) === 'middleware_pipeline_completed',
        ));
        $this->assertCount(1, $startedEntries);
        $this->assertSame('not_completed', $startedEntries[0]['middleware_pipeline_returned']);
        $this->assertCount(1, $completedEntries);
        $this->assertSame('returned_normally', $completedEntries[0]['middleware_pipeline_returned']);

        foreach ($entries as $entry) {
            $this->assertSame($requestId, $entry['request_id'] ?? null);
            $this->assertArrayNotHasKey('cookie', $entry);
            $this->assertArrayNotHasKey('session_id', $entry);
        }
    }

    public function test_cookie_probe_marks_pipeline_exception_and_rethrows_same_exception(): void
    {
        $entries = [];
        $logger = Mockery::mock(LoggerInterface::class);
        $logger->shouldReceive('info')->zeroOrMoreTimes()->andReturnUsing(
            function (string $message, array $context = []) use (&$entries): void {
                if ($message === 'temporary_session_diagnostic') {
                    $entries[] = $context;
                }
            },
        );
        Log::swap($logger);

        $requestId = 'fedcba9876543210fedcba9876543210';
        $request = Request::create('/register', 'GET', [], [], [], [
            'SESSION_DIAG_REQUEST_ID' => $requestId,
        ]);
        $expected = new RuntimeException('synthetic downstream failure');

        try {
            (new SessionCookieResponseProbe)->handle($request, function () use ($expected): never {
                throw $expected;
            });
            $this->fail('Expected the downstream exception to be rethrown.');
        } catch (Throwable $actual) {
            $this->assertSame($expected, $actual);
        }

        $failureEntries = array_values(array_filter(
            $entries,
            fn (array $entry) => ($entry['stage'] ?? null) === 'web_response_pipeline_failed',
        ));
        $this->assertCount(1, $failureEntries);
        $this->assertSame('threw_exception', $failureEntries[0]['middleware_pipeline_returned']);
        $this->assertSame($requestId, $failureEntries[0]['request_id']);
    }

    public function test_session_start_and_save_continue_when_logger_throws(): void
    {
        $this->installThrowingLogger();
        $manager = new SessionManager($this->container);
        $request = Request::create('/register', 'GET');
        $response = new Response('synthetic response');

        $result = (new SessionDiagnosticsStartSession($manager))
            ->handle($request, fn () => $response);

        $this->assertSame($response, $result);
        $this->assertNotEmpty($response->headers->getCookies());
    }

    public function test_post_register_does_not_emit_session_diagnostic_logs(): void
    {
        $logger = Mockery::mock(LoggerInterface::class);
        $logger->shouldNotReceive('info');
        Log::swap($logger);

        $manager = new SessionManager($this->container);
        $request = Request::create('/register', 'POST');
        $response = new Response('synthetic response');

        $sessionResult = (new SessionDiagnosticsStartSession($manager))
            ->handle($request, fn () => $response);
        $cookieResult = (new SessionCookieResponseProbe)
            ->handle($request, fn () => $response);

        $this->assertSame($response, $sessionResult);
        $this->assertSame($response, $cookieResult);
    }

    private function installThrowingLogger(): void
    {
        $logger = Mockery::mock(LoggerInterface::class);
        $logger->shouldReceive('info')->zeroOrMoreTimes()->andThrow(new RuntimeException('synthetic logger failure'));
        Log::swap($logger);
    }

    private function recordToLogger(): \Closure
    {
        return fn (string $stage, array $details = []) => Log::info('temporary_session_diagnostic', [
            'stage' => $stage,
            ...$details,
        ]);
    }

    private function handler(
        string|false $readResult = '',
        bool $writeResult = true,
        ?Throwable $readException = null,
        ?Throwable $writeException = null,
    ): SessionHandlerInterface {
        return new class($readResult, $writeResult, $readException, $writeException) implements SessionHandlerInterface {
            public function __construct(
                private string|false $readResult,
                private bool $writeResult,
                private ?Throwable $readException,
                private ?Throwable $writeException,
            ) {}

            public function open(string $path, string $name): bool
            {
                return true;
            }

            public function close(): bool
            {
                return true;
            }

            public function read(string $id): string|false
            {
                if ($this->readException !== null) {
                    throw $this->readException;
                }

                return $this->readResult;
            }

            public function write(string $id, string $data): bool
            {
                if ($this->writeException !== null) {
                    throw $this->writeException;
                }

                return $this->writeResult;
            }

            public function destroy(string $id): bool
            {
                return true;
            }

            public function gc(int $maxLifetime): int|false
            {
                return 0;
            }
        };
    }
}
