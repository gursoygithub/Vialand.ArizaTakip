<x-filament-widgets::widget>
@if ($visible)
<style>
    .ss{--ok:#34d399;--bad:#fb7185;--c:var(--ok);position:relative;overflow:hidden;border-radius:1.25rem;padding:26px 28px;color:#fff;background:radial-gradient(120% 160% at 0 0,rgba(16,185,129,.22) 0%,transparent 45%),linear-gradient(120deg,#0f172a,#1e293b);border:1px solid rgba(148,163,184,.25)}
    .ss.bad{--c:var(--bad);background:radial-gradient(120% 160% at 0 0,rgba(244,63,94,.28) 0%,transparent 45%),linear-gradient(120deg,#0f172a,#1e293b)}
    .ss-top{display:flex;align-items:center;gap:16px}
    .ss-mark{flex:none;width:56px;height:56px;border-radius:50%;display:flex;align-items:center;justify-content:center;color:var(--c);border:2px solid var(--c);box-shadow:0 0 0 7px color-mix(in srgb,var(--c) 18%,transparent)}
    .ss-top p{font-size:.88rem;font-weight:600;color:#cbd5e1}
    .ss-top h2{font-size:1.4rem;font-weight:750;letter-spacing:-.02em;line-height:1.3}
    .ss-problem{margin-top:16px;padding:12px 16px;border-radius:12px;border-left:4px solid var(--bad);background:rgba(244,63,94,.14);font-size:.9rem;line-height:1.55}
    .ss-problem b{display:block;font-size:.95rem}
    .ss-list{display:grid;grid-template-columns:repeat(auto-fill,minmax(175px,1fr));gap:12px;margin-top:22px}
    .ss-item{--i:var(--ok);display:grid;grid-template-columns:24px minmax(0,1fr);column-gap:12px;padding:14px;border-radius:14px;background:rgba(255,255,255,.06)}
    .ss-item.bad{--i:var(--bad);background:rgba(244,63,94,.16)}
    .ss-item svg{width:22px;height:22px;color:var(--i)}
    .ss-item b{font-size:.93rem;font-weight:650;line-height:1.45}
    .ss-item span,.ss-item small{grid-column:2;font-size:.85rem;line-height:1.5}
    .ss-item span{color:var(--i)}.ss-item small{color:#cbd5e1;font-size:.8rem}
    @media(max-width:640px){.ss{padding:20px 18px}.ss-list{grid-template-columns:1fr}}
</style>
@php($fine = $broken->isEmpty() && $statuses->isNotEmpty())
<section @class(['ss', 'bad' => ! $fine]) wire:poll.15s aria-label="{{ __('ui.system_status') }}">
    <div class="ss-top">
        <span class="ss-mark" aria-hidden="true">{{ svg($fine ? 'heroicon-o-shield-check' : 'heroicon-o-exclamation-triangle', '', ['style' => 'width:28px;height:28px']) }}</span>
        <div>
            <p>{{ __('ui.system_status') }}</p>
            <h2>
                @if ($statuses->isEmpty())
                    {{ __('ui.system_status_unknown') }}
                @else
                    {{ $fine ? __('ui.system_status_ok') : __('ui.system_status_broken', ['count' => $broken->count()]) }}
                @endif
            </h2>
        </div>
    </div>

    @foreach ($broken as $status)
        <div class="ss-problem" wire:key="problem-{{ $status['check']->value }}">
            <b>{{ $status['check']->problem() }}</b>
            {{ $status['check']->impact() }} {{ $status['reason'] }} {{ $status['advice'] }}
        </div>
    @endforeach

    <div class="ss-list">
        @foreach ($statuses as $status)
            <div @class(['ss-item', 'bad' => $status['broken']]) wire:key="check-{{ $status['check']->value }}">
                {{ svg($status['check']->icon()) }}
                <b>{{ $status['check']->label() }}</b>
                <span @if ($status['last_success_at']) title="{{ $status['last_success_at']->format('d.m.Y H:i') }}" @endif>{{ $status['state'] }}</span>
                <small>{{ $status['check']->schedule() }}</small>
            </div>
        @endforeach
    </div>
</section>
@endif
</x-filament-widgets::widget>
