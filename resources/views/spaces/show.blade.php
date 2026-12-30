@extends('layouts.public')

@section('title', (filled(trim((string) $space->title)) ? $space->title : 'مساحة بدون اسم #'.$space->id).' | '.config('app.name', 'Room Booking'))
@section('description', \Illuminate\Support\Str::limit($space->description ?: 'تفاصيل المساحة المتاحة.', 155))

@section('content')
    @php($mainImage = $space->getFirstMediaUrl('images'))
    <nav aria-label="مسار الصفحة" class="small mb-4">
        <a href="{{ route('spaces.index') }}" class="text-secondary">المساحات</a>
        <span class="text-secondary mx-2" aria-hidden="true">/</span>
        <span class="text-dark"><x-space-name :space="$space" /></span>
    </nav>

    <div class="row g-4 g-xl-5 align-items-start">
        <div class="col-lg-7">
            <div class="space-detail-image">
                <div class="space-detail-placeholder p-5" aria-hidden="true">
                    <div>
                        <span class="detail-icon mx-auto mb-3"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5"><path d="M3 21h18M5 21V7l7-4 7 4v14M9 21v-6h6v6"/></svg></span>
                        <span class="d-block">لا توجد صورة مضافة لهذه المساحة</span>
                    </div>
                </div>
                @if ($mainImage !== '')
                    <img src="{{ $mainImage }}" data-fallback="{{ asset('images/space-placeholder.svg') }}" alt="صورة مساحة: {{ filled(trim((string) $space->title)) ? $space->title : 'مساحة #'.$space->id }}" onerror="this.onerror=null;this.src=this.dataset.fallback">
                @else
                    <img src="{{ asset('images/space-placeholder.svg') }}" alt="صورة افتراضية للمساحة" onerror="this.style.display='none'">
                @endif
            </div>
            @if ($space->description)
                <section class="mt-4 px-1" aria-labelledby="about-space">
                    <p class="section-kicker mb-1">عن المساحة</p>
                    <h2 id="about-space" class="h4 fw-bold mb-2">مكان مناسب للعمل معًا</h2>
                    <p class="text-secondary lh-lg mb-0">{{ $space->description }}</p>
                </section>
            @endif
        </div>

        <div class="col-lg-5">
            <div class="d-flex flex-wrap align-items-center gap-2 mb-3">
                <span class="availability-badge position-static">متاحة للحجز</span>
                @if ($space->categories->isNotEmpty())
                    @foreach ($space->categories as $category)
                        <span class="space-tag small"><x-category-name :category="$category" /></span>
                    @endforeach
                @endif
            </div>
            <h1 class="space-detail-title display-6 fw-bold mb-3"><x-space-name :space="$space" /></h1>
            <p class="space-location d-flex align-items-center gap-2 mb-4">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M20 10c0 5-8 12-8 12S4 15 4 10a8 8 0 1 1 16 0Z"/><circle cx="12" cy="10" r="2.5"/></svg>
                <x-space-location :space="$space" />
            </p>

            <section class="detail-info-card" aria-labelledby="space-info-heading">
                <h2 id="space-info-heading" class="h6 fw-bold mb-3">تفاصيل تساعدك على الاختيار</h2>
                <div class="d-flex flex-column gap-3">
                    <div class="d-flex align-items-center gap-3">
                        <span class="detail-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7"><circle cx="12" cy="8" r="4"/><path d="M4 21a8 8 0 0 1 16 0"/></svg></span>
                        <div><div class="small text-secondary">السعة القصوى</div><div class="fw-semibold">{{ $space->capacity ? $space->capacity.' أشخاص' : 'غير محددة' }}</div></div>
                    </div>
                    <div class="d-flex align-items-center gap-3">
                        <span class="detail-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/></svg></span>
                        <div><div class="small text-secondary">السعر لكل ساعة</div><div class="fw-semibold">{{ number_format((float) $space->price_per_hour, 2) }} {{ strtoupper($space->currency ?? 'USD') }}</div></div>
                    </div>
                    @if ($space->opening_hour || $space->closing_hour)
                        <div class="d-flex align-items-center gap-3">
                            <span class="detail-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7"><rect x="3" y="5" width="18" height="16" rx="2"/><path d="M16 3v4M8 3v4M3 10h18"/></svg></span>
                            <div><div class="small text-secondary">ساعات التشغيل</div><div class="fw-semibold" dir="ltr">{{ $space->opening_hour ?: '—' }} – {{ $space->closing_hour ?: '—' }}</div></div>
                        </div>
                    @endif
                </div>
            </section>

            <div class="d-grid gap-2 mt-4">
                <a href="{{ route('spaces.bookings.create', $space->id) }}" class="btn btn-brand btn-lg">تحقق من المواعيد واحجز</a>
                <a href="{{ route('spaces.index') }}" class="btn btn-outline-secondary">العودة إلى المساحات</a>
            </div>
            <p class="small text-secondary mt-3 mb-0">يتطلب إنشاء الحجز تسجيل الدخول بحساب عميل. يعيد النظام التحقق من التوفر عند التأكيد.</p>
        </div>
    </div>
@endsection
