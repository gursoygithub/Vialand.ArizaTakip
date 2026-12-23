@php
    use App\Support\MyWork;

    $tiles = [
        MyWork::APPROVE => [__('ui.work_approve'), 'heroicon-o-shield-check', '#7c3aed', '#a78bfa'],
        MyWork::ANSWER => [__('ui.work_answer'), 'heroicon-o-chat-bubble-left-ellipsis', '#b45309', '#fbbf24'],
        MyWork::CONFIRM => [__('ui.work_confirm'), 'heroicon-o-hand-thumb-up', '#15803d', '#4ade80'],
        MyWork::ASSIGNED => [__('ui.work_assigned'), 'heroicon-o-wrench-screwdriver', '#1d4ed8', '#60a5fa'],
        MyWork::POOL => [__('ui.work_pool'), 'heroicon-o-inbox-stack', '#475569', '#cbd5e1'],
    ];
    $shown = array_filter($tiles, fn (string $group): bool => $counts[$group] > 0, ARRAY_FILTER_USE_KEY);
@endphp

<x-filament-widgets::widget>
<style>
    .dw{position:relative;overflow:hidden;border-radius:1.25rem;padding:26px 28px;background:linear-gradient(120deg,#eff6ff 0%,#fff 60%);box-shadow:0 1px 2px rgba(15,23,42,.04),0 10px 24px -18px rgba(15,23,42,.22);border:1px solid rgba(148,163,184,.25)}
    .dark .dw{background:linear-gradient(120deg,rgba(37,99,235,.22) 0%,rgb(var(--gray-900)) 60%);border-color:rgba(255,255,255,.08)}
    .dw-top{display:flex;flex-wrap:wrap;align-items:center;gap:16px}
    .dw h2{font-size:1.55rem;font-weight:750;letter-spacing:-.02em;line-height:1.25}
    .dw-sub{font-size:.95rem;color:rgb(var(--gray-600));margin-top:4px}.dark .dw-sub{color:rgb(var(--gray-300))}
    .dw-date{font-size:.8rem;font-weight:600;color:rgb(var(--gray-500));margin-bottom:4px}.dark .dw-date{color:rgb(var(--gray-400))}
    .dw-act{margin-left:auto;display:flex;flex-wrap:wrap;gap:10px}
    .dw-btn{display:inline-flex;align-items:center;gap:8px;padding:11px 18px;border-radius:12px;font-weight:650;font-size:.92rem;transition:transform .15s,background .15s}
    .dw-btn.main{background:#2563eb;color:#fff}.dw-btn.main:hover{background:#1d4ed8;transform:translateY(-1px)}
    .dw-btn.side{background:rgba(148,163,184,.16)}.dw-btn.side:hover{background:rgba(148,163,184,.28)}
    .dw-tiles{display:grid;grid-template-columns:repeat(auto-fit,minmax(170px,1fr));gap:12px;margin-top:22px}
    .dw-tile{--c:var(--l);display:flex;align-items:center;gap:12px;text-align:left;padding:14px;border-radius:14px;background:#fff;border:1px solid rgba(148,163,184,.3);transition:transform .15s,border-color .15s}
    .dark .dw-tile{--c:var(--d);background:rgba(255,255,255,.04);border-color:rgba(255,255,255,.1)}
    .dw-tile:hover{transform:translateY(-2px);border-color:var(--c)}
    .dw-ico{flex:none;width:42px;height:42px;border-radius:12px;display:flex;align-items:center;justify-content:center;color:var(--c);background:color-mix(in srgb,var(--c) 14%,transparent)}
    .dw-num{font-size:1.45rem;font-weight:750;line-height:1.1;font-variant-numeric:tabular-nums;color:var(--c)}
    .dw-lbl{font-size:.8rem;line-height:1.3;color:rgb(var(--gray-600))}.dark .dw-lbl{color:rgb(var(--gray-300))}
    @media(max-width:640px){.dw{padding:20px 18px}.dw-act{margin-left:0;width:100%}.dw-btn{flex:1;justify-content:center}.dw-tiles{grid-template-columns:repeat(2,minmax(0,1fr))}.dw-tile{padding:12px;gap:10px}.dw-ico{width:36px;height:36px}}
    @media(prefers-reduced-motion:reduce){.dw-btn,.dw-tile{transition:none}.dw-btn:hover,.dw-tile:hover{transform:none}}
</style>
<div class="dw" wire:poll.60s>
    <div class="dw-top">
        <div>
            <div class="dw-date">{{ $date }}</div>
            <h2>{{ $greeting }}, {{ $name }}</h2>
            <p class="dw-sub">{{ $waiting > 0 ? __('ui.work_waiting', ['count' => $waiting]) : __('ui.work_nothing') }}</p>
        </div>
        <div class="dw-act">
            @if ($reportUrl)
                <a class="dw-btn side" href="{{ $reportUrl }}">{{ svg('heroicon-o-presentation-chart-line', '', ['style' => 'width:19px;height:19px;flex:none']) }}{{ __('ui.work_report') }}</a>
            @endif
            @if ($createUrl)
                <a class="dw-btn main" href="{{ $createUrl }}">{{ svg('heroicon-o-plus', '', ['style' => 'width:19px;height:19px']) }}{{ __('ui.new_request') }}</a>
            @endif
        </div>
    </div>

    @if ($shown !== [])
        <div class="dw-tiles">
            @foreach ($shown as $group => [$label, $icon, $light, $dark])
                {{-- Shows exactly these requests in the list below. --}}
                <button type="button" class="dw-tile" style="--l:{{ $light }};--d:{{ $dark }};" wire:key="tile-{{ $group }}"
                        wire:click="$dispatch('show-work', { group: '{{ $group }}' })"
                        x-on:click="document.getElementById('islerim')?.scrollIntoView({ behavior: 'smooth', block: 'start' })">
                    <span class="dw-ico">{{ svg($icon, '', ['style' => 'width:22px;height:22px']) }}</span>
                    <span><span class="dw-num">{{ $counts[$group] }}</span><br><span class="dw-lbl">{{ $label }}</span></span>
                </button>
            @endforeach
        </div>
    @endif
</div>
</x-filament-widgets::widget>
