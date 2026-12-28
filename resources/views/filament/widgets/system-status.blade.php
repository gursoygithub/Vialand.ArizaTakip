<x-filament-widgets::widget>
@if ($visible)
<style>
    .sl{--c:#15803d;display:flex;align-items:center;gap:12px;padding:11px 18px;border-radius:14px;background:#fff;border:1px solid rgba(148,163,184,.25);font-size:.9rem;transition:border-color .15s}
    .sl:hover{border-color:var(--c)}
    .dark .sl{--c:#4ade80;background:rgb(var(--gray-900));border-color:rgba(255,255,255,.08)}
    .sl.retry{--c:#b45309}.dark .sl.retry{--c:#fbbf24}
    .sl.bad{--c:#b91c1c;padding:15px 18px;background:#fef2f2;border-color:#fecaca}
    .dark .sl.bad{--c:#fca5a5;background:rgba(239,68,68,.12);border-color:rgba(239,68,68,.35)}
    .sl-dot{flex:none;width:9px;height:9px;border-radius:50%;background:var(--c);box-shadow:0 0 0 4px color-mix(in srgb,var(--c) 18%,transparent)}
    .sl-txt{min-width:0;flex:1}
    .sl b{font-weight:650}.sl.bad b{color:var(--c)}
    .sl small{display:block;margin-top:2px;font-size:.85rem;color:rgb(var(--gray-600))}.dark .sl small{color:rgb(var(--gray-300))}
    .sl-side{flex:none;font-size:.82rem;color:rgb(var(--gray-500))}.dark .sl-side{color:rgb(var(--gray-400))}
    .sl-more{flex:none;display:inline-flex;align-items:center;gap:4px;font-size:.85rem;font-weight:600;color:rgb(var(--primary-600))}.dark .sl-more{color:rgb(var(--primary-400))}
    @media(max-width:640px){.sl-side{display:none}}
</style>
<a href="{{ $url }}" class="sl {{ $summary['level'] }}" wire:poll.15s>
    <span class="sl-dot" aria-hidden="true"></span>
    <span class="sl-txt">
        <b>{{ $summary['title'] }}</b>
        @if ($broken->isNotEmpty())
            <small>{{ $broken->map(fn (array $status): string => $status['check']->problem())->implode(' · ') }}</small>
        @endif
    </span>
    @if ($summary['checked_at'])
        <span class="sl-side">{{ __('ui.system_status_checked', ['time' => $summary['checked_at']->diffForHumans()]) }}</span>
    @endif
    <span class="sl-more">{{ __('ui.system_status_details') }} {{ svg('heroicon-m-chevron-right', '', ['style' => 'width:16px;height:16px']) }}</span>
</a>
@endif
</x-filament-widgets::widget>
