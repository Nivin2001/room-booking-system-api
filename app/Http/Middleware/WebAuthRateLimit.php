<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

class WebAuthRateLimit
{
    public function handle(Request $request, Closure $next): Response
    {
        $email = $request->input('email');
        $identity = is_string($email) ? mb_strtolower(trim($email)) : '';
        $ip = $request->ip() ?: 'unknown';
        $route = $request->routeIs('register.store') ? 'register' : 'login';
        $pairKey = 'web-auth:'.hash('sha256', $identity.'|'.$ip);
        $ipKey = 'web-auth:'.$route.':ip:'.hash('sha256', $ip);
        $emailKey = $identity === ''
            ? null
            : 'web-auth:'.$route.':email:'.hash('sha256', $identity);

        // The email-only bucket counts failures only. Successful sign-ins and
        // registrations clear it, reducing the chance of locking out a user.
        $limits = [
            [$pairKey, 5],
            [$ipKey, $route === 'register' ? 10 : 30],
        ];

        if ($emailKey !== null) {
            $limits[] = [$emailKey, 20];
        }

        foreach ($limits as [$key, $maximum]) {
            if (RateLimiter::tooManyAttempts($key, $maximum)) {
                return $this->tooManyAttemptsResponse($request, $key);
            }
        }

        RateLimiter::hit($pairKey, 60);
        RateLimiter::hit($ipKey, 60);

        try {
            $response = $next($request);
        } catch (\Throwable $exception) {
            if ($emailKey !== null) {
                RateLimiter::hit($emailKey, 60);
            }

            throw $exception;
        }

        if (Auth::guard('web')->check()) {
            RateLimiter::clear($pairKey);

            if ($emailKey !== null) {
                RateLimiter::clear($emailKey);
            }
        } elseif ($emailKey !== null && ($request->session()->has('errors') || $response->isClientError() || $response->isServerError())) {
            RateLimiter::hit($emailKey, 60);
        }

        return $response;
    }

    private function tooManyAttemptsResponse(Request $request, string $key): Response
    {
        $route = $request->routeIs('register.store') ? 'register' : 'login';

        return redirect()->route($route)
            ->withErrors(['email' => 'تم تجاوز عدد المحاولات المسموح. انتظر قليلًا ثم حاول مجددًا.'])
            ->withInput($request->except(['password', 'password_confirmation']))
            ->header('Retry-After', (string) RateLimiter::availableIn($key));
    }
}
