@extends('layouts.public')

@section('title', 'تسجيل الدخول | '.config('app.name', 'Room Booking'))

@section('content')
    <div class="auth-wrap">
            <section class="auth-card">
                <div class="auth-brand mb-4">
                    <span class="brand-mark">R</span>
                    <p class="section-kicker mt-3 mb-1">مساحتك تبدأ من هنا</p>
                    <h1 class="h2 fw-bold mt-1 mb-2">مرحبًا بعودتك</h1>
                    <p class="auth-side-note mb-0">سجّل الدخول لمتابعة حجوزاتك واستكشاف المساحات.</p>
                </div>

                @if ($errors->any())
                    <div class="alert alert-danger" role="alert"><ul class="mb-0">@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>
                @endif
                @if (session('status'))
                    <div class="alert alert-success" role="status">{{ session('status') }}</div>
                @endif

                @if (config('demo.enabled'))
                    <form method="POST" action="{{ route('demo.session') }}" class="mb-4">
                        @csrf
                        <button type="submit" class="btn btn-outline-primary btn-lg w-100">جرّب النسخة التجريبية</button>
                        <p class="small text-secondary mt-2 mb-0">سننشئ مساحة تجربة خاصة بهذا المتصفح. لا تستخدم بيانات شخصية حقيقية.</p>
                    </form>
                @endif

                <form method="POST" action="{{ route('login.store') }}" novalidate>
                    @csrf
                    <div class="mb-3">
                        <label for="email" class="form-label fw-semibold">البريد الإلكتروني</label>
                        <input id="email" name="email" type="email" autocomplete="email" value="{{ old('email') }}" class="form-control @error('email') is-invalid @enderror" required autofocus>
                        @error('email')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                    <div class="mb-3">
                        <label for="password" class="form-label fw-semibold">كلمة المرور</label>
                        <input id="password" name="password" type="password" autocomplete="current-password" class="form-control @error('password') is-invalid @enderror" required>
                        @error('password')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                    @unless (config('demo.enabled'))
                        <div class="text-end mb-3"><a href="{{ route('password.request') }}">نسيت كلمة المرور؟</a></div>
                    @endunless
                    <div class="form-check mb-4">
                        <input id="remember" name="remember" type="checkbox" value="1" class="form-check-input">
                        <label for="remember" class="form-check-label">تذكرني على هذا الجهاز</label>
                    </div>
                    <button type="submit" class="btn btn-brand btn-lg w-100">تسجيل الدخول</button>
                </form>

                @unless (config('demo.enabled'))
                    <p class="text-center text-secondary mt-4 mb-0">ليس لديك حساب؟ <a class="text-brand fw-semibold" href="{{ route('register') }}">أنشئ حساب عميل</a></p>
                @endunless
            </section>
    </div>
@endsection
