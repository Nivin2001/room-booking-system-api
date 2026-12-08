@props(['provider'])

@if ($provider === 'demo')
    <span {{ $attributes->class(['badge', 'text-bg-info']) }}>بيانات دفع تجريبية · ليست تحصيلًا فعليًا</span>
@endif
