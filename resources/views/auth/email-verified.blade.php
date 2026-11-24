@extends('layouts.public')

@section('title', 'تم تأكيد البريد الإلكتروني | '.config('app.name', 'Room Booking'))

@section('content')
    <div class="auth-wrap">
        <section class="auth-card text-center" aria-labelledby="email-verified-title">
            <span class="brand-mark mx-auto mb-3">✓</span>
            <p class="section-kicker mb-1">تم التحقق</p>
            <h1 id="email-verified-title" class="h2 fw-bold mb-3">تم تأكيد بريدك الإلكتروني</h1>
            <p class="auth-side-note">يمكنك الآن العودة إلى التطبيق أو تسجيل الدخول لمتابعة الحجوزات.</p>
            <a class="btn btn-brand btn-lg w-100 mt-3" href="{{ route('login') }}">العودة إلى تسجيل الدخول</a>
        </section>
    </div>
@endsection
