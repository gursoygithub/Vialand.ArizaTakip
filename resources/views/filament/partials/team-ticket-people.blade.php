{{--
    "Kişiler" of a team ticket, most useful first: who has it now, the team
    with its supervisor (and delegates), the requester, the CC people.
    Each row: a round badge with initials, the role above the name.
    Inline styles on purpose: Filament's prebuilt CSS does not scan this
    partial (see app/Filament/CLAUDE.md).

    @var array<int, array{label: string, name: ?string, sub: ?string, me: bool, tone?: string, extra?: array<int, string>}> $rows
--}}
@php
    $tones = ['warning' => '#d97706', 'muted' => 'inherit'];
    $initials = fn (?string $name): string => collect(preg_split('/\s+/u', trim((string) $name)))->filter()->take(2)->map(fn ($part) => mb_substr($part, 0, 1))->implode('');
@endphp
<div style="display:flex;flex-direction:column;">
    @foreach ($rows as $row)
        @php
            $hasName = filled($row['name']);
            $pool = ($row['tone'] ?? null) === 'warning';
        @endphp
        <div style="display:grid;grid-template-columns:34px 1fr;gap:12px;padding:11px 0;{{ $loop->first ? 'padding-top:0;' : 'border-top:1px solid rgba(148,163,184,.18);' }}">
            <span style="width:34px;height:34px;border-radius:9999px;display:flex;align-items:center;justify-content:center;font-size:.72rem;font-weight:700;{{ $pool ? 'background:rgba(217,119,6,.14);color:#d97706;' : ($row['me'] ? 'background:rgba(59,130,246,.16);color:#2563eb;' : 'background:rgba(148,163,184,.16);') }}">
                @if ($hasName && ! $pool && ($row['tone'] ?? null) !== 'muted')
                    {{ $initials($row['name']) }}
                @else
                    {{ svg($pool ? 'heroicon-o-inbox-stack' : 'heroicon-o-users', '', ['style' => 'width:17px;height:17px']) }}
                @endif
            </span>
            <div style="min-width:0;">
                <div style="font-size:.7rem;text-transform:uppercase;letter-spacing:.06em;opacity:.55;">{{ $row['label'] }}</div>
                {{-- A list-only row (CC people) has no main name: no "—" above the list. --}}
                @if ($hasName || empty($row['extra']))
                    <div style="font-weight:600;overflow-wrap:anywhere;{{ isset($row['tone']) ? 'color:'.($tones[$row['tone']] ?? 'inherit').';' : '' }}{{ ($row['tone'] ?? null) === 'muted' ? 'opacity:.6;font-weight:400;' : '' }}">
                        {{ $row['name'] ?? '—' }}
                        @if ($row['me'])
                            <span style="margin-left:6px;font-size:.68rem;font-weight:600;padding:1px 7px;border-radius:9999px;background:rgba(59,130,246,.15);color:#2563eb;">{{ __('ui.people_you') }}</span>
                        @endif
                    </div>
                @endif
                @if (filled($row['sub']))
                    <div style="font-size:.8rem;opacity:.6;">{{ $row['sub'] }}</div>
                @endif
                @foreach ($row['extra'] ?? [] as $line)
                    <div style="font-size:.8rem;margin-top:2px;overflow-wrap:anywhere;opacity:.85;">{{ $line }}</div>
                @endforeach
            </div>
        </div>
    @endforeach
</div>
