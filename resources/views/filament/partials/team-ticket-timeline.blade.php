{{--
    History of a team ticket, newest first, read like a conversation: who,
    when, what changed, and the words in a bubble. Answers sit under the
    note they answer ("Yanıtla"); a corrected note says "düzenlendi" (its
    earlier wording on hover for the team's supervisor and administrators).
    The hold question the requester must answer carries "Cevap Ver".
    Notes are escaped.
    Inline styles on purpose: Filament's prebuilt CSS does not scan this
    partial, so arbitrary Tailwind classes would be missing (see app/Filament/CLAUDE.md).

    @var array<int, array<string, mixed>> $items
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
    $link = 'background:none;border:none;padding:0;cursor:pointer;font-size:.78rem;font-weight:600;';
@endphp
<div style="display:flex;flex-direction:column;">
    @forelse ($items as $item)
        @php
            $kind = $item['kind'] ?? 'status';
            [$tone, $icon] = $kinds[$kind] ?? [$item['color'], 'heroicon-o-scale'];
        @endphp
        <div style="display:grid;grid-template-columns:36px 1fr;gap:12px;position:relative;padding-bottom:{{ $loop->last ? '0' : '18px' }};" wire:key="history-{{ $item['id'] ?? 'x'.$loop->index }}">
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
                @include('filament.partials.team-ticket-timeline-entry', ['entry' => $item, 'tone' => $tone, 'icon' => $icon, 'link' => $link])

                @foreach ($item['replies'] ?? [] as $reply)
                    <div style="display:grid;grid-template-columns:28px 1fr;gap:10px;margin-top:12px;padding-left:4px;border-left:2px solid rgba(148,163,184,.25);padding-left:12px;" wire:key="history-{{ $reply['id'] }}">
                        <span title="{{ $reply['by'] ?? __('ui.system') }}"
                              style="width:28px;height:28px;border-radius:9999px;display:flex;align-items:center;justify-content:center;font-size:.68rem;font-weight:700;background:rgba(100,116,139,.16);color:#64748b;">
                            {{ $initials($reply['by']) }}
                        </span>
                        <div style="min-width:0;">
                            @include('filament.partials.team-ticket-timeline-entry', ['entry' => $reply, 'tone' => '#64748b', 'icon' => 'heroicon-o-chat-bubble-left-ellipsis', 'link' => $link])
                        </div>
                    </div>
                @endforeach
            </div>
        </div>
    @empty
        <div style="font-size:.875rem;opacity:.7;">—</div>
    @endforelse
</div>
