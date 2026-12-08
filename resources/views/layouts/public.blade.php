<!doctype html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="description" content="@yield('description', 'استكشف مساحات الاجتماعات والعمل المتاحة للحجز.')">
    <title>@yield('title', config('app.name', 'Room Booking'))</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.8/dist/css/bootstrap.rtl.min.css"
          rel="stylesheet"
          integrity="sha384-CfCrinSRH2IR6a4e6fy2q6ioOX7O6Mtm1L9vRvFZ1trBncWmMePhzvafv7oIcWiW"
          crossorigin="anonymous">
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    @stack('head')
</head>
<body>
    <nav class="navbar site-nav border-bottom py-2" aria-label="التنقل الرئيسي">
        <div class="container nav-inner d-flex justify-content-between align-items-center">
            <a class="brand-link d-flex align-items-center gap-2 fw-bold" href="{{ route('spaces.index') }}" aria-label="الصفحة الرئيسية">
                <span class="brand-mark">R</span>
                <span>{{ config('app.name', 'Room Booking') }}</span>
            </a>
            <div class="nav-actions">
                <a class="btn btn-light btn-sm px-3" href="{{ route('spaces.index') }}">استكشف المساحات</a>
                @auth('web')
                    @if (auth('web')->user()->role === 'customer')
                    <a class="btn btn-outline-secondary btn-sm px-3" href="{{ route('customer.bookings.index') }}">حجوزاتي</a>
                    @elseif (auth('web')->user()->role === 'staff')
                    <a class="btn btn-outline-secondary btn-sm px-3" href="{{ route('staff.dashboard') }}">لوحة الموظف</a>
                    @elseif (auth('web')->user()->role === 'admin')
                    <a class="btn btn-outline-secondary btn-sm px-3" href="{{ route('admin.dashboard') }}">لوحة الإدارة</a>
                    @endif
                    @unless (config('demo.enabled') && auth('web')->user()->isDemoAccount())
                        <a class="btn btn-outline-secondary btn-sm px-3 d-none d-lg-inline-flex" href="{{ route('password.change') }}">كلمة المرور</a>
                    @endunless
                    <span class="small text-secondary d-none d-md-inline">مرحبًا، {{ auth('web')->user()->name }}</span>
                    <form method="POST" action="{{ route('logout') }}" class="m-0">
                        @csrf
                        <button type="submit" class="btn btn-outline-danger btn-sm rounded-pill px-3">تسجيل الخروج</button>
                    </form>
                @else
                    <a class="btn btn-outline-secondary btn-sm px-3" href="{{ route('login') }}">دخول</a>
                    @unless (config('demo.enabled'))
                        <a class="btn btn-brand btn-sm px-3" href="{{ route('register') }}">إنشاء حساب</a>
                    @endunless
                @endauth
            </div>
            <details class="mobile-menu">
                <summary aria-label="فتح قائمة التنقل">
                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M4 7h16M4 12h16M4 17h16"/></svg>
                </summary>
                <div class="mobile-menu-panel">
                    <a class="btn btn-light" href="{{ route('spaces.index') }}">استكشف المساحات</a>
                    @auth('web')
                        @if (auth('web')->user()->role === 'customer')
                            <a class="btn btn-outline-secondary" href="{{ route('customer.bookings.index') }}">حجوزاتي</a>
                        @elseif (auth('web')->user()->role === 'staff')
                            <a class="btn btn-outline-secondary" href="{{ route('staff.dashboard') }}">لوحة الموظف</a>
                        @elseif (auth('web')->user()->role === 'admin')
                            <a class="btn btn-outline-secondary" href="{{ route('admin.dashboard') }}">لوحة الإدارة</a>
                        @endif
                        @unless (config('demo.enabled') && auth('web')->user()->isDemoAccount())
                            <a class="btn btn-outline-secondary" href="{{ route('password.change') }}">تغيير كلمة المرور</a>
                        @endunless
                        <div class="small text-secondary px-2 py-1">مرحبًا، {{ auth('web')->user()->name }}</div>
                        <form method="POST" action="{{ route('logout') }}" class="m-0">
                            @csrf
                            <button type="submit" class="btn btn-outline-danger">تسجيل الخروج</button>
                        </form>
                    @else
                        <a class="btn btn-outline-secondary" href="{{ route('login') }}">تسجيل الدخول</a>
                        @unless (config('demo.enabled'))
                            <a class="btn btn-brand" href="{{ route('register') }}">إنشاء حساب</a>
                        @endunless
                    @endauth
                </div>
            </details>
        </div>
    </nav>

    <main class="container py-4 py-lg-5">
        @if (config('demo.enabled'))
            <div class="alert alert-info" role="note">
                نسخة تجريبية: لا تدخل بيانات شخصية حقيقية. المبالغ وحالات الدفع هنا تجريبية؛ وأي Checkout يستخدم Stripe Test Mode ولا يمثل تحصيلًا حقيقيًا.
            </div>
        @endif
        @if (session('auth_notice'))
            <div class="alert alert-success" role="status">{{ session('auth_notice') }}</div>
        @endif
        @yield('content')
    </main>

    <footer class="border-top py-4">
        <div class="container footer-inner d-flex flex-column flex-sm-row justify-content-between align-items-sm-center gap-2 small text-secondary">
            <span>مساحات عملية لاجتماعاتك وأعمالك، بحجز واضح وخطوات بسيطة.</span>
            <a class="footer-link" href="{{ route('spaces.index') }}">العودة إلى المساحات</a>
        </div>
    </footer>
</body>
</html>
