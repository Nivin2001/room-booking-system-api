<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class DemoModeMiddleware
{
    public function handle(Request $request, Closure $next, string $action): Response
    {
        if (! config('demo.enabled')) {
            return $next($request);
        }

        if ($action === 'start') {
            return $next($request);
        }

        if ($action === 'identity') {
            $user = $request->user();
            abort_unless($user instanceof User && ($user->isDemoAccount() || $user->isDemoOwner()), 403);

            return $next($request);
        }

        if ($action === 'api-auth') {
            abort(404);
        }

        if (in_array($action, ['registration', 'password-management', 'verification-resend'], true)) {
            abort(404);
        }

        if ($action === 'demo-account-password'
            && $request->user('web') instanceof User
            && $request->user('web')->isDemoAccount()) {
            abort(403, 'Demo account credentials cannot be changed.');
        }

        return $next($request);
    }
}
