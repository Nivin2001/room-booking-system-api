
@extends('layouts.public')

@section('title', 'الإشعارات')

@section('content')
    <div class="container px-0">

        {{-- Page Header --}}
        <div class="d-flex flex-column flex-md-row justify-content-between align-items-md-center gap-3 mb-4">
            <div>
                <h1 class="h3 fw-bold mb-2">الإشعارات</h1>
                <p class="text-secondary mb-0">
                    تابعي آخر التحديثات المتعلقة بحجوزاتك ومدفوعاتك.
                </p>
            </div>

            @if ($unreadCount > 0)
                <form method="POST" action="{{ route('notifications.read-all') }}">
                    @csrf
                    <button type="submit" class="btn btn-outline-primary rounded-3">
                        <span aria-hidden="true">✓</span>
                        تحديد الكل كمقروء
                    </button>
                </form>
            @endif
        </div>

        {{-- Notification Statistics --}}
        <div class="row g-3 mb-4">
            <div class="col-6 col-md-4">
                <div class="card border-0 shadow-sm rounded-4 h-100">
                    <div class="card-body p-3">
                        <p class="text-secondary small mb-2">غير مقروء</p>
                        <div class="d-flex align-items-center gap-2">
                            <span class="text-primary fs-4 fw-bold">
                                {{ $unreadCount }}
                            </span>
                            <span class="badge rounded-pill text-bg-primary">
                                جديد
                            </span>
                        </div>
                    </div>
                </div>
            </div>

            <div class="col-6 col-md-4">
                <div class="card border-0 shadow-sm rounded-4 h-100">
                    <div class="card-body p-3">
                        <p class="text-secondary small mb-2">إجمالي الإشعارات</p>
                        <span class="fs-4 fw-bold text-dark">
                            {{ $notifications->total() }}
                        </span>
                    </div>
                </div>
            </div>
        </div>

        {{-- Notifications List --}}
        <div class="d-flex align-items-center justify-content-between mb-3">
            <h2 class="h5 fw-bold mb-0">آخر التحديثات</h2>
            <span class="text-secondary small">
                {{ $notifications->count() }} في هذه الصفحة
            </span>
        </div>

        @forelse ($notifications as $notification)
            @php
                $data = $notification->data ?? [];
                $isUnread = is_null($notification->read_at);
                $title = $data['title'] ?? 'إشعار جديد';
                $message = $data['message'] ?? 'لديك تحديث جديد.';
            @endphp

            <article class="card border rounded-4 shadow-sm mb-3
                {{ $isUnread ? 'border-primary bg-light' : 'border-light bg-white' }}">

                <div class="card-body p-3 p-md-4">

                    <div class="d-flex justify-content-between align-items-start gap-3">

                        <div class="flex-grow-1 min-w-0">

                            {{-- Title and Status --}}
                            <div class="d-flex align-items-center flex-wrap gap-2 mb-2">
                                <h3 class="h6 fw-bold mb-0">
                                    {{ $title }}
                                </h3>

                                @if ($isUnread)
                                    <span class="badge rounded-pill text-bg-primary">
                                        جديد
                                    </span>
                                @else
                                    <span class="badge rounded-pill text-bg-light border text-secondary">
                                        مقروء
                                    </span>
                                @endif
                            </div>

                            {{-- Message --}}
                            <p class="text-secondary mb-3">
                                {{ $message }}
                            </p>

                            {{-- Date --}}
                            <div class="d-flex align-items-center gap-2 text-muted small">
                                <span aria-hidden="true">◷</span>
                                <time datetime="{{ $notification->created_at?->toIso8601String() }}">
                                    {{ $notification->created_at?->timezone(config('app.timezone'))->locale('ar')->translatedFormat('d F Y، H:i') }}
                                </time>
                            </div>

                        </div>

                        {{-- Unread Indicator --}}
                        @if ($isUnread)
                            <span
                                class="rounded-circle bg-primary flex-shrink-0"
                                style="width: 10px; height: 10px; margin-top: 7px;"
                                aria-label="إشعار غير مقروء"
                            ></span>
                        @endif

                    </div>

                    {{-- Actions --}}
                    <div class="d-flex flex-wrap gap-2 mt-3 pt-3 border-top">

                        <a href="{{ route('notifications.open', $notification->id) }}"
                           class="btn btn-primary btn-sm rounded-3 px-3">
                            عرض التفاصيل
                        </a>

                        @if ($isUnread)
                            <form method="POST"
                                  action="{{ route('notifications.read', $notification->id) }}">
                                @csrf

                                <button type="submit"
                                        class="btn btn-outline-secondary btn-sm rounded-3 px-3">
                                    تحديد كمقروء
                                </button>
                            </form>
                        @endif

                    </div>
                </div>
            </article>

        @empty
            <div class="card border-0 shadow-sm rounded-4">
                <div class="card-body text-center py-5 px-3">
                    <div class="mb-3" aria-hidden="true">
                        <span class="fs-1">🔔</span>
                    </div>

                    <h2 class="h5 fw-bold mb-2">
                        لا توجد إشعارات حاليًا
                    </h2>

                    <p class="text-secondary mb-0">
                        ستظهر هنا التحديثات المتعلقة بحجوزاتك عند توفرها.
                    </p>
                </div>
            </div>
        @endforelse

        {{-- Pagination --}}
        @if ($notifications->hasPages())
            <div class="mt-4 d-flex justify-content-center">
                {{ $notifications->links() }}
            </div>
        @endif

    </div>
@endsection
