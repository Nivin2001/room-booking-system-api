<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use Illuminate\Auth\Events\Registered;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Laravel\Sanctum\PersonalAccessToken;
use Laravel\Sanctum\TransientToken;

class AuthController extends Controller
{
    //

      public function register(Request $request)
{
    $validated = $request->validate([
        'name' => ['required', 'string', 'max:255'],
        'email' => ['required', 'string', 'email', 'max:255', 'unique:users,email'],
        'password' => ['required', 'string', 'min:8', 'max:255'],
    ], [
        'email.unique' => 'تعذر إنشاء الحساب بهذه البيانات. تحقق منها وحاول مجددًا.',
    ]);

    try {
        $user = User::create([
            'name' => $validated['name'],
            'email' => $validated['email'],
            'password' => bcrypt($validated['password']),
            'role' => 'customer',
        ]);
    } catch (QueryException $exception) {
        // A concurrent registration can win after validation. Keep that
        // response indistinguishable from the normal duplicate-email error.
        $sqlState = (string) $exception->getCode();
        $driverCode = $exception->errorInfo[1] ?? null;
        $isDuplicateEmail = $sqlState === '23505'
            || ($sqlState === '23000' && (int) $driverCode === 1062)
            || ($sqlState === '23000'
                && (int) $driverCode === 19
                && str_contains($exception->getMessage(), 'users.email'));

        if ($isDuplicateEmail) {
            return response()->json([
                'message' => 'The given data was invalid.',
                'errors' => [
                    'email' => ['تعذر إنشاء الحساب بهذه البيانات. تحقق منها وحاول مجددًا.'],
                ],
            ], 422);
        }

        throw $exception;
    }

    event(new Registered($user));

    $token = $user->createToken('customer_token')->plainTextToken;

    return response()->json([
        'message' => 'User registered successfully',
        'user' => $user,
        'token' => $token
    ]);
}

 public function login(Request $request)
{
    $request->validate([
        'email' => 'required|email',
        'password' => 'required'
    ]);

    $user = User::where('email', $request->email)->first();

    if (!$user || !\Hash::check($request->password, $user->password)) {
        return response()->json([
            'message' => 'Invalid credentials'
        ], 401);
    }

    if (config('demo.enabled') && ! $user->isDemoOwner()) {
        return response()->json(['message' => 'API authentication is unavailable in demo mode.'], 404);
    }

    $token = $user->createToken('customer_token')->plainTextToken;

    return response()->json([
        'message' => 'Login successful',
        'user' => $user,
        'token' => $token
    ]);
}
  public function logout(Request $request)
{
    $user = $request->user();
    $currentToken = $user?->currentAccessToken();

    if ($currentToken instanceof PersonalAccessToken) {
        $currentToken->delete();
    } elseif ($currentToken instanceof TransientToken) {
        Auth::guard('web')->logout();

        if ($request->hasSession()) {
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }
    }

    return response()->json([
        'message' => 'Logged out successfully'
    ]);
}
}
