{{--
    Notes of a request in the list: how many, and a lit badge while there
    are some the viewer has not seen. Own CSS: Filament's prebuilt CSS does
    not scan custom views.
--}}
@php
    $ticket = $getRecord();
    $total = (int) $ticket->notes_count;
    $new = (int) $ticket->new_notes_count;
    $last = $ticket->latestComment;
    $hint = $last === null ? '' : __('ui.list_notes_last', [
        'by' => $last->byLabel() ?? '—',
        'when' => $last->created_at->diffForHumans(),
        'note' => \Illuminate\Support\Str::limit(trim(strip_tags((string) $last->note)), 120),
    ]);
@endphp

<div style="padding:12px;">
@once
    <style>
        .rq-notes{display:inline-flex;align-items:center;gap:5px;font-size:.8rem;font-weight:600;color:#64748b;white-space:nowrap;font-variant-numeric:tabular-nums}
        .dark .rq-notes{color:#94a3b8}
        .rq-notes.new{color:#1d4ed8;background:rgba(37,99,235,.12);padding:3px 10px 3px 8px;border-radius:99px}
        .dark .rq-notes.new{color:#93c5fd;background:rgba(96,165,250,.18)}
        .rq-dot{position:relative;width:8px;height:8px;border-radius:99px;background:#2563eb;flex:none}
        .rq-dot::after{content:'';position:absolute;inset:0;border-radius:99px;background:inherit;animation:rq-ping 1.8s ease-out infinite}
        @keyframes rq-ping{0%{transform:scale(1);opacity:.6}70%,100%{transform:scale(2.6);opacity:0}}
        @media(prefers-reduced-motion:reduce){.rq-dot::after{animation:none}}
    </style>
@endonce
    @if ($total > 0)
        <span @class(['rq-notes', 'new' => $new > 0]) title="{{ $hint }}" aria-label="{{ __('ui.list_notes_count', ['count' => $total]) }}{{ $new > 0 ? ', '.__('ui.list_notes_new', ['count' => $new]) : '' }}">
            @if ($new > 0)<span class="rq-dot"></span>@endif
            {!! svg('heroicon-o-chat-bubble-left-right', '', ['style' => 'width:17px;height:17px;flex:none;'])->toHtml() !!}
            {{ $new > 0 ? __('ui.list_notes_new', ['count' => $new]) : $total }}
        </span>
    @endif
</div>
