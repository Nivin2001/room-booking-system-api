@extends('layouts.public')

@section('title', 'استعادة كلمة المرور | '.config('app.name', 'Room Booking'))

@section('content')
    <div class="auth-wrap">
        <section class="auth-card" aria-labelledby="forgot-password-title">
            <div class="auth-brand mb-4">
                <span class="brand-mark">R</span>
                <p class="section-kicker mt-3 mb-1">استعادة الوصول</p>
                <h1 id="forgot-password-title" class="h2 fw-bold mt-1 mb-2">نسيت كلمة المرور؟</h1>
                <p class="auth-side-note mb-0">أدخل بريدك الإلكتروني، وسنرسل رابط إعادة التعيين إذا كان مرتبطًا بحساب.</p>
            </div>

            @if (session('status'))
                <div class="alert alert-success" role="status">{{ session('status') }}</div>
            @endif

            @if ($errors->any())
                <div class="alert alert-danger" role="alert">
                    <ul class="mb-0">@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
                </div>
            @endif

            <form method="POST" action="{{ route('password.email') }}">
                @csrf
                <div class="mb-4">
                    <label for="email" class="form-label fw-semibold">البريد الإلكتروني</label>
                    <input id="email" name="email" type="email" autocomplete="email" value="{{ old('email') }}" class="form-control @error('email') is-invalid @enderror" required autofocus>
                    @error('email')<div class="invalid-feedback">{{ $message }}</div>@enderror
                </div>
                <button type="submit" class="btn btn-brand btn-lg w-100">إرسال رابط الاستعادة</button>
            </form>

            <p class="text-center mt-4 mb-0"><a class="text-brand fw-semibold" href="{{ route('login') }}">العودة إلى تسجيل الدخول</a></p>
        </section>
    </div>
@endsection
