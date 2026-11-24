<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Auth\Events\Verified;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class EmailVerificationController extends Controller
{
    public function notice(Request $request)
    {
        if ($request->user('web')->hasVerifiedEmail()) {
            return redirect()->route('spaces.index');
        }

        return view('auth.verify-email');
    }

    /**
     * The temporary signed URL is the authorization proof. This endpoint does
     * not require a web session, so API-only customers can verify from email.
     */
    public function verify(Request $request, int $id, string $hash)
    {
        if (! $request->hasValidSignature()) {
            abort(403, 'رابط التحقق غير صالح أو انتهت صلاحيته.');
        }

        $user = User::query()->findOrFail($id);
        $expectedHash = sha1($user->getEmailForVerification());

        if (! hash_equals($expectedHash, $hash)) {
            abort(403, 'رابط التحقق غير صالح أو انتهت صلاحيته.');
        }

        if (! $user->hasVerifiedEmail() && $user->markEmailAsVerified()) {
            event(new Verified($user));
        }

        if ($request->expectsJson()) {
            return response()->json([
                'message' => 'تم تأكيد البريد الإلكتروني بنجاح.',
                'email_verified' => true,
            ]);
        }

        if ((int) Auth::guard('web')->id() === (int) $user->getKey()) {
            return redirect()->route('verification.notice')->with(
                'status',
                'تم تأكيد بريدك الإلكتروني بنجاح. يمكنك الآن إنشاء الحجوزات وبدء الدفع.'
            );
        }

        return view('auth.email-verified');
    }

    public function resend(Request $request)
    {
        $user = $request->user();

        if (! $user->hasVerifiedEmail()) {
            $user->sendEmailVerificationNotification();
        }

        $message = 'إذا كان بريدك غير مؤكد، فستصلك رسالة تحقق جديدة.';

        if ($request->expectsJson()) {
            return response()->json(['message' => $message], 202);
        }

        return back()->with('status', $message);
    }

    public function status(Request $request)
    {
        return response()->json([
            'email_verified' => (bool) $request->user()->hasVerifiedEmail(),
        ]);
    }
}
