{{--
    Top card of a request: its first line as the title, type / status /
    priority, who has it and the SLA time left with a slim bar. Answers
    "what, where does it stand, who, how long" at a glance.
    Inline styles on purpose: Filament's prebuilt CSS does not scan this
    partial (see app/Filament/CLAUDE.md); the card frame reuses Filament's
    own section classes so light and dark mode follow the panel.

    @var array<string, mixed> $summary
--}}
@php
    $hex = ['primary' => '#3b82f6', 'info' => '#0ea5e9', 'success' => '#16a34a', 'warning' => '#d97706', 'danger' => '#dc2626', 'gray' => '#64748b'];
    $color = fn (?string $name): string => str_starts_with((string) $name, '#') ? $name : ($hex[$name] ?? $hex['gray']);
    $chip = function (?string $label, ?string $tone, ?string $icon) use ($color): string {
        if (blank($label)) {
            return '';
        }
        $c = $color($tone);
        $svg = $icon ? svg($icon, '', ['style' => 'width:14px;height:14px;flex:none'])->toHtml() : '';

        return '<span style="display:inline-flex;align-items:center;gap:5px;padding:3px 10px;border-radius:9999px;font-size:.78rem;font-weight:600;color:'.$c.';background:'.$c.'14;border:1px solid '.$c.'33;">'.$svg.e($label).'</span>';
    };
    $initials = fn (?string $name): string => collect(preg_split('/\s+/u', trim((string) $name)))->filter()->take(2)->map(fn ($part) => mb_substr($part, 0, 1))->implode('');
    $sla = $summary['sla'];
    $slaColor = $sla ? $color($sla['tone']) : null;
@endphp
{{-- A notice opens the page at its part (#talep-hareketler …): keep it
     clear of the top bar and flash it once so the eye finds it. --}}
<style>
    [id^="talep-"]{scroll-margin-top:5.5rem}
    [id^="talep-"]:target{animation:talep-flash 2s ease-out 1}
    @keyframes talep-flash{0%,30%{box-shadow:0 0 0 3px rgba(59,130,246,.6)}100%{box-shadow:0 0 0 0 rgba(59,130,246,0)}}
</style>
<div class="fi-section rounded-xl bg-white shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10" style="overflow:hidden;">
    @if ($sla && $sla['percent'] !== null)
        {{-- A hairline of time used along the top edge. --}}
        <div style="height:4px;background:rgba(148,163,184,.18);" title="{{ $sla['paused'] ? __('ui.sla_used_paused', ['percent' => $sla['percent']]) : __('ui.sla_used', ['percent' => $sla['percent']]) }}" role="progressbar" aria-valuenow="{{ $sla['percent'] }}" aria-valuemin="0" aria-valuemax="100">
            <div style="height:100%;width:{{ max(2, min(100, $sla['percent'])) }}%;background:{{ $slaColor }};transition:width .4s;"></div>
        </div>
    @endif

    <div style="padding:20px 24px;display:flex;flex-direction:column;gap:16px;">
        <div style="display:flex;flex-wrap:wrap;align-items:center;gap:8px;">
            {!! $chip($summary['type'], $summary['type_color'], $summary['type_icon']) !!}
            {!! $chip($summary['status'], $summary['status_color'], $summary['status_icon']) !!}
            {!! $chip($summary['priority'], $summary['priority_color'], $summary['priority_icon']) !!}
            <span style="margin-left:auto;font-size:.8rem;opacity:.6;" title="{{ $summary['created'] }}">
                {{ __('ui.summary_opened_by', ['name' => $summary['requester'] ?? '—']) }} · {{ $summary['created_ago'] }}
            </span>
            @if ($summary['seen'] !== null)
                {{-- Whether the team has opened it: what a requester most wants to know. --}}
                <span style="display:inline-flex;align-items:center;gap:4px;font-size:.78rem;font-weight:600;{{ $summary['seen']['at'] ? 'color:#16a34a;' : 'opacity:.55;' }}"
                      @if ($summary['seen']['at']) title="{{ $summary['seen']['at']->translatedFormat('d M Y H:i') }}" @endif>
                    {{ svg($summary['seen']['at'] ? 'heroicon-o-eye' : 'heroicon-o-eye-slash', '', ['style' => 'width:14px;height:14px']) }}
                    {{ $summary['seen']['at'] ? __('ui.seen_by_team', ['time' => $summary['seen']['at']->translatedFormat('d M H:i')]) : __('ui.not_seen_by_team') }}
                </span>
            @endif
        </div>

        @if (filled($summary['title']))
            <h2 style="margin:0;font-size:1.3rem;line-height:1.4;font-weight:650;letter-spacing:-.01em;overflow-wrap:anywhere;">
                {{ $summary['title'] }}
            </h2>
        @endif

        <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:12px;">
            <div style="display:flex;align-items:center;gap:12px;padding:12px 14px;border-radius:12px;background:rgba(148,163,184,.08);">
                @php
                    $ownerTone = ['pool' => '#d97706', 'approval' => '#d97706', 'person' => '#2563eb', 'none' => '#64748b'][$summary['owner_kind']];
                    $ownerIcon = ['pool' => 'heroicon-o-inbox-stack', 'approval' => 'heroicon-o-shield-check', 'none' => 'heroicon-o-minus'][$summary['owner_kind']] ?? null;
                @endphp
                <span style="flex:none;width:40px;height:40px;border-radius:9999px;display:flex;align-items:center;justify-content:center;font-weight:700;font-size:.85rem;background:{{ $ownerTone }}24;color:{{ $ownerTone }};">
                    @if ($ownerIcon)
                        {{ svg($ownerIcon, '', ['style' => 'width:20px;height:20px']) }}
                    @else
                        {{ $initials($summary['owner']) }}
                    @endif
                </span>
                <div style="min-width:0;">
                    <div style="font-size:.72rem;text-transform:uppercase;letter-spacing:.06em;opacity:.55;">{{ __('ui.summary_owner') }}</div>
                    <div style="font-weight:600;overflow-wrap:anywhere;{{ in_array($summary['owner_kind'], ['pool', 'approval'], true) ? 'color:'.$ownerTone.';' : '' }}">{{ $summary['owner'] }}</div>
                    @if ($summary['owner_kind'] === 'approval')
                        <div style="font-size:.8rem;opacity:.6;">{{ __('ui.summary_owner_approval') }}</div>
                    @endif
                    @if (filled($summary['team']))
                        <div style="font-size:.8rem;opacity:.6;overflow-wrap:anywhere;">{{ $summary['team'] }}</div>
                    @endif
                </div>
            </div>

            @if ($sla)
                <div style="display:flex;align-items:center;gap:12px;padding:12px 14px;border-radius:12px;background:{{ $slaColor }}12;">
                    <span style="flex:none;width:40px;height:40px;border-radius:9999px;display:flex;align-items:center;justify-content:center;background:{{ $slaColor }}22;color:{{ $slaColor }};">
                        {{ svg($sla['paused'] ? 'heroicon-o-pause' : 'heroicon-o-clock', '', ['style' => 'width:20px;height:20px']) }}
                    </span>
                    <div style="min-width:0;">
                        <div style="font-size:.72rem;text-transform:uppercase;letter-spacing:.06em;opacity:.55;">{{ __('ui.summary_sla') }}</div>
                        <div style="font-weight:700;font-size:1.05rem;color:{{ $slaColor }};overflow-wrap:anywhere;">{{ $sla['label'] }}</div>
                        @if (filled($sla['due']))
                            <div style="font-size:.8rem;opacity:.6;">{{ $sla['due'] }}@if ($sla['percent'] !== null) · %{{ $sla['percent'] }}@endif</div>
                        @endif
                    </div>
                </div>
            @endif
        </div>
    </div>
</div>
