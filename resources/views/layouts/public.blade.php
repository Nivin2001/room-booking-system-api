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
    <style>
    .notification-menu {
        position: relative;
    }

    .notification-trigger {
        width: 42px;
        height: 42px;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        position: relative;
        border: 1px solid #dee2e6;
        border-radius: 50%;
        background: #fff;
        color: #344054;
        cursor: pointer;
        list-style: none;
        font-size: 19px;
    }

    .notification-trigger::-webkit-details-marker {
        display: none;
    }

    .notification-trigger:hover,
    .notification-menu[open] .notification-trigger {
        background: #f8f9fa;
        border-color: #adb5bd;
    }

    .notification-count {
        position: absolute;
        top: -5px;
        left: -5px;
        min-width: 19px;
        height: 19px;
        padding: 0 5px;
        display: flex;
        align-items: center;
        justify-content: center;
        border-radius: 20px;
        background: #dc3545;
        color: #fff;
        font-size: 10px;
        font-weight: 700;
        border: 2px solid #fff;
    }

   .notification-dropdown {
    position: absolute;
    top: calc(100% + 12px);
    left: 0;
    z-index: 1050;
    width: 350px;
    max-width: calc(100vw - 32px);
    max-height: min(480px, 70vh);
    overflow-y: auto;
    overflow-x: hidden;
    background: #fff;
    border: 1px solid #e9ecef;
    border-radius: 14px;
    box-shadow: 0 12px 35px rgba(16, 24, 40, .13);
}

    .notification-dropdown-header,
    .notification-dropdown-footer {
        padding: 14px 16px;
        background: #fff;
    }

    .notification-dropdown-header {
        border-bottom: 1px solid #f0f1f3;
    }

    .notification-dropdown-footer {
        border-top: 1px solid #f0f1f3;
        text-align: center;
    }

    .notification-item {
        display: flex;
        gap: 11px;
        padding: 13px 16px;
        color: inherit;
        text-decoration: none;
        border-bottom: 1px solid #f3f4f6;
        transition: background .15s ease;
    }

    .notification-item:hover {
        background: #f8f9fa;
    }

    .notification-item.unread {
        background: #f2f7ff;
    }

    .notification-item.unread:hover {
        background: #eaf2ff;
    }

    .notification-indicator {
        flex: 0 0 8px;
        width: 8px;
        height: 8px;
        margin-top: 7px;
        border-radius: 50%;
        background: #0d6efd;
    }

    .notification-item.read .notification-indicator {
        background: #d0d5dd;
    }

    .notification-item-content {
        min-width: 0;
        flex: 1;
    }

    .notification-item-title {
        display: block;
        font-size: 13px;
        font-weight: 700;
        margin-bottom: 4px;
    }

    .notification-item-message {
        display: block;
        color: #667085;
        font-size: 12px;
        line-height: 1.6;
        overflow-wrap: anywhere;
    }

    .notification-item-time {
        display: block;
        color: #98a2b3;
        font-size: 11px;
        margin-top: 6px;
    }

    .notification-empty {
        padding: 28px 16px;
        text-align: center;
        color: #667085;
        font-size: 13px;
    }

    .notification-menu[open] .notification-dropdown {
        display: block;
    }

    @media (max-width: 991.98px) {
        .notification-menu {
            width: 100%;
        }

        .notification-trigger {
            width: 100%;
            height: 42px;
            border-radius: 10px;
        }

        .notification-dropdown {
            position: static;
            width: 100%;
            max-width: 100%;
            margin-top: 8px;
            box-shadow: none;
        }
    }
</style>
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
    <details class="notification-menu">
        <summary class="notification-trigger" aria-label="الإشعارات">
            <svg
    width="21"
    height="21"
    viewBox="0 0 24 24"
    fill="none"
    stroke="currentColor"
    stroke-width="1.8"
    stroke-linecap="round"
    stroke-linejoin="round"
    aria-hidden="true"
>
    <path d="M18 8a6 6 0 0 0-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9"/>
    <path d="M10 21h4"/>
</svg>

            @if (($navUnreadNotificationsCount ?? 0) > 0)
                <span class="notification-count">
                    {{ $navUnreadNotificationsCount > 99 ? '99+' : $navUnreadNotificationsCount }}
                </span>
            @endif
        </summary>

        <div class="notification-dropdown">
            <div class="notification-dropdown-header d-flex justify-content-between align-items-center">
                <strong>الإشعارات</strong>

                @if (($navUnreadNotificationsCount ?? 0) > 0)
                    <span class="badge bg-primary rounded-pill">
                        {{ $navUnreadNotificationsCount }} غير مقروء
                    </span>
                @endif
            </div>

            @forelse (($navNotifications ?? collect()) as $notification)
                <a href="{{ route('notifications.open', $notification->id) }}"
                   class="notification-item {{ $notification->read_at ? 'read' : 'unread' }}">
                    <span class="notification-indicator"></span>

                    <span class="notification-item-content">
                        <span class="notification-item-title">
                            {{ $notification->data['title'] ?? 'إشعار جديد' }}
                        </span>

                        <span class="notification-item-message">
                            {{ $notification->data['message'] ?? 'لديك تحديث جديد.' }}
                        </span>

                        <span class="notification-item-time">
                         {{ $notification->created_at?->timezone(config('app.timezone'))->locale('ar')->diffForHumans() }}
                        </span>
                    </span>
                </a>
            @empty
                <div class="notification-empty">
                    لا توجد إشعارات حتى الآن.
                </div>
            @endforelse

            <div class="notification-dropdown-footer">
                <a href="{{ route('notifications.index') }}"
                   class="text-decoration-none small fw-semibold">
                    عرض جميع الإشعارات
                </a>
            </div>
        </div>
    </details>
@endauth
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
    <details class="notification-menu">
        <summary class="notification-trigger" aria-label="الإشعارات">
           <svg
    width="21"
    height="21"
    viewBox="0 0 24 24"
    fill="none"
    stroke="currentColor"
    stroke-width="1.8"
    stroke-linecap="round"
    stroke-linejoin="round"
    aria-hidden="true"
>
    <path d="M18 8a6 6 0 0 0-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9"/>
    <path d="M10 21h4"/>
</svg>

            @if (($navUnreadNotificationsCount ?? 0) > 0)
                <span class="notification-count">
                    {{ $navUnreadNotificationsCount > 99 ? '99+' : $navUnreadNotificationsCount }}
                </span>
            @endif
        </summary>

        <div class="notification-dropdown">
            <div class="notification-dropdown-header d-flex justify-content-between align-items-center">
                <strong>الإشعارات</strong>

                @if (($navUnreadNotificationsCount ?? 0) > 0)
                    <span class="badge bg-primary rounded-pill">
                        {{ $navUnreadNotificationsCount }} غير مقروء
                    </span>
                @endif
            </div>

            @forelse (($navNotifications ?? collect()) as $notification)
                <a href="{{ route('notifications.open', $notification->id) }}"
                   class="notification-item {{ $notification->read_at ? 'read' : 'unread' }}">

                    <span class="notification-indicator"></span>

                    <span class="notification-item-content">
                        <span class="notification-item-title">
                            {{ $notification->data['title'] ?? 'إشعار جديد' }}
                        </span>

                        <span class="notification-item-message">
                            {{ $notification->data['message'] ?? 'لديك تحديث جديد بخصوص حسابك أو حجزك.' }}
                        </span>

                        <span class="notification-item-time">
                            {{ $notification->created_at->diffForHumans() }}
                        </span>
                    </span>
                </a>
            @empty
                <div class="notification-empty">
                    لا توجد إشعارات حتى الآن.
                </div>
            @endforelse

            <div class="notification-dropdown-footer">
                <a href="{{ route('notifications.index') }}"
                   class="text-decoration-none small fw-semibold">
                    عرض جميع الإشعارات
                </a>
            </div>
        </div>
    </details>
@endauth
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
