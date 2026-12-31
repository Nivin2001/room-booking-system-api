<?php

namespace App\Providers;

use App\Models\Booking;
use App\Models\Space;
use App\Notifications\Channels\StableDatabaseChannel;
use Illuminate\Notifications\Channels\DatabaseChannel;
use App\Policies\BookingPolicy;
use App\Policies\SpacePolicy;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\View;


class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(DatabaseChannel::class, StableDatabaseChannel::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        //

    Gate::policy(Space::class, SpacePolicy::class);
    Gate::policy(Booking::class, BookingPolicy::class);

View::composer('layouts.public', function ($view): void {
    $user = Auth::guard('web')->user();

    $notifications = $user
        ? $user->notifications()->latest()->limit(5)->get()
        : collect();

    $unreadCount = $user
        ? $user->unreadNotifications()->count()
        : 0;

    $view->with([
        'navNotifications' => $notifications,
        'navUnreadNotificationsCount' => $unreadCount,
    ]);
});

        RateLimiter::for('api-login', function (Request $request): array {
            $email = $request->input('email');
            $email = is_string($email) ? mb_strtolower(trim($email)) : '';
            $ip = $request->ip() ?: 'unknown';

            return [
                Limit::perMinute(5)->by('api-login:identity:'.hash('sha256', $email.'|'.$ip)),
                Limit::perMinute(10)->by('api-login:email:'.hash('sha256', $email ?: 'missing-email')),
                Limit::perMinute(30)->by('api-login:ip:'.hash('sha256', $ip)),
            ];
        });

        RateLimiter::for('api-register', function (Request $request): array {
            $email = $request->input('email');
            $email = is_string($email) ? mb_strtolower(trim($email)) : '';
            $ip = $request->ip() ?: 'unknown';

            return [
                Limit::perMinute(3)->by('api-register:email:'.hash('sha256', $email ?: 'missing-email')),
                Limit::perMinute(5)->by('api-register:ip:'.hash('sha256', $ip)),
            ];
        });

        RateLimiter::for('password-forgot', function (Request $request): array {
            $email = $request->input('email');
            $email = is_string($email) ? mb_strtolower(trim($email)) : '';
            $ip = $request->ip() ?: 'unknown';

            return [
                Limit::perMinute(3)->by('password-forgot:identity:'.hash('sha256', $email.'|'.$ip)),
                Limit::perMinute(10)->by('password-forgot:ip:'.hash('sha256', $ip)),
            ];
        });

        RateLimiter::for('password-reset', function (Request $request): array {
            $email = $request->input('email');
            $email = is_string($email) ? mb_strtolower(trim($email)) : '';
            $ip = $request->ip() ?: 'unknown';

            return [
                Limit::perMinute(5)->by('password-reset:identity:'.hash('sha256', $email.'|'.$ip)),
                Limit::perMinute(20)->by('password-reset:ip:'.hash('sha256', $ip)),
            ];
        });

        RateLimiter::for('password-change', function (Request $request): array {
            $userId = $request->user('web')?->getAuthIdentifier() ?? 'guest';
            $ip = $request->ip() ?: 'unknown';

            return [
                Limit::perMinute(5)->by('password-change:user:'.hash('sha256', $userId.'|'.$ip)),
                Limit::perMinute(10)->by('password-change:account:'.hash('sha256', (string) $userId)),
            ];
        });

        RateLimiter::for('verification-resend', function (Request $request): array {
            $userId = $request->user()?->getAuthIdentifier() ?? 'guest';
            $ip = $request->ip() ?: 'unknown';

            return [
                Limit::perMinute(3)->by('verification-resend:user:'.hash('sha256', (string) $userId)),
                Limit::perMinute(10)->by('verification-resend:ip:'.hash('sha256', $ip)),
            ];
        });

        RateLimiter::for('demo-start', function (Request $request): array {
            $ip = $request->ip() ?: 'unknown';
            $sessionId = $request->hasSession() ? $request->session()->getId() : 'no-session';

            return [
                Limit::perMinute(1)->by('demo-start:session:'.hash('sha256', $sessionId)),
                Limit::perHour(5)->by('demo-start:ip:'.hash('sha256', $ip)),
            ];
        });


    }
}
