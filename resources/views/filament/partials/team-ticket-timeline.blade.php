{{--
    History of a team ticket, newest first, read like a conversation: who,
    when, what changed, and the words in a bubble. Covers status steps,
    notes, approvals, CC changes and SLA exemption requests and decisions.
    Notes are escaped.
    Inline styles on purpose: Filament's prebuilt CSS does not scan this
    partial, so arbitrary Tailwind classes would be missing (see app/Filament/CLAUDE.md).

    @var array<int, array{title: string, kind?: string, by: ?string, at: ?\Carbon\CarbonInterface, note: ?string, color: string}> $items
--}}
@php
    $kinds = [
        'created' => ['#16a34a', 'heroicon-o-sparkles'],
        'status' => ['#3b82f6', 'heroicon-o-arrow-path'],
        'note' => ['#64748b', 'heroicon-o-chat-bubble-left-ellipsis'],
        'approval' => ['#7c3aed', 'heroicon-o-shield-check'],
        'people' => ['#0ea5e9', 'heroicon-o-user-plus'],
    ];
    $initials = fn (?string $name): string => collect(preg_split('/\s+/u', trim((string) $name)))->filter()->take(2)->map(fn ($part) => mb_substr($part, 0, 1))->implode('');
@endphp
<div style="display:flex;flex-direction:column;">
    @forelse ($items as $item)
        @php
            $kind = $item['kind'] ?? 'status';
            [$tone, $icon] = $kinds[$kind] ?? [$item['color'], 'heroicon-o-scale'];
            $isNote = $kind === 'note';
        @endphp
        <div style="display:grid;grid-template-columns:36px 1fr;gap:12px;position:relative;padding-bottom:{{ $loop->last ? '0' : '18px' }};" wire:key="history-{{ $loop->index }}">
            @unless ($loop->last)
                <span style="position:absolute;left:17px;top:40px;bottom:4px;width:2px;background:rgba(148,163,184,.25);border-radius:2px;"></span>
            @endunless
            <span title="{{ $item['by'] ?? __('ui.system') }}"
                  style="width:36px;height:36px;border-radius:9999px;display:flex;align-items:center;justify-content:center;font-size:.75rem;font-weight:700;background:{{ $tone }}1f;color:{{ $tone }};">
                @if (filled($item['by']))
                    {{ $initials($item['by']) }}
                @else
                    {{ svg($icon, '', ['style' => 'width:18px;height:18px']) }}
                @endif
            </span>
            <div style="min-width:0;padding-top:2px;">
                <div style="display:flex;flex-wrap:wrap;align-items:baseline;gap:4px 8px;font-size:.875rem;line-height:1.4;">
                    <strong style="font-weight:600;">{{ $item['by'] ?? __('ui.system') }}</strong>
                    <span style="opacity:.55;font-size:.8rem;" title="{{ $item['at']?->translatedFormat('d M Y H:i') }}">
                        {{ $item['at']?->diffForHumans() }} · {{ $item['at']?->translatedFormat('d M Y H:i') }}
                    </span>
                </div>
                @unless ($isNote)
                    <div style="margin-top:4px;">
                        <span style="display:inline-flex;align-items:center;gap:5px;padding:2px 9px;border-radius:9999px;font-size:.78rem;font-weight:600;color:{{ $tone }};background:{{ $tone }}14;">
                            {{ svg($icon, '', ['style' => 'width:13px;height:13px;flex:none']) }}{{ $item['title'] }}
                        </span>
                    </div>
                @endunless
                @if (filled($item['note']))
                    <div style="margin-top:6px;padding:10px 14px;border-radius:4px 14px 14px 14px;font-size:.875rem;line-height:1.55;white-space:pre-line;overflow-wrap:anywhere;background:rgba(148,163,184,.1);">{{ $item['note'] }}</div>
                @endif
            </div>
        </div>
    @empty
        <div style="font-size:.875rem;opacity:.7;">—</div>
    @endforelse
</div>
