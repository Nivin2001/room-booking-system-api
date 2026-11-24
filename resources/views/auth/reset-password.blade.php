@extends('layouts.public')

@section('title', 'تعيين كلمة مرور جديدة | '.config('app.name', 'Room Booking'))

@section('content')
    <div class="auth-wrap">
        <section class="auth-card" aria-labelledby="reset-password-title">
            <div class="auth-brand mb-4">
                <span class="brand-mark">R</span>
                <p class="section-kicker mt-3 mb-1">استعادة الوصول</p>
                <h1 id="reset-password-title" class="h2 fw-bold mt-1 mb-2">تعيين كلمة مرور جديدة</h1>
                <p class="auth-side-note mb-0">اختر كلمة مرور لا تقل عن 8 أحرف.</p>
            </div>

            @if ($errors->any())
                <div class="alert alert-danger" role="alert">
                    <ul class="mb-0">@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
                </div>
            @endif

            <form method="POST" action="{{ route('password.update') }}">
                @csrf
                <input type="hidden" name="token" value="{{ $token }}">
                <div class="mb-3">
                    <label for="email" class="form-label fw-semibold">البريد الإلكتروني</label>
                    <input id="email" name="email" type="email" autocomplete="email" value="{{ old('email', $email) }}" class="form-control @error('email') is-invalid @enderror" required>
                    @error('email')<div class="invalid-feedback">{{ $message }}</div>@enderror
                </div>
                <div class="mb-3">
                    <label for="password" class="form-label fw-semibold">كلمة المرور الجديدة</label>
                    <input id="password" name="password" type="password" autocomplete="new-password" class="form-control @error('password') is-invalid @enderror" minlength="8" required>
                    @error('password')<div class="invalid-feedback">{{ $message }}</div>@enderror
                </div>
                <div class="mb-4">
                    <label for="password_confirmation" class="form-label fw-semibold">تأكيد كلمة المرور</label>
                    <input id="password_confirmation" name="password_confirmation" type="password" autocomplete="new-password" class="form-control" minlength="8" required>
                </div>
                <button type="submit" class="btn btn-brand btn-lg w-100">حفظ كلمة المرور</button>
            </form>
        </section>
    </div>
@endsection
