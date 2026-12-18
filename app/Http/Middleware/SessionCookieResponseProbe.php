<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

final class SessionCookieResponseProbe
{
    public function handle($request, Closure $next)
    {
        $probe = $request instanceof Request
            && $request->isMethod('GET')
            && $request->is('register');

        if (! $probe) {
            return $next($request);
        }

        // This value is set explicitly by Nginx as a FastCGI parameter. Do not
        // read an HTTP header supplied by the client for correlation.
        $requestId = $this->nginxRequestId($request);
        $headersAlreadySent = $this->recordHeadersSentState(
            'php_headers_state_at_middleware_entry',
            $requestId,
        );

        $pipelineState = 'not_completed';
        $callbackRegistered = false;

        if (! $headersAlreadySent) {
            $callbackRegistered = header_register_callback(function () use (&$pipelineState, $requestId): void {
                $setCookiePresent = false;

                foreach (headers_list() as $header) {
                    if (stripos($header, 'Set-Cookie:') === 0) {
                        $setCookiePresent = true;
                        break;
                    }
                }

                $this->recordSafely([
                    'stage' => 'php_headers_about_to_send',
                    'request_id' => $requestId,
                    'set_cookie_present' => $setCookiePresent,
                    'middleware_pipeline_returned' => $pipelineState,
                ]);
            });
        }

        $this->recordSafely([
            'stage' => 'php_header_callback_registration',
            'request_id' => $requestId,
            'registered' => $callbackRegistered,
            'headers_already_sent' => $headersAlreadySent,
        ]);

        if (! $callbackRegistered && ! $headersAlreadySent) {
            $this->recordSafely([
                'stage' => 'php_header_callback_registration_failed',
                'request_id' => $requestId,
            ]);
        }

        $this->recordSafely([
            'stage' => 'middleware_pipeline_started',
            'request_id' => $requestId,
            'middleware_pipeline_returned' => $pipelineState,
        ]);

        try {
            $response = $next($request);
        } catch (Throwable $exception) {
            $pipelineState = 'threw_exception';
            $this->recordSafely([
                'stage' => 'web_response_pipeline_failed',
                'request_id' => $requestId,
                'middleware_pipeline_returned' => $pipelineState,
            ]);
            throw $exception;
        }

        $pipelineState = 'returned_normally';
        $this->recordSafely([
            'stage' => 'middleware_pipeline_completed',
            'request_id' => $requestId,
            'middleware_pipeline_returned' => $pipelineState,
        ]);
        $this->recordHeadersSentState('php_headers_state_after_middleware_pipeline', $requestId);

        if ($response instanceof Response) {
            $cookieName = config('session.cookie');
            $present = false;

            foreach ($response->headers->getCookies() as $cookie) {
                if ($cookie->getName() === $cookieName) {
                    $present = true;
                    break;
                }
            }

            $this->recordSafely([
                'stage' => 'final_web_response',
                'request_id' => $requestId,
                'session_cookie_present' => $present,
            ]);
        }

        return $response;
    }

    private function recordHeadersSentState(string $stage, string $requestId): bool
    {
        $sourceFile = '';
        $sourceLine = 0;
        $headersSent = headers_sent($sourceFile, $sourceLine);
        $context = [
            'stage' => $stage,
            'request_id' => $requestId,
            'headers_sent' => $headersSent,
        ];

        if ($headersSent) {
            $context['source_file'] = $sourceFile === '' ? 'unknown' : basename($sourceFile);
            $context['source_line'] = $sourceLine;
        }

        $this->recordSafely($context);

        return $headersSent;
    }

    private function nginxRequestId(Request $request): string
    {
        $requestId = $request->server('SESSION_DIAG_REQUEST_ID');

        return is_string($requestId) && preg_match('/\A[a-f0-9]{32}\z/iD', $requestId) === 1
            ? strtolower($requestId)
            : 'unavailable';
    }

    private function recordSafely(array $context): void
    {
        try {
            Log::info('temporary_session_diagnostic', $context);
        } catch (Throwable) {
            // A logging failure must not alter the response or original exception.
        }
    }
}
