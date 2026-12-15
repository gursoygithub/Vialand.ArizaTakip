{{--
    History of a team ticket, newest first: status steps, notes and SLA
    exemption requests and decisions. Notes are escaped.
    Inline styles on purpose: Filament's prebuilt CSS does not scan this
    partial, so arbitrary Tailwind classes would be missing (see app/Filament/CLAUDE.md).

    @var array<int, array{title: string, by: ?string, at: ?\Carbon\CarbonInterface, note: ?string, color: string}> $items
--}}
<div style="display:flex;flex-direction:column;gap:14px;border-left:2px solid rgba(148,163,184,.35);padding-left:18px;">
    @forelse ($items as $item)
        <div style="position:relative;" wire:key="history-{{ $loop->index }}">
            <span style="position:absolute;left:-25px;top:5px;width:10px;height:10px;border-radius:9999px;background:{{ $item['color'] }};"></span>
            <div style="font-size:.875rem;line-height:1.4;">
                <strong>{{ $item['title'] }}</strong>
                <span style="opacity:.7;">
                    · {{ $item['by'] ?? __('ui.system') }} · {{ $item['at']?->translatedFormat('d M Y H:i') }}
                </span>
            </div>
            @if (filled($item['note']))
                <div style="margin-top:4px;font-size:.875rem;white-space:pre-line;opacity:.9;">{{ $item['note'] }}</div>
            @endif
        </div>
    @empty
        <div style="font-size:.875rem;opacity:.7;">—</div>
    @endforelse
</div>
