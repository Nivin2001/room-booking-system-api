@extends('layouts.public')

@section('title', 'استكشف المساحات | '.config('app.name', 'Room Booking'))
@section('description', 'اعثر على مساحة مناسبة لاجتماعك أو يوم عملك.')

@section('content')
    @if (session('booking_notice'))
        <div class="alert alert-info" role="status">{{ session('booking_notice') }}</div>
    @endif

    <section class="hero-panel p-4 p-md-5 mb-5" aria-labelledby="page-title">
        <div class="hero-content row align-items-center g-4 g-xl-5">
            <div class="col-lg-7">
                <span class="hero-eyebrow mb-3">مساحات تلهم أفضل أفكارك</span>
                <h1 id="page-title" class="hero-title fw-bold mb-3">مساحتك المناسبة، <span class="d-block">على بُعد خطوة.</span></h1>
                <p class="lead hero-copy mb-4">اعثر على مكان يجمع فريقك، وابدأ حجزك بوضوح من اختيار المساحة حتى تأكيد الموعد.</p>
                <div class="hero-trust">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="m12 3 8 4v5c0 4.5-3 7.5-8 9-5-1.5-8-4.5-8-9V7l8-4Z"/><path d="m9 12 2 2 4-4"/></svg>
                    <span>توفر محدث، وأسعار واضحة قبل إرسال الحجز</span>
                </div>
            </div>
            <div class="col-lg-5">
                <form action="{{ route('spaces.index') }}" method="GET" class="hero-search" role="search">
                    <label for="space-search" class="visually-hidden">ابحث عن مساحة</label>
                    <input id="space-search" name="q" value="{{ $search }}" class="form-control" type="search" placeholder="اسم المساحة أو موقعها" aria-label="ابحث بالاسم أو الموقع">
                    <button class="btn btn-brand px-4" type="submit">ابحث</button>
                </form>
                <div class="hero-count small mt-3">{{ $spaces->total() }} مساحة متاحة للاكتشاف</div>
            </div>
        </div>
    </section>

    <section aria-labelledby="spaces-heading">
        <div class="section-head d-flex flex-wrap justify-content-between align-items-end gap-2">
            <div>
                <p class="section-kicker mb-1">اختر ما يناسب خطتك</p>
                <h2 id="spaces-heading" class="section-title h3 fw-bold mb-0">مساحات متاحة للحجز</h2>
            </div>
            @if ($search !== '')
                <a href="{{ route('spaces.index') }}" class="link-secondary">مسح البحث</a>
            @endif
        </div>

        @if ($spaces->isEmpty())
            <div class="empty-state">
                <div class="detail-icon mx-auto mb-3" aria-hidden="true">
                    <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><circle cx="11" cy="11" r="7"/><path d="m20 20-4-4"/></svg>
                </div>
                <h3 class="h5 fw-bold">لا توجد نتائج مطابقة</h3>
                <p class="text-secondary mb-3">جرّب كلمة بحث أخرى أو امسح البحث لعرض المساحات المتاحة.</p>
                @if ($search !== '')<a href="{{ route('spaces.index') }}" class="btn btn-outline-secondary">عرض جميع المساحات</a>@endif
            </div>
        @else
            <div class="row g-4">
                @foreach ($spaces as $space)
                    @php($mainImage = $space->getFirstMediaUrl('images'))
                    <div class="col-sm-6 col-xl-4">
                        <article class="card space-card">
                            <a href="{{ route('spaces.show', $space) }}" class="space-image" aria-label="تفاصيل مساحة: {{ filled(trim((string) $space->title)) ? $space->title : 'بدون اسم رقم '.$space->id }}">
                                <div class="image-placeholder" aria-hidden="true">
                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.2"><path d="M3 21h18M5 21V7l7-4 7 4v14M9 21v-6h6v6M8 9h.01M12 9h.01M16 9h.01"/></svg>
                                </div>
                                @if ($mainImage !== '')
                                    <img src="{{ $mainImage }}" data-fallback="{{ asset('images/space-placeholder.svg') }}" alt="صورة مساحة: {{ filled(trim((string) $space->title)) ? $space->title : 'بدون اسم رقم '.$space->id }}" loading="lazy" onerror="this.onerror=null;this.src=this.dataset.fallback">
                                @else
                                    <img src="{{ asset('images/space-placeholder.svg') }}" alt="صورة افتراضية للمساحة" loading="lazy" onerror="this.remove()">
                                @endif
                                <span class="availability-badge">متاحة</span>
                            </a>
                            <div class="card-body p-4 d-flex flex-column">
                                <div class="d-flex justify-content-between align-items-start gap-2 mb-2">
                                    <h3 class="space-card-title h5 fw-bold mb-0"><a href="{{ route('spaces.show', $space) }}"><x-space-name :space="$space" /></a></h3>
                                    @if ($space->capacity)
                                        <span class="capacity-badge badge rounded-pill">حتى {{ $space->capacity }} شخصًا</span>
                                    @endif
                                </div>
                                <p class="space-location small mb-3 d-flex align-items-center gap-2">
                                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M20 10c0 5-8 12-8 12S4 15 4 10a8 8 0 1 1 16 0Z"/><circle cx="12" cy="10" r="2.5"/></svg>
                                    <x-space-location :space="$space" />
                                </p>
                                @if ($space->description)
                                    <p class="space-description small flex-grow-1">{{ \Illuminate\Support\Str::limit($space->description, 110) }}</p>
                                @else
                                    <div class="flex-grow-1"></div>
                                @endif
                                @if ($space->categories->isNotEmpty())
                                    <div class="space-tags mb-3">
                                        @foreach ($space->categories->take(3) as $category)
                                            <span class="space-tag small"><x-category-name :category="$category" /></span>
                                        @endforeach
                                    </div>
                                @endif
                                <div class="space-card-footer d-flex align-items-center justify-content-between gap-2 mt-auto">
                                    <div><span class="price-amount">{{ number_format((float) $space->price_per_hour, 2) }}</span><span class="price-unit"> {{ strtoupper($space->currency ?? 'USD') }} / ساعة</span></div>
                                    <a href="{{ route('spaces.show', $space) }}" class="btn btn-sm btn-outline-success px-3">عرض التفاصيل <span aria-hidden="true">←</span></a>
                                </div>
                            </div>
                        </article>
                    </div>
                @endforeach
            </div>

            @if ($spaces->hasPages())
                <nav class="d-flex justify-content-center align-items-center gap-3 mt-5" aria-label="صفحات المساحات">
                    @if ($spaces->previousPageUrl())<a class="btn btn-outline-secondary px-3" href="{{ $spaces->previousPageUrl() }}">السابق</a>@endif
                    <span class="small text-secondary">صفحة {{ $spaces->currentPage() }} من {{ $spaces->lastPage() }}</span>
                    @if ($spaces->nextPageUrl())<a class="btn btn-outline-secondary px-3" href="{{ $spaces->nextPageUrl() }}">التالي</a>@endif
                </nav>
            @endif
        @endif
    </section>
@endsection
