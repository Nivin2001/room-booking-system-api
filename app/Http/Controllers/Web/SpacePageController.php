<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Space;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class SpacePageController extends Controller
{
    public function index(Request $request)
    {
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
        ]);

        try {
            $query = Space::query()
                ->where('status', 'available')
                ->with('categories')
                ->latest();

            if (filled($filters['q'] ?? null)) {
                $term = trim($filters['q']);
                $query->where(function ($builder) use ($term) {
                    $builder->where('title', 'like', '%'.$term.'%')
                        ->orWhere('description', 'like', '%'.$term.'%')
                        ->orWhere('location', 'like', '%'.$term.'%');
                });
            }

            return view('spaces.index', [
                'spaces' => $query->paginate(9)->withQueryString(),
                'search' => $filters['q'] ?? '',
            ]);
        } catch (QueryException $exception) {
            Log::warning(
                'Public space listing could not be loaded.',
                $this->queryExceptionDiagnosticContext($exception),
            );

            return response()->view('spaces.unavailable', [], 503);
        }
    }

    public function show(int $space)
    {
        try {
            $space = Space::query()
                ->where('status', 'available')
                ->with('categories')
                ->findOrFail($space);
        } catch (QueryException $exception) {
            Log::warning('Public space details could not be loaded.', [
                'exception' => class_basename($exception),
            ]);

            return response()->view('spaces.unavailable', [], 503);
        }

        return view('spaces.show', compact('space'));
    }

    /**
     * Return allowlisted database diagnostics without exception messages or bindings.
     */
    private function queryExceptionDiagnosticContext(QueryException $exception): array
    {
        $errorInfo = $exception->errorInfo ?? [];
        $sqlState = $errorInfo[0] ?? $exception->getCode();
        $driverCode = $errorInfo[1] ?? null;

        if (is_string($driverCode) && ctype_digit($driverCode)) {
            $driverCode = (int) $driverCode;
        }

        return [
            'exception' => class_basename($exception),
            'sqlstate' => is_string($sqlState) && preg_match('/^[A-Z0-9]{5}$/i', $sqlState)
                ? strtoupper($sqlState)
                : null,
            'database_error_code' => is_int($driverCode) ? $driverCode : null,
            'connection' => $exception->getConnectionName(),
            'sql_template' => $exception->getSql(),
            'driver_message' => $this->safeDriverMessage($exception),
        ];
    }

    private function safeDriverMessage(QueryException $exception): string
    {
        $previous = $exception->getPrevious();
        $previousErrorInfo = $previous instanceof \PDOException
            ? ($previous->errorInfo ?? null)
            : null;
        $message = is_array($previousErrorInfo) && is_string($previousErrorInfo[2] ?? null)
            ? $previousErrorInfo[2]
            : null;

        if (! is_string($message) || trim($message) === '') {
            return 'Database driver error details unavailable.';
        }

        $message = preg_replace(
            '~\b(?:mysql|mariadb|pgsql|postgres(?:ql)?|redis|rediss)://[^\s]+~i',
            '[connection-url-redacted]',
            $message,
        ) ?? '';
        $message = preg_replace(
            '~\b[^\s/:@]+:[^\s/@]+@[^\s]+~',
            '[connection-credentials-redacted]',
            $message,
        ) ?? '';
        $message = preg_replace(
            '~\b(?:password|passwd|pwd|username|user|token|secret|api[_-]?key|authorization)\b\s*[:=]\s*(?:"[^"]*"|\'[^\']*\'|[^\s,;&]+)~i',
            '[credential-redacted]',
            $message,
        ) ?? '';

        foreach ($exception->getBindings() as $binding) {
            if (! is_scalar($binding) || (string) $binding === '') {
                continue;
            }

            $value = (string) $binding;
            $message = str_ireplace($value, '[binding-redacted]', $message);

            $unwrappedValue = trim($value, '%_');
            if ($unwrappedValue !== '' && $unwrappedValue !== $value) {
                $message = str_ireplace($unwrappedValue, '[binding-redacted]', $message);
            }
        }

        $message = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $message) ?? '';
        $message = trim($message);

        if ($message === '') {
            return 'Database driver error details unavailable.';
        }

        return function_exists('mb_substr')
            ? mb_substr($message, 0, 500)
            : substr($message, 0, 500);
    }
}
