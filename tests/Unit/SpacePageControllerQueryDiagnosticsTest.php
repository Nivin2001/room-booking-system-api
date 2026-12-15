<?php

namespace Tests\Unit;

use App\Http\Controllers\Web\SpacePageController;
use Illuminate\Database\QueryException;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

class SpacePageControllerQueryDiagnosticsTest extends TestCase
{
    public function test_query_exception_diagnostics_exclude_bindings_and_exception_message(): void
    {
        $sensitiveValue = 'private-search-value';
        $previous = new \PDOException('Sensitive driver detail: '.$sensitiveValue);
        $previous->errorInfo = [
            '42S02',
            1146,
            'Driver detail password=secret mysql://db-user:url-secret@private-host/database '
                .'token="private-token" value='.$sensitiveValue,
        ];
        $exception = new QueryException(
            'mysql',
            'select * from `spaces` where `title` like ?',
            [$sensitiveValue],
            $previous,
        );

        $method = new ReflectionMethod(SpacePageController::class, 'queryExceptionDiagnosticContext');
        $context = $method->invoke(new SpacePageController(), $exception);

        $this->assertSame('QueryException', $context['exception']);
        $this->assertSame('42S02', $context['sqlstate']);
        $this->assertSame(1146, $context['database_error_code']);
        $this->assertSame('mysql', $context['connection']);
        $this->assertSame('select * from `spaces` where `title` like ?', $context['sql_template']);
        $this->assertStringContainsString('[credential-redacted]', $context['driver_message']);
        $this->assertStringContainsString('[connection-url-redacted]', $context['driver_message']);
        $this->assertStringNotContainsString('secret', $context['driver_message']);
        $this->assertStringNotContainsString('private-host', $context['driver_message']);
        $this->assertStringNotContainsString('private-token', $context['driver_message']);
        $this->assertStringNotContainsString($sensitiveValue, $context['driver_message']);
        $messageLength = function_exists('mb_strlen')
            ? mb_strlen($context['driver_message'])
            : strlen($context['driver_message']);
        $this->assertLessThanOrEqual(500, $messageLength);
        $this->assertArrayNotHasKey('bindings', $context);
        $this->assertArrayNotHasKey('message', $context);
        $this->assertStringNotContainsString($sensitiveValue, json_encode($context));
    }

    public function test_driver_message_is_limited_to_500_characters(): void
    {
        $previous = new \PDOException('fallback message');
        $previous->errorInfo = ['HY000', 1105, str_repeat('x', 700)];
        $exception = new QueryException('mysql', 'select 1', [], $previous);

        $method = new ReflectionMethod(SpacePageController::class, 'queryExceptionDiagnosticContext');
        $context = $method->invoke(new SpacePageController(), $exception);

        $messageLength = function_exists('mb_strlen')
            ? mb_strlen($context['driver_message'])
            : strlen($context['driver_message']);
        $this->assertSame(500, $messageLength);
    }

    public function test_driver_message_uses_generic_text_when_pdo_error_info_is_unavailable(): void
    {
        $previous = new \PDOException('Untrusted fallback detail must not be logged.');
        $exception = new QueryException('mysql', 'select 1', [], $previous);

        $method = new ReflectionMethod(SpacePageController::class, 'queryExceptionDiagnosticContext');
        $context = $method->invoke(new SpacePageController(), $exception);

        $this->assertSame('Database driver error details unavailable.', $context['driver_message']);
    }
}
