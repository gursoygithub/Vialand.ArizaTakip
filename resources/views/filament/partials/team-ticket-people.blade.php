{{--
    "Kişiler" of a team ticket, most useful first: who has it now, the team
    with its supervisor (and delegates), the requester, the CC people.
    Inline styles on purpose: Filament's prebuilt CSS does not scan this
    partial (see app/Filament/CLAUDE.md).

    @var array<int, array{label: string, name: ?string, sub: ?string, me: bool, tone?: string, extra?: array<int, string>}> $rows
--}}
@php
    $tones = ['warning' => '#d97706', 'muted' => 'inherit'];
@endphp
<div style="display:flex;flex-direction:column;">
    @foreach ($rows as $row)
        <div style="display:grid;grid-template-columns:7.5rem 1fr;gap:10px;padding:9px 0;{{ $loop->first ? '' : 'border-top:1px solid rgba(148,163,184,.2);' }}">
            <div style="font-size:.8rem;opacity:.65;padding-top:2px;">{{ $row['label'] }}</div>
            <div style="min-width:0;">
                {{-- A list-only row (CC people) has no main name: no "—" above the list. --}}
                @if (filled($row['name']) || empty($row['extra']))
                    <div style="font-weight:600;overflow-wrap:anywhere;{{ isset($row['tone']) ? 'color:'.($tones[$row['tone']] ?? 'inherit').';' : '' }}{{ ($row['tone'] ?? null) === 'muted' ? 'opacity:.6;font-weight:400;' : '' }}">
                        {{ $row['name'] ?? '—' }}
                        @if ($row['me'])
                            <span style="margin-left:6px;font-size:.7rem;font-weight:600;padding:1px 7px;border-radius:9999px;background:rgba(59,130,246,.15);color:#2563eb;">{{ __('ui.people_you') }}</span>
                        @endif
                    </div>
                @endif
                @if (filled($row['sub']))
                    <div style="font-size:.8rem;opacity:.65;">{{ $row['sub'] }}</div>
                @endif
                @foreach ($row['extra'] ?? [] as $line)
                    <div style="font-size:.8rem;margin-top:2px;overflow-wrap:anywhere;">{{ $line }}</div>
                @endforeach
            </div>
        </div>
    @endforeach
</div>
