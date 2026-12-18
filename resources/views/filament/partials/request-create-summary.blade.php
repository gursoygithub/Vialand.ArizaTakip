{{--
    Live summary beside the "Yeni Talep" form: what the request will be
    before it is sent. Same look as the detail page's summary card.
    Inline styles on purpose: Filament's prebuilt CSS does not scan this
    partial (see app/Filament/CLAUDE.md).

    @var ?\App\Models\TicketType $type
    @var ?\App\Models\Team $team
    @var ?\App\Enums\TaskPriorityEnum $priority
    @var ?array{response: string, resolution: string, clock: string} $policy
    @var int $levels
    @var int $informed
--}}
@php
    $hex = ['primary' => '#3b82f6', 'info' => '#0ea5e9', 'success' => '#16a34a', 'warning' => '#d97706', 'danger' => '#dc2626', 'gray' => '#64748b'];
    $color = fn (?string $name): string => str_starts_with((string) $name, '#') ? $name : ($hex[$name] ?? $hex['gray']);
    $chip = function (?string $label, ?string $tone, ?string $icon) use ($color): string {
        $c = $color($tone);
        $svg = $icon ? svg($icon, '', ['style' => 'width:14px;height:14px;flex:none'])->toHtml() : '';

        return '<span style="display:inline-flex;align-items:center;gap:5px;padding:3px 10px;border-radius:9999px;font-size:.78rem;font-weight:600;color:'.$c.';background:'.$c.'14;border:1px solid '.$c.'33;">'.$svg.e($label).'</span>';
    };
    $label = 'font-size:.7rem;text-transform:uppercase;letter-spacing:.06em;opacity:.55;margin-bottom:4px;';
    $row = 'padding:12px 0;border-top:1px solid rgba(148,163,184,.18);';
@endphp
@if ($type === null)
    <div style="display:flex;flex-direction:column;align-items:center;gap:10px;padding:18px 8px;text-align:center;opacity:.65;font-size:.875rem;">
        {{ svg('heroicon-o-cursor-arrow-rays', '', ['style' => 'width:28px;height:28px']) }}
        {{ __('ui.request_summary_empty') }}
    </div>
@else
    <div style="display:flex;flex-direction:column;">
        <div style="display:flex;flex-wrap:wrap;gap:6px;padding-bottom:12px;">
            {!! $chip($type->name, $type->color ?: 'gray', $type->icon) !!}
            @if ($priority)
                {!! $chip($priority->getLabel(), $priority->getColor(), $priority->getIcon()) !!}
            @endif
        </div>

        <div style="{{ $row }}">
            <div style="{{ $label }}">{{ __('ui.team') }}</div>
            @if ($team)
                <div style="font-weight:600;">{{ $team->name }}</div>
                @if ($team->supervisor)
                    <div style="font-size:.8rem;opacity:.65;">{{ __('ui.request_team_hint', ['name' => $team->supervisor->name]) }}</div>
                @endif
            @else
                <div style="opacity:.55;">{{ __('ui.request_summary_team_pending') }}</div>
            @endif
        </div>

        @if ($policy)
            <div style="{{ $row }}">
                <div style="{{ $label }}">{{ __('ui.request_summary_targets') }}</div>
                <div style="display:grid;grid-template-columns:1fr 1fr;gap:8px;">
                    <div style="padding:8px 10px;border-radius:10px;background:rgba(59,130,246,.08);">
                        <div style="font-size:.72rem;opacity:.6;">{{ __('ui.request_summary_response') }}</div>
                        <div style="font-weight:700;color:#2563eb;">{{ $policy['response'] }}</div>
                    </div>
                    <div style="padding:8px 10px;border-radius:10px;background:rgba(22,163,74,.08);">
                        <div style="font-size:.72rem;opacity:.6;">{{ __('ui.request_summary_resolution') }}</div>
                        <div style="font-weight:700;color:#16a34a;">{{ $policy['resolution'] }}</div>
                    </div>
                </div>
                <div style="font-size:.78rem;opacity:.6;margin-top:6px;">{{ $policy['clock'] }}</div>
            </div>
        @endif

        @if ($team)
            <div style="{{ $row }}">
                <div style="{{ $label }}">{{ __('ui.request_summary_approval') }}</div>
                @if ($levels > 0)
                    <div style="display:flex;align-items:center;gap:6px;font-weight:600;color:#d97706;">
                        {{ svg('heroicon-o-shield-check', '', ['style' => 'width:16px;height:16px;flex:none']) }}
                        {{ __('ui.request_summary_levels', ['levels' => $levels]) }}
                    </div>
                @else
                    <div style="opacity:.7;">{{ __('ui.request_summary_no_approval') }}</div>
                @endif
            </div>
        @endif

        <div style="{{ $row }}">
            <div style="{{ $label }}">{{ __('ui.request_summary_informed') }}</div>
            <div>{{ $informed > 0 ? __('ui.request_summary_informed_count', ['count' => $informed]) : __('ui.request_confirm_nobody') }}</div>
        </div>

        <div style="{{ $row }}font-size:.78rem;opacity:.6;display:flex;gap:6px;align-items:flex-start;">
            {{ svg('heroicon-o-clock', '', ['style' => 'width:14px;height:14px;flex:none;margin-top:2px']) }}
            {{ __('ui.request_summary_note') }}
        </div>
    </div>
@endif
