@extends('layouts.public')

@section('title', 'حجز '.(filled(trim((string) $space->title)) ? $space->title : 'مساحة #'.$space->id).' | '.config('app.name', 'Room Booking'))

@section('content')
    <nav aria-label="مسار الصفحة" class="small mb-4">
        <a href="{{ route('spaces.index') }}" class="text-secondary">المساحات</a>
        <span class="text-secondary mx-2" aria-hidden="true">/</span>
        <a href="{{ route('spaces.show', $space->id) }}" class="text-secondary"><x-space-name :space="$space" /></a>
        <span class="text-secondary mx-2" aria-hidden="true">/</span>
        <span class="text-dark">اختيار الموعد</span>
    </nav>

    <div class="row g-4 g-xl-5 justify-content-center align-items-start">
        <div class="col-lg-7 col-xl-7">
            <section class="booking-form-card p-4 p-md-5" aria-labelledby="booking-title">
                <div class="booking-step mb-3"><span class="booking-step-number">1</span><span>اختر موعدك</span></div>
                <h1 id="booking-title" class="h2 fw-bold mb-2">احجز وقتًا يناسبك</h1>
                <p class="text-secondary mb-4">المواعيد المتاحة أدناه محسوبة حسب ساعات تشغيل المساحة والحجوزات الحالية.</p>

                @if ($errors->any())
                    <div class="alert alert-danger" role="alert" aria-live="polite">
                        <strong class="d-block mb-1">تعذر حفظ الحجز</strong>
                        <ul class="mb-0">@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
                    </div>
                @endif

                <form method="GET" action="{{ route('spaces.bookings.create', $space->id) }}" class="mb-4">
                    <label for="date" class="form-label fw-semibold">تاريخ الحجز</label>
                    <div class="input-group">
                        <input id="date" name="date" type="date" class="form-control" value="{{ old('date', $date) }}" required aria-describedby="date-help">
                        <button class="btn btn-outline-secondary px-3" type="submit">عرض المواعيد</button>
                    </div>
                    <div id="date-help" class="form-text">اختر يومًا لعرض الفترات المتاحة.</div>
                </form>

                <form method="POST" action="{{ route('spaces.bookings.store', $space->id) }}">
                    @csrf
                    <input type="hidden" name="date" value="{{ old('date', $date) }}">
                    <label for="slot" class="form-label fw-semibold">الفترة الزمنية <span class="text-secondary fw-normal">(ساعة واحدة)</span></label>
                    <select id="slot" name="slot" dir="ltr" class="form-select text-start @error('slot') is-invalid @enderror" aria-describedby="slot-help estimated-total" required>
                        <option value="">اختر فترة متاحة</option>
                        @foreach ($slots as $slot)
                            @if ($slot['available'])
                                <option value="{{ $slot['time'] }}" data-total="{{ number_format((float) $slot['estimated_total'], 2, '.', '') }}" @selected(old('slot') === $slot['time'])>{{ $slot['time'] }} – {{ \Illuminate\Support\Carbon::parse($slot['end'])->format('H:i') }} · {{ number_format((float) $slot['estimated_total'], 2) }} {{ strtoupper($space->currency ?? 'USD') }}</option>
                            @endif
                        @endforeach
                    </select>
                    <div id="slot-help" class="form-text">السعر النهائي يحدده Backend بناءً على المدة والمساحة.</div>
                    @error('slot')<div class="invalid-feedback">{{ $message }}</div>@enderror

                    <div class="booking-total mt-4 p-3 p-md-4" role="status" aria-live="polite">
                        <div class="d-flex justify-content-between align-items-center gap-3">
                            <div><div class="small text-secondary">الإجمالي المتوقع</div><div class="small text-secondary">لا يتم الدفع عند إنشاء الحجز</div></div>
                            <strong id="estimated-total" class="h4 mb-0">اختر فترة</strong>
                        </div>
                    </div>

                    @if (collect($slots)->where('available', true)->isEmpty())
                        <div class="alert alert-warning mt-3 mb-0" role="status">لا توجد فترات متاحة في هذا التاريخ. اختر تاريخًا آخر.</div>
                    @endif

                    <div class="d-grid d-sm-flex gap-2 mt-4">
                        <button type="submit" class="btn btn-brand btn-lg px-4" @disabled(collect($slots)->where('available', true)->isEmpty())>متابعة وإنشاء الحجز</button>
                        <a href="{{ route('spaces.show', $space->id) }}" class="btn btn-outline-secondary btn-lg">العودة للتفاصيل</a>
                    </div>
                </form>
            </section>
        </div>

        <aside class="col-lg-5 col-xl-4">
            <section class="booking-summary" aria-labelledby="summary-title">
                <p class="section-kicker mb-1">ملخص المساحة</p>
                <h2 id="summary-title" class="h5 fw-bold mb-3"><x-space-name :space="$space" /></h2>
                <div class="d-flex align-items-start gap-2 text-secondary small mb-3">
                    <svg class="mt-1" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M20 10c0 5-8 12-8 12S4 15 4 10a8 8 0 1 1 16 0Z"/><circle cx="12" cy="10" r="2.5"/></svg>
                    <x-space-location :space="$space" />
                </div>
                <div class="d-flex justify-content-between py-3 border-top border-bottom mb-3">
                    <span class="small text-secondary">السعر لكل ساعة</span>
                    <strong>{{ number_format((float) $space->price_per_hour, 2) }} {{ strtoupper($space->currency ?? 'USD') }}</strong>
                </div>
                @if ($space->capacity)<div class="small text-secondary mb-3">السعة حتى {{ $space->capacity }} شخصًا</div>@endif
                <p class="small text-secondary mb-0">سيُعاد التحقق من التوفر عند إرسال الطلب. إنشاء الحجز لا يعني إتمام الدفع؛ حالة الدفع تُعالج عبر التدفق الحالي المنفصل.</p>
            </section>
        </aside>
    </div>

    <script>
        (() => {
            const slot = document.getElementById('slot');
            const total = document.getElementById('estimated-total');
            const currency = @json(strtoupper($space->currency ?? 'USD'));
            const updateTotal = () => {
                const amount = slot?.selectedOptions?.[0]?.dataset?.total;
                total.textContent = amount ? `${Number(amount).toFixed(2)} ${currency}` : 'اختر فترة';
            };
            slot?.addEventListener('change', updateTotal);
            updateTotal();
        })();
    </script>
@endsection
