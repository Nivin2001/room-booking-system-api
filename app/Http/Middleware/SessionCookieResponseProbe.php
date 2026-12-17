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

        try {
            $response = $next($request);
        } catch (Throwable $exception) {
            if ($probe) {
                $this->recordSafely([
                    'stage' => 'web_response_pipeline_failed',
                    'exception_type' => get_class($exception),
                ]);
            }

            throw $exception;
        }

        if ($probe && $response instanceof Response) {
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
                'session_cookie_name' => $cookieName,
                'session_cookie_present' => $present,
            ]);
        }

        return $response;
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
