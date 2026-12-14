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
        $previous->errorInfo = ['42S02', 1146, 'Sensitive server detail: '.$sensitiveValue];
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
        $this->assertArrayNotHasKey('bindings', $context);
        $this->assertArrayNotHasKey('message', $context);
        $this->assertStringNotContainsString($sensitiveValue, json_encode($context));
    }
}
