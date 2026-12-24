<x-filament-widgets::widget>
<style>
    .wh{display:grid;grid-template-columns:minmax(0,1.7fr) repeat(3,minmax(0,.6fr));gap:14px}
    .wh-card{border-radius:1rem;padding:18px 20px;background:#fff;border:1px solid rgba(148,163,184,.25);box-shadow:0 1px 2px rgba(15,23,42,.04),0 10px 24px -18px rgba(15,23,42,.22)}
    .dark .wh-card{background:rgb(var(--gray-900));border-color:rgba(255,255,255,.08)}
    .wh-main{background:linear-gradient(120deg,#ecfdf5 0%,#fff 65%)}
    .dark .wh-main{background:linear-gradient(120deg,rgba(34,197,94,.16) 0%,rgb(var(--gray-900)) 65%)}
    .wh-lbl{font-size:.8rem;font-weight:600;color:rgb(var(--gray-600));display:flex;align-items:center;gap:8px}.dark .wh-lbl{color:rgb(var(--gray-300))}
    .wh-num{font-size:1.7rem;font-weight:750;line-height:1.2;letter-spacing:-.02em;font-variant-numeric:tabular-nums;margin-top:4px}
    .wh-row{display:flex;align-items:center;gap:16px;flex-wrap:wrap;margin-top:6px}.wh-row .wh-num{margin:0}
    .wh-faces{display:flex;flex-wrap:wrap;gap:7px;align-items:center}
    .wh-faces a{border-radius:99px;transition:transform .15s}.wh-faces a:hover{transform:translateY(-2px)}
    .wh-note{font-size:.84rem;color:rgb(var(--gray-500))}.dark .wh-note{color:rgb(var(--gray-400))}
    .wh-live{position:relative;width:9px;height:9px;border-radius:99px;background:#22c55e}
    .wh-live::after{content:'';position:absolute;inset:0;border-radius:99px;background:inherit;animation:wh-ping 2s ease-out infinite}
    @keyframes wh-ping{0%{transform:scale(1);opacity:.6}70%,100%{transform:scale(2.7);opacity:0}}
    @media(max-width:900px){.wh{grid-template-columns:repeat(3,minmax(0,1fr))}.wh-main{grid-column:1/-1}.wh-card{padding:14px}}
    @media(prefers-reduced-motion:reduce){.wh-live::after{animation:none}.wh-faces a{transition:none}.wh-faces a:hover{transform:none}}
</style>
<div class="wh" wire:poll.30s>
    <div class="wh-card wh-main">
        <div class="wh-lbl"><span @class(['wh-live' => $onlineCount > 0])></span>{{ __('ui.users_online_now') }}</div>
        <div class="wh-row">
            <span class="wh-num">{{ $onlineCount }}</span>
            @if ($onlineCount > 0)
                <span class="wh-faces">
                    @foreach ($online as ['user' => $person, 'url' => $url])
                        @php($hint = $person->name.' · '.$person->lastSeenViaLabel())
                        <a wire:key="face-{{ $person->id }}" @if ($url) href="{{ $url }}" @endif title="{{ $hint }}" aria-label="{{ $hint }}">@include('filament.resources.users.avatar', ['user' => $person, 'size' => 36])</a>
                    @endforeach
                    @if ($more > 0)<span class="wh-note">+{{ $more }}</span>@endif
                </span>
            @else
                <span class="wh-note">{{ __('ui.users_online_nobody') }}</span>
            @endif
        </div>
    </div>
    @foreach ([[__('ui.users_seen_today'), $today], [__('ui.users_seen_week'), $week], [__('ui.users_total'), $total]] as [$label, $value])
        <div class="wh-card"><div class="wh-lbl">{{ $label }}</div><div class="wh-num">{{ $value }}</div></div>
    @endforeach
</div>
</x-filament-widgets::widget>
