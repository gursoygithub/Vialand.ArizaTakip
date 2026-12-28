<x-filament-panels::page>
<style>
    .st{--ok:#15803d;--retry:#b45309;--bad:#b91c1c;--waiting:#64748b;--card:#fff;--line:rgba(148,163,184,.25);--muted:rgb(var(--gray-500));display:grid;gap:20px}
    .dark .st{--ok:#4ade80;--retry:#fbbf24;--bad:#fca5a5;--waiting:#94a3b8;--card:rgb(var(--gray-900));--line:rgba(255,255,255,.09);--muted:rgb(var(--gray-400))}
    .st .ok{--c:var(--ok)}.st .retry{--c:var(--retry)}.st .bad{--c:var(--bad)}.st .waiting{--c:var(--waiting)}
    .st-head{display:flex;align-items:center;gap:18px;padding:24px 26px;border-radius:18px;border:1px solid color-mix(in srgb,var(--c) 28%,transparent);background:linear-gradient(100deg,color-mix(in srgb,var(--c) 12%,var(--card)),var(--card) 65%)}
    .st-ico{flex:none;display:flex;align-items:center;justify-content:center;width:52px;height:52px;border-radius:16px;color:var(--c);background:color-mix(in srgb,var(--c) 15%,transparent)}
    .st-head h2{font-size:1.35rem;font-weight:700;letter-spacing:-.02em;line-height:1.3}
    .st-head p{margin-top:3px;font-size:.88rem;color:var(--muted)}
    .st-prob{padding:18px 22px;border-radius:16px;border:1px solid color-mix(in srgb,var(--c) 30%,transparent);background:color-mix(in srgb,var(--c) 6%,var(--card))}
    .st-prob h3{font-size:1.02rem;font-weight:700;color:var(--c)}
    .st-prob p{margin-top:3px;font-size:.92rem;line-height:1.55}
    .st-prob dl{display:grid;grid-template-columns:auto 1fr;gap:4px 14px;margin-top:10px;font-size:.88rem;line-height:1.5}
    .st-prob dt{color:var(--muted)}
    .st-cols{display:grid;grid-template-columns:repeat(auto-fit,minmax(310px,1fr));gap:20px;align-items:start}
    .st-card{border-radius:16px;border:1px solid var(--line);background:var(--card);overflow:hidden}
    .st-card h3{padding:16px 20px 10px;font-size:.95rem;font-weight:700}
    .st-row{display:grid;grid-template-columns:20px minmax(0,1fr) auto;gap:2px 12px;align-items:center;padding:12px 20px;border-top:1px solid var(--line)}
    .st-row>svg{width:20px;height:20px;color:var(--muted)}
    .st-name{font-size:.92rem;font-weight:550}
    .st-name small{display:block;font-size:.78rem;font-weight:400;color:var(--muted)}
    .st-state{display:inline-flex;align-items:center;gap:8px;font-size:.84rem;text-align:right;color:var(--muted)}
    .st-row.bad .st-state,.st-row.retry .st-state{color:var(--c);font-weight:600}
    .st-state i{flex:none;width:8px;height:8px;border-radius:50%;background:var(--c)}
    .st-row.waiting .st-state i{background:none;border:2px solid var(--c)}
    .st-note{grid-column:2/-1;font-size:.82rem;color:var(--muted)}
    .st-site{grid-column:2/-1;font-size:.78rem;color:var(--muted)}.st-site span{white-space:nowrap}
    .st-bar{grid-column:2/-1;height:6px;margin-top:6px;border-radius:9px;background:var(--line);overflow:hidden}
    .st-bar span{display:block;height:100%;border-radius:9px;background:var(--c)}
    .st-who{font-size:.86rem;color:var(--muted);line-height:1.6}.st-who b{color:rgb(var(--gray-700));font-weight:600}.dark .st-who b{color:rgb(var(--gray-200))}
    @media(max-width:640px){.st-head{padding:18px;gap:14px}.st-ico{width:44px;height:44px}.st-head h2{font-size:1.12rem}.st-cols{grid-template-columns:1fr}}
</style>
<div class="st" wire:poll.15s>
    <section class="st-head {{ $summary['level'] }}">
        <span class="st-ico" aria-hidden="true">{{ svg($summary['level'] === 'ok' ? 'heroicon-o-check-circle' : 'heroicon-o-exclamation-triangle', '', ['style' => 'width:28px;height:28px']) }}</span>
        <div>
            <h2>{{ $summary['title'] }}</h2>
            <p>
                @if ($summary['checked_at']){{ __('ui.system_status_checked', ['time' => $summary['checked_at']->diffForHumans()]) }} · @endif{{ __('ui.system_status_live') }}
            </p>
        </div>
    </section>

    @foreach ($broken as $status)
        <section class="st-prob bad" wire:key="problem-{{ $status['check']->value }}">
            <h3>{{ $status['check']->problem() }}</h3>
            <p>{{ $status['check']->impact() }}</p>
            <dl>
                <dt>{{ __('ui.system_mail_reason') }}</dt><dd>{{ $status['reason'] }}</dd>
                <dt>{{ __('ui.system_mail_advice') }}</dt><dd>{{ $status['advice'] }}</dd>
            </dl>
        </section>
    @endforeach

    <div class="st-cols">
        @foreach (['requests', 'people', 'server'] as $group)
            @continue(! $groups->has($group))
            <section class="st-card" wire:key="group-{{ $group }}">
                <h3>{{ __("ui.system_group_{$group}") }}</h3>
                @foreach ($groups[$group] as $status)
                    <div class="st-row {{ $status['level'] }}" wire:key="check-{{ $status['check']->value }}">
                        {{ svg($status['check']->icon()) }}
                        <span class="st-name">{{ $status['check']->title() }}@if ($status['check']->site() === null)<small>{{ $status['check']->schedule() }}</small>@endif</span>
                        <span class="st-state" @if ($status['last_success_at']) title="{{ $status['last_success_at']->format('d.m.Y H:i') }}" @endif>{{ $status['state'] }}<i aria-hidden="true"></i></span>
                        @if ($status['check']->site() !== null)
                            <span class="st-site"><span>{{ $status['check']->site() }}</span> · {{ $status['check']->schedule() }}</span>
                        @endif
                        @if ($status['level'] === 'retry')
                            <span class="st-note">{{ $status['reason'] }}</span>
                        @endif
                        @if ($status['percent'] !== null)
                            <span class="st-bar" aria-hidden="true"><span style="width:{{ $status['percent'] }}%"></span></span>
                        @endif
                    </div>
                @endforeach
            </section>
        @endforeach
    </div>

    <p class="st-who"><b>{{ __('ui.system_recipients') }}:</b> {{ $recipients->implode(', ') ?: '-' }}<br>{{ __('ui.system_recipients_help') }}</p>
</div>
</x-filament-panels::page>
