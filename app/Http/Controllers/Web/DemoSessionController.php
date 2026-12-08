<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class DemoSessionController extends Controller
{
    public function start(Request $request)
    {
        abort_unless(config('demo.enabled'), 404);

        $guard = Auth::guard('web');
        if ($guard->check()) {
            $currentUser = $guard->user();
            if ($currentUser->isDemoAccount() || $currentUser->isDemoOwner()) {
                return redirect()->to($this->destination($currentUser));
            }

            $guard->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }

        $user = User::query()->find($request->session()->get('demo_user_id'));
        if (! $user?->isDemoAccount()) {
            $user = null;
        }

        if ($user === null) {
            $lock = Cache::lock(config('demo.account_creation_lock'), 30);
            if (! $lock->get()) {
                return response('Demo sessions are temporarily busy. Try again shortly.', 429)
                    ->header('Retry-After', '5');
            }

            try {
                $emailPattern = 'demo-%@'.config('demo.account_email_domain');
                $accountCount = User::query()->where('email', 'like', $emailPattern)->count();
                if ($accountCount >= config('demo.max_accounts')) {
                    abort(503, 'The demo is temporarily at capacity.');
                }

                $user = DB::transaction(function (): User {
                    $user = User::query()->create([
                        'name' => 'زائر تجريبي',
                        'email' => 'demo-'.Str::uuid().'@'.config('demo.account_email_domain'),
                        'password' => Str::random(64),
                        'role' => 'customer',
                    ]);
                    $user->markEmailAsVerified();

                    return $user;
                });
            } finally {
                $lock->release();
            }
        }

        $request->session()->put('demo_user_id', $user->getKey());
        $guard->login($user);
        $request->session()->regenerate();

        return redirect()->route('spaces.index')->with('auth_notice', 'بدأت جلسة تجريبية خاصة بهذا المتصفح. استخدم بيانات وهمية فقط.');
    }

    private function destination(User $user): string
    {
        return match ($user->role) {
            'customer' => route('customer.bookings.index'),
            'staff' => route('staff.dashboard'),
            'admin' => route('admin.dashboard'),
            default => route('spaces.index'),
        };
    }
}
