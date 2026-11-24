@extends('layouts.public')

@section('title', 'تغيير كلمة المرور | '.config('app.name', 'Room Booking'))

@section('content')
    <div class="auth-wrap">
        <section class="auth-card" aria-labelledby="change-password-title">
            <div class="auth-brand mb-4">
                <span class="brand-mark">R</span>
                <p class="section-kicker mt-3 mb-1">أمان الحساب</p>
                <h1 id="change-password-title" class="h2 fw-bold mt-1 mb-2">تغيير كلمة المرور</h1>
                <p class="auth-side-note mb-0">بعد الحفظ، ستُغلق الجلسات الأخرى وتبقى جلستك الحالية مفتوحة.</p>
            </div>

            @if (session('status'))
                <div class="alert alert-success" role="status">{{ session('status') }}</div>
            @endif

            @if ($errors->any())
                <div class="alert alert-danger" role="alert">
                    <ul class="mb-0">@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
                </div>
            @endif

            <form method="POST" action="{{ route('password.change.update') }}">
                @csrf
                @method('PUT')
                <div class="mb-3">
                    <label for="current_password" class="form-label fw-semibold">كلمة المرور الحالية</label>
                    <input id="current_password" name="current_password" type="password" autocomplete="current-password" class="form-control @error('current_password') is-invalid @enderror" required>
                    @error('current_password')<div class="invalid-feedback">{{ $message }}</div>@enderror
                </div>
                <div class="mb-3">
                    <label for="password" class="form-label fw-semibold">كلمة المرور الجديدة</label>
                    <input id="password" name="password" type="password" autocomplete="new-password" class="form-control @error('password') is-invalid @enderror" minlength="8" required>
                    @error('password')<div class="invalid-feedback">{{ $message }}</div>@enderror
                </div>
                <div class="mb-4">
                    <label for="password_confirmation" class="form-label fw-semibold">تأكيد كلمة المرور الجديدة</label>
                    <input id="password_confirmation" name="password_confirmation" type="password" autocomplete="new-password" class="form-control" minlength="8" required>
                </div>
                <button type="submit" class="btn btn-brand btn-lg w-100">تحديث كلمة المرور</button>
            </form>
        </section>
    </div>
@endsection
