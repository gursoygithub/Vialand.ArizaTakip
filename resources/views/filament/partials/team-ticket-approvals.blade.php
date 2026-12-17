{{--
    Manager approval levels of a request. Inline styles: Filament's
    prebuilt CSS does not scan partials.

    @var array<int, array{level: int, status: string, label: string, tone: string, who: string, at: ?string, note: ?string}> $rows
--}}
@php
    $tones = ['success' => '#16a34a', 'danger' => '#dc2626', 'warning' => '#d97706', 'gray' => '#6b7280'];
@endphp
<div style="display:flex;flex-direction:column;gap:2px">
    @foreach ($rows as $row)
        <div style="display:grid;grid-template-columns:7.5rem 7rem 1fr;gap:10px;padding:8px 0;{{ $loop->first ? '' : 'border-top:1px solid rgba(148,163,184,.2);' }}align-items:start">
            <div style="font-size:.8rem;opacity:.65;padding-top:2px">{{ __('ui.approval_level_label', ['level' => $row['level']]) }}</div>
            <div>
                <span style="font-size:.75rem;font-weight:600;padding:1px 8px;border-radius:9999px;color:{{ $tones[$row['tone']] }};background:{{ $tones[$row['tone']] }}1f">{{ $row['label'] }}</span>
            </div>
            <div style="min-width:0;font-size:.85rem">
                <div style="overflow-wrap:anywhere">{{ $row['who'] }}@if ($row['at']) <span style="opacity:.6">· {{ $row['at'] }}</span>@endif</div>
                @if (filled($row['note']))
                    <div style="font-size:.8rem;opacity:.8;margin-top:2px;white-space:pre-line">{{ $row['note'] }}</div>
                @endif
            </div>
        </div>
    @endforeach
</div>
