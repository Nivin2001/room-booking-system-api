<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\Log;
use SessionHandlerInterface;
use Throwable;

class SessionDiagnosticsStartSession extends StartSession
{
    private const STATE_ATTRIBUTE = '__temporary_session_diagnostic_state';

    public function handle($request, Closure $next)
    {
        $probe = $this->isRegisterGet($request);

        if (! $probe) {
            return parent::handle($request, $next);
        }

        $cacheLoaded = app()->bound('config_loaded_from_cache')
            ? (bool) app('config_loaded_from_cache')
            : app()->configurationIsCached();

        $this->record($request, 'request_started', [
            'configuration_cache_loaded' => $cacheLoaded,
            'session_driver' => config('session.driver'),
            'session_store' => config('session.store'),
            'session_connection' => config('session.connection'),
            'session_cookie_name' => config('session.cookie'),
        ]);

        try {
            return parent::handle($request, $next);
        } catch (Throwable $exception) {
            $this->record($request, 'session_middleware_failed', [
                'exception_type' => get_class($exception),
            ]);

            throw $exception;
        } finally {
            $state = $request->attributes->get(self::STATE_ATTRIBUTE);

            if (
                is_array($state)
                && ($state['session'] ?? null) instanceof Store
                && ($state['handler'] ?? null) instanceof SessionHandlerInterface
            ) {
                $state['session']->setHandler($state['handler']);
            }

            $request->attributes->remove(self::STATE_ATTRIBUTE);
        }
    }

    public function getSession(Request $request)
    {
        if (! $this->isRegisterGet($request)) {
            return parent::getSession($request);
        }

        try {
            $session = parent::getSession($request);
        } catch (Throwable $exception) {
            $this->record($request, 'session_driver_resolution_failed', [
                'exception_type' => get_class($exception),
            ]);

            throw $exception;
        }

        if (
            $this->isRegisterGet($request)
            && config('session.driver') === 'redis'
            && $session instanceof Store
        ) {
            $originalHandler = $session->getHandler();

            $request->attributes->set(self::STATE_ATTRIBUTE, [
                'session' => $session,
                'handler' => $originalHandler,
            ]);

            $session->setHandler(new SessionHandlerProbe(
                $originalHandler,
                fn (string $stage, array $details = []) => $this->record($request, $stage, $details),
            ));
        }

        return $session;
    }

    protected function startSession(Request $request, $session)
    {
        if (! $this->isRegisterGet($request)) {
            return parent::startSession($request, $session);
        }

        try {
            $result = parent::startSession($request, $session);

            $this->record($request, 'session_start_completed', [
                'result' => 'ok',
            ]);

            return $result;
        } catch (Throwable $exception) {
            $this->record($request, 'session_start_failed', [
                'exception_type' => get_class($exception),
            ]);

            throw $exception;
        }
    }

    protected function saveSession($request)
    {
        if (! $this->isRegisterGet($request)) {
            return parent::saveSession($request);
        }

        try {
            parent::saveSession($request);

            $this->record($request, 'session_save_call_returned', [
                'result' => 'no_exception',
            ]);
        } catch (Throwable $exception) {
            $this->record($request, 'session_save_failed', [
                'exception_type' => get_class($exception),
            ]);

            throw $exception;
        }
    }

    private function isRegisterGet($request): bool
    {
        return $request instanceof Request
            && $request->isMethod('GET')
            && $request->is('register');
    }

    private function record($request, string $stage, array $details = []): void
    {
        if (! $this->isRegisterGet($request)) {
            return;
        }

        try {
            Log::info('temporary_session_diagnostic', [
                'stage' => $stage,
                ...$details,
            ]);
        } catch (Throwable) {
            // A logging failure must not change Laravel's session behavior.
        }
    }
}
