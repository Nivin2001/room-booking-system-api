@extends('layouts.public')

@section('title', 'تأكيد البريد الإلكتروني | '.config('app.name', 'Room Booking'))

@section('content')
    <div class="auth-wrap">
        <section class="auth-card" aria-labelledby="verify-email-title">
            <div class="auth-brand mb-4">
                <span class="brand-mark">R</span>
                <p class="section-kicker mt-3 mb-1">خطوة أمان أخيرة</p>
                <h1 id="verify-email-title" class="h2 fw-bold mt-1 mb-2">أكّد بريدك الإلكتروني</h1>
                <p class="auth-side-note mb-0">أرسلنا رابط تأكيد إلى بريد حسابك. افتح الرسالة واضغط رابط التأكيد قبل إنشاء حجز أو بدء الدفع.</p>
            </div>

            @if (session('status'))
                <div class="alert alert-success" role="status">{{ session('status') }}</div>
            @endif

            @if ($errors->any())
                <div class="alert alert-danger" role="alert">
                    <ul class="mb-0">@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
                </div>
            @endif

            <form method="POST" action="{{ route('verification.send') }}">
                @csrf
                <button type="submit" class="btn btn-brand btn-lg w-100">إعادة إرسال رسالة التحقق</button>
            </form>

            <div class="text-center mt-4">
                <a class="text-brand fw-semibold" href="{{ route('spaces.index') }}">متابعة استكشاف المساحات</a>
            </div>

            <form method="POST" action="{{ route('logout') }}" class="text-center mt-3">
                @csrf
                <button type="submit" class="btn btn-link text-secondary">تسجيل الخروج</button>
            </form>
        </section>
    </div>
@endsection
