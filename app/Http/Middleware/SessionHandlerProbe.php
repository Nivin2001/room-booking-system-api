<?php

namespace App\Http\Middleware;

use Closure;
use SessionHandlerInterface;
use Throwable;

final class SessionHandlerProbe implements SessionHandlerInterface
{
    public function __construct(
        private SessionHandlerInterface $handler,
        private Closure $record,
    ) {}

    public function open(string $path, string $name): bool
    {
        return $this->handler->open($path, $name);
    }

    public function close(): bool
    {
        return $this->handler->close();
    }

    public function read(string $id): string|false
    {
        try {
            $data = $this->handler->read($id);
        } catch (Throwable $exception) {
            $this->recordSafely('session_handler_read_failed', [
                'exception_type' => get_class($exception),
            ]);

            throw $exception;
        }

        $returnState = match (true) {
            $data === false => 'false_return',
            $data === '' => 'empty_string',
            default => 'non_empty_string',
        };

        $this->recordSafely('session_handler_read_returned', [
            'completed_without_exception' => true,
            'return_state' => $returnState,
        ]);

        return $data;
    }

    public function write(string $id, string $data): bool
    {
        try {
            $result = $this->handler->write($id, $data);
        } catch (Throwable $exception) {
            $this->recordSafely('session_handler_write_failed', [
                'exception_type' => get_class($exception),
            ]);

            throw $exception;
        }

        $this->recordSafely('session_handler_write_returned', [
            'completed_without_exception' => true,
            'return_value' => $result ? 'true' : 'false',
        ]);

        return $result;
    }

    public function destroy(string $id): bool
    {
        return $this->handler->destroy($id);
    }

    public function gc(int $maxLifetime): int|false
    {
        return $this->handler->gc($maxLifetime);
    }

    private function recordSafely(string $stage, array $details = []): void
    {
        try {
            ($this->record)($stage, $details);
        } catch (Throwable) {
            // Diagnostics must never alter the original handler result or exception.
        }
    }
}
