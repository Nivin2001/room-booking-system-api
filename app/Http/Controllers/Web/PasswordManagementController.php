<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Auth\Passwords\PasswordBroker;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use LogicException;

class PasswordManagementController extends Controller
{
    public function showForgotPasswordForm()
    {
        return view('auth.forgot-password');
    }

    public function sendResetLink(Request $request)
    {
        $validated = $request->validate([
            'email' => ['required', 'string', 'email', 'max:255'],
        ]);

        Password::broker()->sendResetLink(['email' => $validated['email']]);

        return back()->with(
            'status',
            'إذا كان البريد مرتبطًا بحساب، فستصلك رسالة تتضمن رابط إعادة تعيين كلمة المرور.'
        );
    }

    public function showResetForm(Request $request, string $token)
    {
        return view('auth.reset-password', [
            'token' => $token,
            'email' => $request->query('email', ''),
        ]);
    }

    public function resetPassword(Request $request)
    {
        $validated = $request->validate([
            'token' => ['required', 'string'],
            'email' => ['required', 'string', 'email', 'max:255'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ], [
            'password.min' => 'يجب ألا تقل كلمة المرور عن 8 أحرف.',
            'password.confirmed' => 'تأكيد كلمة المرور غير مطابق.',
        ]);

        $this->assertSessionRevocationIsAtomic();

        $resetUser = null;
        $brokerName = config('auth.defaults.passwords', 'users');
        $resetTable = config("auth.passwords.{$brokerName}.table");

        $status = DB::transaction(function () use ($validated, &$resetUser, $brokerName, $resetTable): string {
            // Serialize attempts using the same reset token so concurrent
            // submissions cannot both pass the broker's single-use check.
            DB::table($resetTable)
                ->where('email', $validated['email'])
                ->lockForUpdate()
                ->first();

            return Password::broker($brokerName)->reset($validated, function (User $user, string $password) use (&$resetUser): void {
                $lockedUser = User::query()->lockForUpdate()->findOrFail($user->getKey());
                $lockedUser->forceFill([
                    'password' => Hash::make($password),
                    'remember_token' => Str::random(60),
                ])->save();

                $lockedUser->tokens()->delete();
                $this->sessionsFor($lockedUser)->delete();
                $resetUser = $lockedUser;
            });
        });

        if ($status === PasswordBroker::PASSWORD_RESET && $resetUser instanceof User) {
            event(new PasswordReset($resetUser));
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect()->route('login')->with(
                'status',
                'تم تغيير كلمة المرور. سجّل الدخول باستخدام كلمة المرور الجديدة.'
            );
        }

        return back()
            ->withErrors(['email' => 'رابط إعادة التعيين غير صالح أو انتهت صلاحيته. اطلب رابطًا جديدًا.'])
            ->withInput($request->only('email'));
    }

    public function showChangePasswordForm()
    {
        return view('auth.change-password');
    }

    public function changePassword(Request $request)
    {
        $validated = $request->validate([
            'current_password' => ['required', 'current_password:web'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ], [
            'current_password.current_password' => 'كلمة المرور الحالية غير صحيحة.',
            'password.min' => 'يجب ألا تقل كلمة المرور عن 8 أحرف.',
            'password.confirmed' => 'تأكيد كلمة المرور غير مطابق.',
        ]);

        $this->assertSessionRevocationIsAtomic();

        $user = $request->user('web');
        $currentSessionId = $request->session()->getId();

        DB::transaction(function () use ($user, $validated, $currentSessionId): void {
            $lockedUser = User::query()->lockForUpdate()->findOrFail($user->getAuthIdentifier());

            // Recheck inside the lock so two concurrent password changes cannot
            // both proceed using the same stale current-password verification.
            if (! Hash::check($validated['current_password'], $lockedUser->getAuthPassword())) {
                throw ValidationException::withMessages([
                    'current_password' => 'كلمة المرور الحالية غير صحيحة.',
                ]);
            }

            $lockedUser->forceFill([
                'password' => Hash::make($validated['password']),
                'remember_token' => Str::random(60),
            ])->save();

            $lockedUser->tokens()->delete();
            $this->sessionsFor($lockedUser)
                ->where('id', '!=', $currentSessionId)
                ->delete();

            // Keep the authenticated guard's cached model in sync so the
            // auth.session middleware stores the new password fingerprint.
            $user->setRawAttributes($lockedUser->getAttributes(), true);
            Auth::guard('web')->setUser($user);
        });

        // Destroy the old database-backed session ID. StartSession will persist
        // the authenticated user under the new ID after the response returns.
        $request->session()->regenerate(true);

        return redirect()->route('password.change')->with(
            'status',
            'تم تغيير كلمة المرور وإغلاق الجلسات الأخرى.'
        );
    }

    private function assertSessionRevocationIsAtomic(): void
    {
        $defaultConnection = DB::getDefaultConnection();
        $sessionConnection = config('session.connection') ?: $defaultConnection;

        if (config('session.driver') !== 'database'
            || $sessionConnection !== $defaultConnection
            || ! Schema::connection($defaultConnection)->hasTable(config('session.table'))) {
            throw new LogicException('Password updates require the sessions table on the default database connection.');
        }
    }

    private function sessionsFor(User $user)
    {
        return DB::table(config('session.table'))
            ->where('user_id', $user->getAuthIdentifier());
    }
}
